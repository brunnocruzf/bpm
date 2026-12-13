<?php

namespace App\Tenancy;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Acesso por query builder (DB::table) sem passar pelo Eloquent. Desligada a multiempresa devolve o builder puro. Ligada, filtra por
 * tenant_id do contexto nas tabelas de tenant e exige contexto (falha fechada). Escritas por inserção usam stamp() para gravar o tenant.
 * Tabelas da plataforma (TenantTables::GLOBAL) e operações deliberadamente entre tenants usam DB::table direto, com o motivo comentado.
 */
final class TenantDB
{
    public static function table(string $table): Builder
    {
        $query = DB::table($table);
        if (TenancyConfig::fromConfig()->enabled && ! in_array($table, TenantTables::GLOBAL, true)) {
            $query->where($table.'.tenant_id', app(TenantContext::class)->id());
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function stamp(array $row): array
    {
        $tenantId = app(TenantStamp::class)->id();
        if (TenancyConfig::fromConfig()->enabled && isset($row['tenant_id']) && (string) $row['tenant_id'] !== $tenantId) {
            throw new \LogicException('Tentativa de gravar registro em outro tenant.');
        }
        if (! isset($row['tenant_id']) && $tenantId !== null) {
            $row['tenant_id'] = $tenantId;
        }

        return $row;
    }
}
