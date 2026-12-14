<?php

namespace App\Tenancy;

/**
 * Prefixo de chave de cache e de lock por tenant (roadmap, Fase 3): com a multiempresa ligada, "bpm:setting:x" de um tenant nunca
 * responde por outro. Desligada o prefixo é vazio e as chaves são as de sempre (nada invalida no deploy). O cache da plataforma
 * (chaves públicas JWKS, throttle do SuperAdmin) não leva prefixo de propósito.
 */
final class TenantCache
{
    public static function prefix(): string
    {
        return TenancyConfig::fromConfig()->enabled ? 't:'.app(TenantContext::class)->id().':' : '';
    }
}
