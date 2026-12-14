<?php

namespace App\Tenancy;

use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Support\ApiProblem;
use Illuminate\Http\Request;

/**
 * Endereços que dependem do tenant (roadmap, seção 8). Desligada a multiempresa tudo é como sempre (APP_URL/FRONTEND_URL e URL assinada sem
 * tenant). Ligada: links de e-mail e redirecionamentos usam o domínio PRIMÁRIO do tenant, nunca o APP_URL global nem um destino vindo do
 * cliente, e a URL assinada de download carrega o tenant (a assinatura de A não vale no host de B).
 */
final class TenantUrls
{
    /** Base do front (sem barra final): domínio primário ativo do tenant do contexto, ou a configuração global. */
    public static function frontend(): string
    {
        $global = rtrim((string) config('app.frontend_url', config('app.url')), '/');
        if (! TenancyConfig::fromConfig()->enabled || ! app(TenantContext::class)->has()) {
            return $global;
        }
        $tenantId = app(TenantContext::class)->id();
        $domain = TenantDomain::query()->where('tenant_id', $tenantId)->where('status', TenantDomain::STATUS_ACTIVE)->orderByDesc('is_primary')->orderBy('hostname')->first();
        if ($domain === null) {
            return $global;
        }
        $scheme = parse_url($global, PHP_URL_SCHEME) ?: 'https';

        return "{$scheme}://{$domain->hostname}";
    }

    /** Base do front de UM tenant (domínio principal ativo; senão o primeiro cadastrado). Null sem nenhum endereço. Independe do contexto e da chave. */
    public static function baseFor(Tenant $tenant): ?string
    {
        $domain = TenantDomain::query()->where('tenant_id', $tenant->id)->where('status', '!=', TenantDomain::STATUS_RELEASED)
            ->orderByRaw("case when status = 'active' then 0 else 1 end")->orderByDesc('is_primary')->orderBy('hostname')->first();
        if ($domain === null) {
            return null;
        }
        $scheme = parse_url((string) config('app.frontend_url', config('app.url')), PHP_URL_SCHEME) ?: 'https';

        return "{$scheme}://{$domain->hostname}";
    }

    /** Parâmetros extras da URL assinada: o tenant, só com a multiempresa ligada. @return array<string, string> */
    public static function signedParams(): array
    {
        return TenancyConfig::fromConfig()->enabled && app(TenantContext::class)->has() ? ['t' => app(TenantContext::class)->id()] : [];
    }

    /** A URL assinada só vale no host do tenant que a emitiu. */
    public static function assertSignedTenant(Request $request): void
    {
        if (! TenancyConfig::fromConfig()->enabled) {
            return;
        }
        if (! app(TenantContext::class)->has() || (string) $request->query('t') !== app(TenantContext::class)->id()) {
            throw ApiProblem::forbidden('Link inválido ou expirado.', 'invalid_signature');
        }
    }

    public static function tenantOf(string $hostname): ?Tenant
    {
        return Tenant::query()->whereIn('id', TenantDomain::query()->whereRaw('lower(hostname) = ?', [strtolower($hostname)])->select('tenant_id'))->first();
    }
}
