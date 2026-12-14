<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Tenancy\TenantDB;
use App\Tenancy\TenantTables;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Guarda estrutural (roadmap, teste 12): tabela nova sem tenant_id e fora da lista de globais intencionais falha o CI.
 */
class TenantTablesTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_table_is_global_by_decision_or_has_a_required_tenant_id(): void
    {
        $missing = [];
        $nullable = [];
        foreach (TenantTables::owned() as $table) {
            $column = collect(Schema::getColumns($table))->firstWhere('name', 'tenant_id');
            if ($column === null) {
                $missing[] = $table;
            } elseif ($column['nullable']) {
                $nullable[] = $table;
            }
        }

        $this->assertSame([], $missing, 'Tabela sem tenant_id: adicione a coluna ou, se for da plataforma, a lista TenantTables::GLOBAL (decisão de segurança).');
        $this->assertSame([], $nullable, 'tenant_id precisa ser NOT NULL.');
    }

    public function test_global_tables_never_carry_a_tenant_id(): void
    {
        // cadastros da plataforma que apontam para um tenant por FK (domínio, pedidos de suporte, exportações e exclusões): globais, com tenant_id
        $existing = array_map(fn ($t) => $t['name'], Schema::getTables());
        foreach (array_diff(array_intersect(TenantTables::GLOBAL, $existing), ['tenant_domain', 'tenant_support_access', 'tenant_export', 'tenant_purge_request']) as $table) {
            $this->assertFalse(Schema::hasColumn($table, 'tenant_id'), "{$table} é global e não pode ter tenant_id");
        }
    }

    public function test_existing_and_new_rows_fall_into_the_legacy_tenant(): void
    {
        $legacy = Tenant::query()->whereRaw('lower(slug) = ?', [strtolower((string) config('bpm.organization.key'))])->firstOrFail();

        DB::table('sequence_counter')->insert(TenantDB::stamp(['sequence_key' => 'teste.tenant', 'year' => 2026, 'value' => 1, 'created_at' => now(), 'updated_at' => now()]));

        $this->assertSame($legacy->id, DB::table('sequence_counter')->where('sequence_key', 'teste.tenant')->value('tenant_id'));
        $this->artisan('bpm:tenancy', ['action' => 'reconcile'])->assertSuccessful();
    }

    public function test_the_entra_tenant_column_is_not_confused_with_the_internal_tenant(): void
    {
        $this->assertTrue(Schema::hasColumn('directory_group', 'entra_tenant_id'));
        $this->assertTrue(Schema::hasColumn('directory_group', 'tenant_id'));
    }
}
