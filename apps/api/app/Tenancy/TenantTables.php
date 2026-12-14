<?php

namespace App\Tenancy;

use Illuminate\Support\Facades\Schema;

/**
 * Classificação das tabelas (roadmap multi-tenant, seção 9, item 32): toda tabela é DA PLATAFORMA (lista explícita abaixo) ou
 * DE TENANT (tem tenant_id). Tabela nova fora desta lista sem tenant_id falha no teste estrutural (TenantTablesTest).
 */
final class TenantTables
{
    /**
     * Tabelas globais intencionais: infraestrutura do framework, cadastro de tenants e o que é da instância inteira
     * (backup do banco todo e a guarda do expurgo de auditoria). Acrescentar aqui é decisão de segurança.
     *
     * @var list<string>
     */
    public const GLOBAL = [
        'migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
        'tenant', 'tenant_domain', 'tenant_support_access', 'tenant_export', 'tenant_purge_request',
        'backup_catalog', 'backup_job', 'audit_purge_guard',
    ];

    /** @return list<string> */
    public static function owned(): array
    {
        $names = array_map(fn (array $t) => (string) $t['name'], Schema::getTables());

        return array_values(array_filter($names, fn (string $n) => ! in_array($n, self::GLOBAL, true) && ! str_starts_with($n, 'sqlite_')));
    }
}
