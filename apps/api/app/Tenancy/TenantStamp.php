<?php

namespace App\Tenancy;

use App\Models\Tenant;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Tenant que TODA gravação leva (roadmap, Fase 2, parte 4). Ligada a multiempresa é o do contexto (falha sem contexto). Desligada é o
 * tenant legado da organização desta instância, buscado uma vez por requisição/job (registrado como scoped). Assim o código não depende
 * mais do DEFAULT do banco para preencher tenant_id, e o DEFAULT pode sair numa entrega seguinte.
 */
final class TenantStamp
{
    private bool $resolved = false;

    private ?string $legacyId = null;

    public function id(): ?string
    {
        if (TenancyConfig::fromConfig()->enabled) {
            return app(TenantContext::class)->id();
        }
        if (! $this->resolved) {
            $this->resolved = true;
            try {
                $slug = strtolower(trim((string) config('bpm.organization.key')));
                $this->legacyId = $slug !== '' && Schema::hasTable('tenant')
                    ? Tenant::query()->whereRaw('lower(slug) = ?', [$slug])->value('id')
                    : null;
            } catch (Throwable) {
                $this->legacyId = null;
            }
        }

        return $this->legacyId;
    }
}
