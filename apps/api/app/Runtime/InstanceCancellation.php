<?php

namespace App\Runtime;

use App\Engine\EngineCommandDispatcher;
use App\Flow\StageCatalog;
use App\Models\AuditEvent;
use App\Models\EngineCommand;
use App\Models\InstanceLink;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion;
use App\Models\TaskDraft;
use App\Models\TaskProjection;
use App\Models\User;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use App\Support\Correlation;
use Illuminate\Support\Facades\DB;

/**
 * Cancelar solicitação (N01): o pedido, a auditoria e o CANCEL no outbox entram na mesma transação; o worker encerra a
 * instância no engine (esperando um COMPLETE anterior da mesma instância) e a projeção marca tudo como cancelado.
 * Nada é desfeito em sistema externo: integrações de escrita já concluídas só exigem confirmação de quem cancela.
 */
class InstanceCancellation
{
    public function __construct(private readonly EngineCommandDispatcher $dispatcher) {}

    /** @return array{allowed:bool, blockedReason:?string, completedIntegrations:list<array{name:string, stageName:string, at:string}>} */
    public function info(ProcessInstance $instance, User $user): array
    {
        $block = Access::cancelBlock($user, $instance);

        return ['allowed' => $block === null, 'blockedReason' => $block, 'completedIntegrations' => $block === null ? $this->completedIntegrations($instance) : []];
    }

    /** @return array{status:string, requestedAt:string, cancelledAt:?string, byName:string, reason:string}|null */
    public function present(ProcessInstance $instance): ?array
    {
        if ($instance->cancel_requested_at === null) {
            return null;
        }

        return [
            'status' => $instance->cancelled_at ? 'done' : 'requested',
            'requestedAt' => $instance->cancel_requested_at->toIso8601String(),
            'cancelledAt' => $instance->cancelled_at?->toIso8601String(),
            'byName' => (string) User::whereKey($instance->cancelled_by)->value('name'),
            'reason' => (string) $instance->cancel_reason,
        ];
    }

    public function request(ProcessInstance $instance, User $user, string $reason, bool $confirmIntegrations): ProcessInstance
    {
        $commands = DB::transaction(function () use ($instance, $user, $reason, $confirmIntegrations) {
            $instance = ProcessInstance::with('catalog')->lockForUpdate()->findOrFail($instance->id);
            $this->assertAllowed($instance, $user);
            $integrations = $this->completedIntegrations($instance);
            if ($integrations !== [] && ! $confirmIntegrations) {
                throw new ApiProblem(409, 'Confirme o cancelamento', 'Esta solicitação já gravou dados em outro sistema. O cancelamento não desfaz esses registros; confirme para continuar.',
                    'integrations_confirmation_required', [], ['completedIntegrations' => $integrations]);
            }

            $open = TaskProjection::where('process_instance_id', $instance->id)->whereIn('status', [TaskProjection::OPEN, TaskProjection::CLAIMED])->pluck('id')->all();
            $instance->update(['cancel_requested_at' => now(), 'cancelled_by' => $user->id, 'cancel_reason' => $reason]);
            // o que estava sendo preenchido nas etapas abertas não vale mais; anexos e submissões ficam
            TaskDraft::whereIn('task_projection_id', $open)->delete();
            $event = AuditLogger::record('instance.cancel_requested', 'process_instance', $instance->id,
                ['reason' => $reason, 'integrationsKept' => count($integrations)], $instance->id, $user, context: ['object_name' => $instance->number]);

            $command = $this->command($instance, $open, $event->id);

            // N12: cancelar a mãe cancela as filhas em andamento
            return [$command, ...$this->cascade($instance, $user)];
        });
        foreach ($commands as $command) {
            $this->dispatcher->dispatch($command);
        }

        return $instance->fresh(['catalog', 'definitionVersion']);
    }

    /** @param list<string> $open */
    private function command(ProcessInstance $instance, array $open, ?string $causationId): EngineCommand
    {
        return EngineCommand::create([
            'idempotency_key' => 'cancel:'.$instance->id,
            'command' => EngineCommand::CANCEL,
            'process_instance_id' => $instance->id,
            'payload' => ['openTaskIds' => $open],
            'state' => EngineCommand::PENDING,
            'correlation_id' => Correlation::id(),
            'causation_id' => $causationId,
            'available_at' => now(),
        ]);
    }

