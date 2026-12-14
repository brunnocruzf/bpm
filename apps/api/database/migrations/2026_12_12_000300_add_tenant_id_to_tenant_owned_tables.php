<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /** Tabelas da plataforma (sem tenant_id). Cópia fixa: a migração não pode mudar quando App\Tenancy\TenantTables mudar. */
    private const GLOBAL = [
        'migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
        'tenant', 'tenant_domain', 'backup_catalog', 'backup_job', 'audit_purge_guard',
    ];

    public function up(): void
    {
        // Fase 2 do roadmap multi-tenant, passos 1 a 3 e 7 (coluna): cria (ou reaproveita) o tenant LEGADO desta instância e dá a toda
        // tabela de negócio tenant_id NOT NULL com DEFAULT = tenant legado. No PostgreSQL 11+ um DEFAULT constante é só metadado (sem
        // reescrever a tabela) e as linhas existentes já leem o tenant legado: backfill instantâneo, sem UPDATE (audit_event é
        // append-only e recusaria). Inserções antigas (Eloquent e DB:: cru) continuam valendo e caem no legado. O DEFAULT sai quando a
        // multiempresa ligar (Fase 3), quando todo write passa a informar o tenant explicitamente.
        $slug = strtolower(trim((string) config('bpm.organization.key', 'tmsa'))) ?: 'tmsa';
        $legacyId = DB::table('tenant')->whereRaw('lower(slug) = ?', [$slug])->value('id');
        if ($legacyId === null) {
            $legacyId = (string) Str::uuid7();
            DB::table('tenant')->insert(['id' => $legacyId, 'slug' => $slug, 'name' => (string) config('bpm.organization.name', strtoupper($slug)),
                'status' => 'active', 'strategy' => 'shared', 'created_at' => now(), 'updated_at' => now()]);
        }
        if (! Str::isUuid((string) $legacyId)) {
            throw new RuntimeException('Tenant legado com id inválido.');
        }

        $pg = DB::getDriverName() === 'pgsql';
        foreach ($this->owned() as $table) {
            if (Schema::hasColumn($table, 'tenant_id')) {
                continue;
            }
            DB::statement("ALTER TABLE \"{$table}\" ADD COLUMN tenant_id uuid NOT NULL DEFAULT '{$legacyId}'");
            DB::statement("CREATE INDEX \"{$table}_tenant_id_index\" ON \"{$table}\" (tenant_id)");
            if ($pg) {
                // NOT VALID + VALIDATE: o ADD não trava escrita enquanto confere as linhas (SQLite não adiciona FK por ALTER)
                DB::statement("ALTER TABLE \"{$table}\" ADD CONSTRAINT \"{$table}_tenant_id_foreign\" FOREIGN KEY (tenant_id) REFERENCES tenant (id) NOT VALID");
                DB::statement("ALTER TABLE \"{$table}\" VALIDATE CONSTRAINT \"{$table}_tenant_id_foreign\"");
            }
        }
    }

    public function down(): void
    {
        $pg = DB::getDriverName() === 'pgsql';
        foreach ($this->owned() as $table) {
            if (! Schema::hasColumn($table, 'tenant_id')) {
                continue;
            }
            if (! $pg) {
                DB::statement("DROP INDEX IF EXISTS \"{$table}_tenant_id_index\"");
            }
            // no PostgreSQL o DROP COLUMN leva o índice e a FK junto
            DB::statement("ALTER TABLE \"{$table}\" DROP COLUMN tenant_id");
        }
    }

    /** @return list<string> */
    private function owned(): array
    {
        $names = array_map(fn (array $t) => (string) $t['name'], Schema::getTables());

        return array_values(array_filter($names, fn (string $n) => ! in_array($n, self::GLOBAL, true) && ! str_starts_with($n, 'sqlite_')));
    }
};
