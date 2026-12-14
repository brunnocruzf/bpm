<?php

namespace App\Tenancy;

/**
 * Identificador do tenant que pode ir para log, métrica, trace e nome de diretório sem revelar o UUID (roadmap, seção 14): HMAC estável do
 * id com o APP_KEY, 16 hex. O mesmo tenant sempre dá o mesmo valor; não há como voltar ao id sem a chave.
 */
final class TenantPseudonym
{
    public static function of(string $tenantId): string
    {
        return substr(hash_hmac('sha256', $tenantId, (string) config('app.key')), 0, 16);
    }

    /** Do contexto atual; null sem contexto ou com a multiempresa desligada. */
    public static function current(): ?string
    {
        return TenancyConfig::fromConfig()->enabled && app(TenantContext::class)->has() ? self::of(app(TenantContext::class)->id()) : null;
    }
}
