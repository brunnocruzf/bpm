<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantRls;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Row-Level Security (ADR-0045). As provas reais rodam no PostgreSQL; no SQLite só se confere que nada é executado. */
class TenantRlsTest extends TestCase
{
    use RefreshDatabase;

    private const PROBE = 'bpm_rls_probe';

    public function test_outside_postgresql_rls_is_inert(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $this->markTestSkipped('só vale fora do PostgreSQL');
        }
        config(['bpm.tenancy.enabled' => 'true', 'bpm.tenancy.strategy' => 'shared+rls']);

        $this->assertFalse(TenantRls::active());
        $this->assertFalse(TenantRls::status()['supported']);
        $this->assertSame('ok', TenantRls::withoutRls('teste', fn () => 'ok'));
        $this->assertFalse(TenantRls::enforced());
    }

    public function test_the_reason_for_a_cross_tenant_operation_is_mandatory(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TenantRls::withoutRls('', fn () => null);
    }

    private function onlyPostgres(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('RLS só existe no PostgreSQL; prova em: php artisan test --filter=TenantRlsTest com DB_CONNECTION=pgsql');
        }
    }

    /** Papel comum (sem BYPASSRLS, não dono): é para ele que a política vale, e não para o superusuário dos testes. */
    private function asProbeRole(): void
    {
        DB::statement('DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = \''.self::PROBE.'\') THEN CREATE ROLE '.self::PROBE.' NOLOGIN; END IF; END $$');
        DB::statement('GRANT USAGE ON SCHEMA public TO '.self::PROBE);
        DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO '.self::PROBE);
        DB::statement('SET ROLE '.self::PROBE);
    }

    private function group(string $tenantId, string $key): array
    {
        return ['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'key' => $key, 'name' => $key, 'created_at' => now(), 'updated_at' => now()];
    }

    private function seedTwoTenants(): array
    {
        $a = Tenant::create(['slug' => 'a', 'name' => 'A', 'status' => 'active']);
        $b = Tenant::create(['slug' => 'b', 'name' => 'B', 'status' => 'active']);
        DB::table('bpm_groups')->insert($this->group($a->id, 'compras'));
        DB::table('bpm_groups')->insert($this->group($b->id, 'compras'));
        DB::table('bpm_groups')->insert($this->group($b->id, 'rh'));

        return [$a, $b];
    }

    public function test_every_tenant_table_has_the_policy_and_the_migration_is_inert_for_the_owner(): void
    {
        $this->onlyPostgres();

        $s = TenantRls::status();

        $this->assertSame([], $s['missing'], 'tabela de tenant sem a política tenant_isolation');
        $this->assertGreaterThan(50, $s['withPolicy']);
        $this->assertSame(0, $s['forced'], 'a migração não liga FORCE: só o rls-enforce, de propósito');
    }

    public function test_without_context_the_database_returns_nothing_and_with_context_only_the_own_rows(): void
    {
        $this->onlyPostgres();
        [$a, $b] = $this->seedTwoTenants();
        $this->asProbeRole();

        try {
            // sem contexto: falha fechada
            DB::select("select set_config('app.tenant_id', '', false)");
            $this->assertSame(0, DB::table('bpm_groups')->count());

            DB::select("select set_config('app.tenant_id', ?, false)", [$a->id]);
            $this->assertSame(1, DB::table('bpm_groups')->count());
            $this->assertSame([$a->id], DB::table('bpm_groups')->pluck('tenant_id')->unique()->values()->all());

            // troca de tenant na MESMA conexão: nada do anterior sobra
            DB::select("select set_config('app.tenant_id', ?, false)", [$b->id]);
            $this->assertSame(['compras', 'rh'], DB::table('bpm_groups')->orderBy('key')->pluck('key')->all());
            $this->assertSame([$b->id], DB::table('bpm_groups')->pluck('tenant_id')->unique()->values()->all());
        } finally {
            DB::statement('RESET ROLE');
        }
    }

    public function test_the_database_refuses_to_write_a_row_of_another_tenant(): void
    {
        $this->onlyPostgres();
        [$a, $b] = $this->seedTwoTenants();
        $this->asProbeRole();
        DB::select("select set_config('app.tenant_id', ?, false)", [$a->id]);

        try {
            DB::table('bpm_groups')->insert($this->group($a->id, 'ti')); // do próprio tenant: passa
            $this->assertSame(2, DB::table('bpm_groups')->count());

            // savepoint: o erro do banco aborta a transação, e o teste precisa voltar dela para restaurar o papel
            DB::beginTransaction();
            try {
                DB::table('bpm_groups')->insert($this->group($b->id, 'invadido'));
                $this->fail('o banco deveria recusar a gravação em outro tenant');
            } catch (QueryException $e) {
                DB::rollBack();
                $this->assertStringContainsString('row-level security', $e->getMessage());
            }
            $this->assertSame(2, DB::table('bpm_groups')->count());
        } finally {
            DB::statement('RESET ROLE');
        }
    }

    public function test_an_update_or_delete_cannot_touch_the_other_tenants_rows(): void
    {
        $this->onlyPostgres();
        [$a] = $this->seedTwoTenants();
        $this->asProbeRole();
        DB::select("select set_config('app.tenant_id', ?, false)", [$a->id]);

        try {
            $this->assertSame(0, DB::table('bpm_groups')->where('key', 'rh')->update(['name' => 'x']));
            $this->assertSame(0, DB::table('bpm_groups')->where('key', 'rh')->delete());
            $this->assertSame(1, DB::table('bpm_groups')->where('key', 'compras')->update(['name' => 'ok']));
        } finally {
            DB::statement('RESET ROLE');
        }
        $this->assertSame(1, DB::table('bpm_groups')->where('key', 'rh')->count(), 'a linha do outro tenant continua lá');
    }

    public function test_the_context_follows_the_tenant_context_and_is_cleared_after_it(): void
    {
        $this->onlyPostgres();
        [$a, $b] = $this->seedTwoTenants();
        config(['bpm.tenancy.enabled' => 'true', 'bpm.tenancy.strategy' => 'shared+rls']);
        $context = app(TenantContext::class);
        $this->asProbeRole();

        try {
            $seen = $context->runAs($a, fn () => DB::table('bpm_groups')->pluck('tenant_id')->unique()->values()->all());
            $this->assertSame([$a->id], $seen);
            $this->assertSame(0, DB::table('bpm_groups')->count(), 'terminado o contexto, a sessão do banco não guarda o tenant');

            $seen = $context->runAs($b, fn () => DB::table('bpm_groups')->count());
            $this->assertSame(2, $seen);
            $this->assertSame(0, DB::table('bpm_groups')->count());
        } finally {
            DB::statement('RESET ROLE');
        }
    }

    public function test_an_aborted_transaction_never_leaves_the_tenant_behind(): void
    {
        $this->onlyPostgres();
        [$a] = $this->seedTwoTenants();
        $this->asProbeRole();

        try {
            DB::beginTransaction();
            DB::select("select set_config('app.tenant_id', ?, false)", [$a->id]);
            $this->assertSame(1, DB::table('bpm_groups')->count());
            DB::rollBack();

            $this->assertSame(0, DB::table('bpm_groups')->count(), 'o SET feito na transação desfeita desaparece: erra para o lado seguro');
        } finally {
            DB::statement('RESET ROLE');
        }
    }

    public function test_a_deliberate_cross_tenant_operation_needs_the_bypass_and_it_is_restored(): void
    {
        $this->onlyPostgres();
        $this->seedTwoTenants();
        config(['bpm.tenancy.enabled' => 'true', 'bpm.tenancy.strategy' => 'shared+rls']);
        $this->asProbeRole();

        try {
            $this->assertSame(0, DB::table('bpm_groups')->count());

            $all = TenantRls::withoutRls('teste: contagem da instância inteira', fn () => DB::table('bpm_groups')->count());

            $this->assertSame(3, $all);
            $this->assertSame(0, DB::table('bpm_groups')->count(), 'o bypass não pode sobrar depois da operação');
        } finally {
            DB::statement('RESET ROLE');
        }
    }

    public function test_g6_is_false_for_a_role_that_ignores_rls_and_the_status_says_why(): void
    {
        $this->onlyPostgres();

        $s = TenantRls::status();

        $this->assertTrue($s['supported']);
        // o papel dos testes é superusuário ou dono sem FORCE: o RLS não vale para ele
        $this->assertFalse(TenantRls::enforced());
        $this->assertTrue($s['superuser'] || $s['ownerOfTables'] > $s['forced']);
    }
}
