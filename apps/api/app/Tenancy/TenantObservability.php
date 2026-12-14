<?php

namespace App\Tenancy;

use App\Models\Tenant;
use Illuminate\Support\Facades\Log;

/**
 * Tenant PSEUDONIMIZADO no contexto de log (roadmap, seção 14), junto do correlation_id: toda linha de log de requisição, job ou comando agendado
 * carrega `tenant` e nunca o UUID. Só com a multiempresa ligada; sem contexto, o campo sai do log.
 */
final class TenantObservability
{
    public static function sync(?Tenant $tenant): void
    {
        if (! TenancyConfig::fromConfig()->enabled) {
            return;
        }
        if ($tenant === null) {
            Log::withoutContext(['tenant']);

            return;
        }
        Log::withContext(['tenant' => TenantPseudonym::of((string) $tenant->getKey())]);
    }
}
