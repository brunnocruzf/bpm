<?php

namespace App\Tenancy;

use App\Models\Tenant;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Queue;
use LogicException;

/**
 * Contexto de tenant em filas e workers (roadmap, Fase 3). Desligada a multiempresa não faz nada.
 * Ligada: todo job carrega o tenant no payload (despachar sem contexto falha), o worker recusa job sem tenant ou de tenant não ativo,
 * liga o contexto durante o job e o devolve ao que era ao terminar (sucesso, falha ou exceção), de modo que dois jobs seguidos de
 * tenants diferentes no MESMO processo de worker nunca herdam o contexto um do outro.
 */
final class TenancyQueue
{
    public const PAYLOAD_KEY = 'bpm_tenant_id';

    /** @var array<int, Tenant|null> contexto anterior por job em execução */
    private static array $previous = [];

    public static function register(): void
    {
        Queue::createPayloadUsing(function () {
            return TenancyConfig::fromConfig()->enabled ? [self::PAYLOAD_KEY => app(TenantContext::class)->id()] : [];
        });

        Queue::before(fn (JobProcessing $event) => self::enter($event));
        Queue::after(fn (JobProcessed $event) => self::leave($event->job));
        Queue::failing(fn (JobFailed $event) => self::leave($event->job));
        Queue::exceptionOccurred(fn (JobExceptionOccurred $event) => self::leave($event->job));
    }

    private static function enter(JobProcessing $event): void
    {
        if (! TenancyConfig::fromConfig()->enabled) {
            return;
        }
        $tenantId = $event->job->payload()[self::PAYLOAD_KEY] ?? null;
        if (! is_string($tenantId) || $tenantId === '') {
            throw new LogicException('Job sem tenant no payload: recusado (multiempresa ligada).');
        }
        $tenant = Tenant::query()->find($tenantId);
        if ($tenant === null || ! $tenant->isActive()) {
            throw new LogicException('Job de tenant inexistente ou não ativo: recusado.');
        }
        self::$previous[spl_object_id($event->job)] = app(TenantContext::class)->swap($tenant);
    }

    private static function leave(object $job): void
    {
        $key = spl_object_id($job);
        if (array_key_exists($key, self::$previous)) {
            app(TenantContext::class)->swap(self::$previous[$key]);
            unset(self::$previous[$key]);
        }
    }
}
