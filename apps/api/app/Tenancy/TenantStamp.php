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
    private ?string $legacyId = null;

    public function id(): ?string
    {
        if (TenancyConfig::fromConfig()->enabled) {
            return app(TenantContext::class)->id();
        }
        if ($this->legacyId === null) {
            $this->legacyId = $this->lookup();
        }

        return $this->legacyId;
    }

    /**
     * Desligada a multiempresa há um tenant só: o da chave da organização ou, se a chave não bate com nenhum (organização renomeada,
     * banco restaurado), o tenant ativo mais antigo. Resultado nulo não é guardado: a próxima gravação tenta de novo.
     */
    private function lookup(): ?string
    {
        try {
            if (! Schema::hasTable('tenant')) {
                return null;
            }
            $slug = strtolower(trim((string) config('bpm.organization.key')));
            $id = $slug !== '' ? Tenant::query()->whereRaw('lower(slug) = ?', [$slug])->value('id') : null;

            return $id ?? Tenant::query()->where('status', '!=', Tenant::STATUS_ARCHIVED)->orderBy('created_at')->orderBy('id')->value('id');
        } catch (Throwable) {
            return null;
        }
    }
}
