<?php

namespace App\Tenancy;

use App\Models\Tenant;
use LogicException;

/**
 * Contexto de tenant IMUTÁVEL da requisição (ou do job). Registrado como scoped: o contêiner descarta entre requisições e
 * o Octane/queue worker o redefine a cada ciclo. Não existe "tenant atual implícito": quem pede sem contexto recebe erro, e
 * não null, porque um null silencioso vira consulta sem escopo.
 */
final class TenantContext
{
    private ?Tenant $tenant = null;

    public function bind(Tenant $tenant): void
    {
        if ($this->tenant !== null && $this->tenant->getKey() !== $tenant->getKey()) {
            throw new LogicException('O contexto de tenant é imutável: já está ligado a outro tenant.');
        }
        $this->tenant = $tenant;
        TenantRls::setTenant((string) $tenant->getKey());
        TenantObservability::sync($tenant);
    }

    public function has(): bool
    {
        return $this->tenant !== null;
    }

    public function tenant(): Tenant
    {
        return $this->tenant ?? throw new LogicException('Sem contexto de tenant: a operação não pode seguir sem escopo.');
    }

    public function id(): string
    {
        return (string) $this->tenant()->getKey();
    }

    /** Troca o contexto (job ou comando por tenant) e devolve o anterior para ser restaurado. Uso interno de filas e do agendador. */
    public function swap(?Tenant $tenant): ?Tenant
    {
        $previous = $this->tenant;
        $this->tenant = $tenant;
        TenantRls::setTenant($tenant === null ? null : (string) $tenant->getKey());
        TenantObservability::sync($tenant);

        return $previous;
    }

    /** Executa $callback com o contexto ligado a $tenant e restaura o anterior (mesmo em exceção). */
    public function runAs(Tenant $tenant, callable $callback): mixed
    {
        $previous = $this->swap($tenant);
        try {
            return $callback();
        } finally {
            $this->swap($previous);
        }
    }

    /** Limpa ao final da requisição/job (middleware terminável e JobProcessed). */
    public function clear(): void
    {
        $this->tenant = null;
        TenantRls::setTenant(null);
        TenantObservability::sync(null);
    }
}
