<?php

namespace App\Tenancy;

use App\Models\Tenant;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/**
 * Agendamento de comandos de tenant (roadmap, Fase 3). Desligada a multiempresa é exatamente Schedule::command(): nada muda.
 * Ligada, o comando roda uma vez POR tenant ativo, com o contexto ligado (inclusive os jobs que ele despachar), em vez de uma vez
 * para a instância inteira. Tenant suspenso não executa nada (timers e filas dele ficam parados). Falha de um tenant não impede os demais.
 * Comandos da plataforma (backup do banco, verificação do OpenAPI, expurgo de auditoria por instância) continuam em Schedule::command().
 */
final class TenantSchedule
{
    public static function command(string $command): Event
    {
        if (! TenancyConfig::fromConfig()->enabled) {
            return Schedule::command($command);
        }

        return Schedule::call(function () use ($command): void {
            foreach (Tenant::query()->where('status', Tenant::STATUS_ACTIVE)->orderBy('slug')->get() as $tenant) {
                try {
                    app(TenantContext::class)->runAs($tenant, fn () => Artisan::call($command));
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        })->name($command);
    }
}
