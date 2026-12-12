<?php

namespace App\Tenancy;

use App\Models\Tenant;
use App\Models\TenantDomain;

/**
 * Resolve o tenant pelo nome de host contra tenant_domain, por IGUALDADE do host normalizado.
 * Falha fechada e sem pistas: host inexistente, domínio pending/suspended/released e tenant não ativo devolvem o mesmo null,
 * de modo que quem chama responde igual nos três casos (nada de revelar se o host existe).
 */
final class TenantResolver
{
    public function resolve(?string $host): ?Tenant
    {
        $normalized = HostNormalizer::normalize($host);
        if ($normalized === null) {
            return null;
        }

        $domain = TenantDomain::query()
            ->whereRaw('lower(hostname) = ?', [$normalized])
            ->where('status', TenantDomain::STATUS_ACTIVE)
            ->first();
        if ($domain === null) {
            return null;
        }

        $tenant = Tenant::query()->find($domain->tenant_id);

        return $tenant !== null && $tenant->isActive() ? $tenant : null;
    }
}
