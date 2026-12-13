<?php

namespace App\Tenancy;

use App\Support\ApiProblem;

/**
 * Chaves de objeto (anexos, identidade visual, fotos, relatórios, base de conhecimento) por tenant (roadmap, Fase 3).
 * Desligada a multiempresa o prefixo é vazio e as chaves são as de sempre. Ligada, objetos NOVOS ficam em tenants/<uuid>/...
 * e toda leitura confere o dono da chave: chave com prefixo de outro tenant, ou chave antiga (sem prefixo) lida por quem não é o
 * tenant legado, responde como inexistente. Objetos antigos NÃO são movidos: a coluna object_key guarda a chave completa.
 */
final class TenantStorage
{
    public static function prefix(): string
    {
        return TenancyConfig::fromConfig()->enabled ? 'tenants/'.app(TenantContext::class)->id().'/' : '';
    }

    public static function guard(string $key): string
    {
        if (! TenancyConfig::fromConfig()->enabled) {
            return $key;
        }
        $own = self::prefix();
        if (str_starts_with($key, 'tenants/')) {
            return str_starts_with($key, $own) ? $key : throw ApiProblem::notFound();
        }

        // chave anterior à multiempresa: só o tenant legado a enxerga
        return LegacyTenant::isCurrent() ? $key : throw ApiProblem::notFound();
    }
}
