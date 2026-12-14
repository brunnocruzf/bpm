<?php

namespace App\Tenancy;

/**
 * Nome dos canais de tempo real (Reverb) por tenant (roadmap, matriz item 18). Desligada a multiempresa o nome é o de sempre
 * (users.{id}). Ligada, leva o tenant (tenants.{tenant}.users.{id}) e a autorização do canal nega o de outro tenant.
 * O servidor informa o nome ao SPA em GET /me (realtime.channel), então o front não monta o nome sozinho.
 */
final class TenantChannel
{
    public static function user(string $userId): string
    {
        return TenancyConfig::fromConfig()->enabled ? 'tenants.'.app(TenantContext::class)->id().'.users.'.$userId : 'users.'.$userId;
    }
}
