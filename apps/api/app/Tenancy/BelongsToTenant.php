<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Model de tabela de tenant (tem tenant_id). Com a multiempresa ligada, o escopo global filtra as consultas e a criação grava o
 * tenant do contexto; tentar gravar outro tenant é recusado (não é "corrigido em silêncio": a tentativa é sinal). Desligada, a
 * criação deixa o DEFAULT do banco (tenant legado). Proibido remover este escopo no código de aplicação (teste de lint).
 *
 * @mixin Model
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (Model $model): void {
            // ligada: o tenant do contexto (e outro tenant é recusado); desligada: o tenant legado, sem depender do DEFAULT do banco
            $tenantId = app(TenantStamp::class)->id();
            $given = $model->getAttribute('tenant_id');
            if (TenancyConfig::fromConfig()->enabled && $given !== null && (string) $given !== $tenantId) {
                throw new LogicException('Tentativa de gravar registro em outro tenant.');
            }
            if ($given === null && $tenantId !== null) {
                $model->setAttribute('tenant_id', $tenantId);
            }
        });
    }

    /**
     * Rede de segurança que não depende de eventos do Eloquent (Event::fake(), Model::withoutEvents): o tenant é gravado aqui também.
     * Ligada a multiempresa sem contexto falha, e desligada grava o tenant legado.
     */
    protected function performInsert(Builder $query)
    {
        if ($this->getAttribute('tenant_id') === null && ($tenantId = app(TenantStamp::class)->id()) !== null) {
            $this->setAttribute('tenant_id', $tenantId);
        }

        return parent::performInsert($query);
    }
}
