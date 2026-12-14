<?php

namespace App\Tenancy;

use App\Models\Tenant;
use Throwable;

/** Resumo da multiempresa para o health de prontidão: modo, estratégia e contagens. Nunca lista nomes de tenants nem domínios. */
final class TenancyStatus
{
    /** @return array<string, mixed> */
    public static function summary(): array
    {
        $config = TenancyConfig::fromConfig();
        try {
            $active = Tenant::query()->where('status', Tenant::STATUS_ACTIVE)->count();
        } catch (Throwable) {
            $active = null;
        }
        $foundation = DataFoundation::ready();

        return [
            'mode' => $config->enabled ? 'enabled' : 'disabled',
            'strategy' => $config->strategy,
            'activeTenants' => $active,
            'dataFoundation' => $foundation,
            'rlsActive' => $config->strategy === 'shared+rls' && TenantRls::enforced(),
            // desligada com mais de um tenant ativo entregaria tudo ao tenant legado; ligada sem fundação de dados é recusada no boot
            'divergence' => ($config->enabled && ! $foundation) || (! $config->enabled && $active !== null && $active > 1),
        ];
    }
}
