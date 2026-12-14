<?php

namespace App\Tenancy;

use App\Models\Tenant;

/**
 * O tenant legado é o da organização desta instância (BPM_TENANT_LEGACY_KEY): o único que pode usar o que vem do AMBIENTE
 * (Entra, SMTP, objetos antigos do armazenamento, dados antigos do engine). Um tenant novo nasce sem herdar nada da TMSA.
 */
final class LegacyTenant
{
    /** Desligada a multiempresa há um tenant só e ele é o legado. Ligada, só o tenant do contexto cuja chave é a do legado. */
    public static function isCurrent(): bool
    {
        if (! TenancyConfig::fromConfig()->enabled) {
            return true;
        }
        $slug = TenancyConfig::fromConfig()->legacyKey;

        return $slug !== '' && Tenant::query()->whereKey(app(TenantContext::class)->id())->whereRaw('lower(slug) = ?', [$slug])->exists();
    }

    /** O tenant que guarda o que é da plataforma (o legado da instância). Null quando ainda não há tenant cadastrado. */
    public static function model(): ?Tenant
    {
        $slug = strtolower(trim((string) config('bpm.organization.key')));

        return $slug === '' ? null : Tenant::query()->whereRaw('lower(slug) = ?', [$slug])->first();
    }
}
