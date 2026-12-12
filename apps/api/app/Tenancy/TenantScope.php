<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Escopo global de tenant (roadmap multi-tenant, Fase 2). Desligada a multiempresa (hoje) não faz nada: há um único tenant e o
 * comportamento é o de sempre. Ligada, TODA consulta Eloquent filtra por tenant_id do contexto e, sem contexto, falha (nunca devolve
 * "tudo"). É a primeira camada; o RLS do PostgreSQL é a segunda e a autorização da aplicação continua valendo.
 */
final class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (! TenancyConfig::fromConfig()->enabled) {
            return;
        }
        $builder->where($model->qualifyColumn('tenant_id'), app(TenantContext::class)->id());
    }
}
