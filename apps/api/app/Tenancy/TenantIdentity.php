<?php

namespace App\Tenancy;

use App\Models\Tenant;

/**
 * Nome da organização e do produto nos PADRÕES de configuração (identidade visual, remetente, rodapé de relatório). O tenant legado
 * mantém os nomes do ambiente; um tenant novo nasce com o próprio nome e nunca com o da TMSA (ADR-0048).
 */
final class TenantIdentity
{
    public static function orgName(): string
    {
        return self::own()->name ?? (string) config('bpm.organization.name');
    }

    public static function appName(string $fallback): string
    {
        return self::own() !== null ? 'BPM' : $fallback;
    }

    private static function own(): ?Tenant
    {
        if (! TenancyConfig::fromConfig()->enabled || LegacyTenant::isCurrent()) {
            return null;
        }

        return app(TenantContext::class)->tenant();
    }
}
