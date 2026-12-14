<?php

namespace App\Tenancy;

use App\Support\ApiProblem;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Cotas POR TENANT (roadmap, seções 12 e 14): um cliente ruidoso não consome a cota dos outros. Desligada a multiempresa não faz nada (os
 * limites por usuário de sempre continuam). Ligada, cada recurso tem um teto por janela contado por tenant, configurável em bpm.quotas.
 * Estouro devolve 429 (RFC 7807) sem revelar o uso de outros tenants.
 */
final class TenantQuota
{
    /** Teto por janela de um recurso ('reports', 'uploads'); 0 ou ausente = sem teto. */
    public static function attempt(string $resource, int $decaySeconds): void
    {
        if (! TenancyConfig::fromConfig()->enabled || ! app(TenantContext::class)->has()) {
            return;
        }
        $max = (int) config("bpm.quotas.{$resource}", 0);
        if ($max <= 0) {
            return;
        }
        $key = "quota:{$resource}:".app(TenantContext::class)->id();
        if (RateLimiter::tooManyAttempts($key, $max)) {
            throw new ApiProblem(429, 'Limite do cliente atingido', 'O limite de uso deste cliente para este recurso foi atingido. Tente novamente mais tarde.', 'tenant_quota_exceeded');
        }
        RateLimiter::hit($key, $decaySeconds);
    }

    /** Limites da API por requisição: por usuário (como sempre) e, com a multiempresa ligada, também o total do tenant. @return list<\Illuminate\Cache\RateLimiting\Limit> */
    public static function apiLimits(?string $userKey): array
    {
        $perUser = Limit::perMinute((int) config('bpm.quotas.api_user_per_minute', 240));
        if (! TenancyConfig::fromConfig()->enabled || ! app(TenantContext::class)->has()) {
            return [$perUser->by($userKey ?? '')];
        }
        $tenant = app(TenantContext::class)->id();

        return [
            $perUser->by($tenant.':'.($userKey ?? '')),
            Limit::perMinute((int) config('bpm.quotas.api_tenant_per_minute', 2400))->by('tenant:'.$tenant),
        ];
    }
}
