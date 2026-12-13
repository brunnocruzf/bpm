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
        // Fase 2, parte 4b (ADR-0041): tenant_id deixa de ter DEFAULT. Desde a parte 4a o código grava o tenant explicitamente (Eloquent via
        // BelongsToTenant, DB::table via TenantDB::stamp), então o DEFAULT só servia de rede de segurança para código antigo. Sem ele, uma
        // gravação sem tenant falha no banco (NOT NULL) em vez de cair em silêncio no tenant legado. SQLite não altera DEFAULT por ALTER:
        // só o PostgreSQL (produção) perde o DEFAULT; os testes cobrem a gravação explícita.
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        foreach ($this->owned() as $table) {
            DB::statement("ALTER TABLE \"{$table}\" ALTER COLUMN tenant_id DROP DEFAULT");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        $slug = strtolower(trim((string) config('bpm.organization.key', 'tmsa'))) ?: 'tmsa';
        $legacy = DB::table('tenant')->whereRaw('lower(slug) = ?', [$slug])->value('id');
        if (! is_string($legacy) || ! Str::isUuid($legacy)) {
            throw new RuntimeException('Tenant legado não encontrado para restaurar o DEFAULT.');
        }
        foreach ($this->owned() as $table) {
            DB::statement("ALTER TABLE \"{$table}\" ALTER COLUMN tenant_id SET DEFAULT '{$legacy}'");
        }
    }

    /** @return list<string> */
    private function owned(): array
    {
        $names = array_map(fn (array $t) => (string) $t['name'], Schema::getTables());

        return array_values(array_filter($names, fn (string $n) => ! in_array($n, self::GLOBAL, true) && Schema::hasColumn($n, 'tenant_id')));
    }
};
