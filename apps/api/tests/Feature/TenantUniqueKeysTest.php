<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Tenancy\TenantDB;
use App\Tenancy\TenantTables;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Unicidades por tenant (ADR-0034): chave de negócio vale dentro do tenant; duas empresas podem repetir a mesma chave. */
class TenantUniqueKeysTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Unicidades que PERMANECEM globais, com o motivo. Qualquer outra unicidade em tabela de tenant precisa incluir tenant_id.
     * Acrescentar aqui é decisão de segurança: a chave tem que ser amarrada a um pai/usuário do mesmo tenant ou ser aleatória.
     *
     * @var list<string>
     */
    private const KEPT_GLOBAL = [
        // amarradas a um pai (que já é do tenant)
        'ai_conversation: thread_id+turn', 'bpm_group_membership: group_id+user_id+source', 'decision_table_version: decision_table_id+version',
        'definition_version_event: definition_version_id+seq', 'directory_membership: directory_group_id+user_id', 'doc_page: collection_id+slug',
        'doc_page_draft: page_id+user_id', 'doc_page_version: page_id+version', 'draft_edit_watch: definition_version_id+user_id', 'draft_test_scenario: catalog_id+name',
        // documentação de processos (N37): amarradas ao documento (process_catalog do tenant) ou à revisão dele
        'flow_doc_element: catalog_id+element_id', 'flow_doc_profile: catalog_id', 'flow_doc_review: revision_id',
        'flow_doc_revision: catalog_id', 'flow_doc_revision: catalog_id', 'flow_doc_revision: catalog_id+number',
        'form_schema_version: definition_version_id+form_key', 'form_schema_version: stage_version_id', 'instance_link: parent_instance_id+job_key',
        'instance_search: process_instance_id+kind+field_key', 'integration_endpoint: connection_id+method+path',
        'process_definition_version: catalog_id+version', 'process_instance: catalog_id+number', 'process_stage_version: definition_version_id+element_id',
        'process_stage_version: definition_version_id+stage_key', 'process_transition_version: definition_version_id+element_id',
        'report_schedule_run: report_schedule_id+scheduled_for', 'task_escalation: task_projection_id+level',
        'webhook_delivery: subscription_id+event_key',
        // amarradas a um usuário (que já é do tenant)
        'local_credentials: user_id', 'process_catalog: tour_owner_id', 'report_job: requested_by+idempotency_key', 'service_account: user_id', 'start_draft: user_id+catalog_id',
        'task_draft: task_projection_id+user_id', 'user_view: user_id+screen+name',
        // segredo aleatório
        'auth_sessions: token_hash', 'local_identity_token: token_hash', 'service_account: token_hash',
        // identificadores do engine: revalidar com tenantId do Flowable na Fase 3
        'instance_link: child_instance_id', 'process_instance: engine_process_instance_id', 'task_projection: engine_task_id',
    ];

    public function test_every_business_unique_key_includes_the_tenant_or_is_a_documented_exception(): void
    {
        $unscoped = [];
        foreach (TenantTables::owned() as $table) {
            foreach (Schema::getIndexes($table) as $index) {
                if ($index['unique'] && ! $index['primary'] && ! in_array('tenant_id', $index['columns'], true)) {
                    $unscoped[] = $table.': '.implode('+', $index['columns']);
                }
            }
        }
        sort($unscoped);
        $expected = self::KEPT_GLOBAL;
        sort($expected);

        $this->assertSame($expected, $unscoped, 'Unicidade nova em tabela de tenant sem tenant_id: inclua tenant_id ou documente a exceção em KEPT_GLOBAL.');
    }

    public function test_two_tenants_can_use_the_same_business_key_but_one_tenant_cannot_repeat_it(): void
    {
        $a = Tenant::create(['slug' => 'a', 'name' => 'A', 'status' => 'active']);
        $b = Tenant::create(['slug' => 'b', 'name' => 'B', 'status' => 'active']);
        $row = fn (string $tenant, string $key) => ['id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'key' => $key, 'name' => $key, 'created_at' => now(), 'updated_at' => now()];

        DB::table('bpm_groups')->insert($row($a->id, 'compras'));
        DB::table('bpm_groups')->insert($row($b->id, 'compras'));
        $this->assertSame(2, DB::table('bpm_groups')->where('key', 'compras')->count());

        $this->expectException(QueryException::class);
        DB::table('bpm_groups')->insert($row($a->id, 'compras'));
    }

    public function test_sequence_counter_is_independent_per_tenant(): void
    {
        $a = Tenant::create(['slug' => 'a', 'name' => 'A', 'status' => 'active']);
        $b = Tenant::create(['slug' => 'b', 'name' => 'B', 'status' => 'active']);
        foreach ([$a->id, $b->id] as $tenant) {
            DB::table('sequence_counter')->insert(['tenant_id' => $tenant, 'sequence_key' => 'instance', 'year' => 2026, 'value' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->assertSame(2, DB::table('sequence_counter')->where('sequence_key', 'instance')->count());
    }

    public function test_the_default_tenant_keeps_the_old_uniqueness_for_insert_or_ignore(): void
    {
        // código antigo (sem tenant_id) cai no tenant legado: o ON CONFLICT DO NOTHING continua deduplicando
        DB::table('sequence_counter')->insertOrIgnore(TenantDB::stamp(['sequence_key' => 'x', 'year' => 2026, 'value' => 1, 'created_at' => now(), 'updated_at' => now()]));
        DB::table('sequence_counter')->insertOrIgnore(TenantDB::stamp(['sequence_key' => 'x', 'year' => 2026, 'value' => 9, 'created_at' => now(), 'updated_at' => now()]));

        $this->assertSame(1, DB::table('sequence_counter')->where('sequence_key', 'x')->count());
        $this->assertSame(1, (int) DB::table('sequence_counter')->where('sequence_key', 'x')->value('value'));
    }
}