    /**
     * Cancela as solicitações filhas ainda em andamento (e as filhas delas), sem as checagens de quem pede.
     *
     * @return list<EngineCommand>
     */
    private function cascade(ProcessInstance $parent, User $user): array
    {
        $commands = [];
        foreach (InstanceLink::where('parent_instance_id', $parent->id)->whereNotNull('child_instance_id')->get() as $link) {
            $child = ProcessInstance::lockForUpdate()->find($link->child_instance_id);
            if (! $child || $child->cancel_requested_at !== null || in_array($child->status, [ProcessInstance::COMPLETED, ProcessInstance::CANCELLED], true)) {
                continue;
            }
            $open = TaskProjection::where('process_instance_id', $child->id)->whereIn('status', [TaskProjection::OPEN, TaskProjection::CLAIMED])->pluck('id')->all();
            $reason = 'A solicitação mãe '.$parent->number.' foi cancelada.';
            $child->update(['cancel_requested_at' => now(), 'cancelled_by' => $user->id, 'cancel_reason' => $reason]);
            TaskDraft::whereIn('task_projection_id', $open)->delete();
            $event = AuditLogger::record('instance.cancel_requested', 'process_instance', $child->id, ['reason' => $reason, 'integrationsKept' => 0, 'cascade' => true], $child->id, $user, context: ['object_name' => $child->number]);
            $commands[] = $this->command($child, $open, $event->id);
            array_push($commands, ...$this->cascade($child, $user));
        }

        return $commands;
    }

    /** Solicitação sem instância no engine (o START falhou): encerra só aqui. */
    public static function closeLocally(ProcessInstance $instance): void
    {
        $instance->update(['status' => ProcessInstance::CANCELLED, 'result' => 'cancelado', 'ended_at' => now()]);
        TaskProjection::where('process_instance_id', $instance->id)->whereIn('status', TaskProjection::ACTIVE)->update(['status' => TaskProjection::CANCELLED]);
    }

    private function assertAllowed(ProcessInstance $instance, User $user): void
    {
        $block = Access::cancelBlock($user, $instance);
        match ($block) {
            null => null,
            'closed' => throw new ApiProblem(409, 'Solicitação encerrada', 'Esta solicitação já foi encerrada ou cancelada.', 'instance_closed'),
            'cancelling' => throw new ApiProblem(409, 'Cancelamento em andamento', 'O cancelamento desta solicitação já foi pedido e está sendo processado.', 'cancel_pending'),
            'test' => throw new ApiProblem(409, 'Solicitação de teste', 'Solicitações de teste são encerradas pelo botão "Encerrar teste".', 'test_instance'),
            'stage_completed' => throw new ApiProblem(403, 'Cancelamento não permitido', 'A solicitação já passou da primeira etapa. Peça o cancelamento a quem gerencia o processo.', 'cancel_forbidden', [], ['blockedReason' => $block]),
            'requester_disabled' => throw new ApiProblem(403, 'Cancelamento não permitido', 'Neste fluxo, quem abriu a solicitação não pode cancelá-la. Peça o cancelamento a quem gerencia o processo.', 'cancel_forbidden', [], ['blockedReason' => $block]),
            default => throw new ApiProblem(403, 'Cancelamento não permitido', 'Você não tem permissão para cancelar esta solicitação.', 'cancel_forbidden', [], ['blockedReason' => $block]),
        };
    }

    /** @return list<array{name:string, stageName:string, at:string}> */
    private function completedIntegrations(ProcessInstance $instance): array
    {
        $operations = StageCatalog::serviceOperations();

        return AuditEvent::where('process_instance_id', $instance->id)->where('action', 'integration.completed')->orderBy('occurred_at')->get()
            ->map(function (AuditEvent $e) use ($operations) {
                $operation = (string) ($e->data['operation'] ?? '');

                return [
                    'name' => (string) ($operations[$operation]['label'] ?? $operation),
                    'stageName' => (string) ProcessStageVersion::whereKey($e->entity_id)->value('name'),
                    'at' => $e->occurred_at->toIso8601String(),
                ];
            })->values()->all();
    }
}
