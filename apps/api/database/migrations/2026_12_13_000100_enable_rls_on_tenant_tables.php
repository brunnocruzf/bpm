<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Tabelas da plataforma (sem tenant_id). Cópia fixa: a migração não pode mudar quando App\Tenancy\TenantTables mudar. */
    private const GLOBAL = [
        'migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
        'tenant', 'tenant_domain', 'backup_catalog', 'backup_job', 'audit_purge_guard',
    ];

    private const POLICY = 'tenant_isolation';

    public function up(): void
    {
        // Row-Level Security (ADR-0042): ENABLE + política por tabela de tenant, só no PostgreSQL. SEM FORCE: o dono da tabela (o papel
        // da aplicação hoje) continua ignorando a política, então esta migração é inerte até o FORCE ser ligado de propósito
        // (php artisan bpm:tenancy rls-enforce), junto da multiempresa. Sem app.tenant_id a política não enxerga nenhuma linha.
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        $expr = "(tenant_id = nullif(current_setting('app.tenant_id', true), '')::uuid or current_setting('app.rls_bypass', true) = 'on')";
        foreach ($this->owned() as $table) {
            DB::statement("ALTER TABLE \"{$table}\" ENABLE ROW LEVEL SECURITY");
            DB::statement('DROP POLICY IF EXISTS '.self::POLICY." ON \"{$table}\"");
            DB::statement('CREATE POLICY '.self::POLICY." ON \"{$table}\" USING {$expr} WITH CHECK {$expr}");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        foreach ($this->owned() as $table) {
            DB::statement("ALTER TABLE \"{$table}\" NO FORCE ROW LEVEL SECURITY");
            DB::statement('DROP POLICY IF EXISTS '.self::POLICY." ON \"{$table}\"");
            DB::statement("ALTER TABLE \"{$table}\" DISABLE ROW LEVEL SECURITY");
        }
    }

    /** @return list<string> */
    private function owned(): array
    {
        $names = array_map(fn (array $t) => (string) $t['name'], Schema::getTables());

        return array_values(array_filter($names, fn (string $n) => ! in_array($n, self::GLOBAL, true) && Schema::hasColumn($n, 'tenant_id')));
    }
};
