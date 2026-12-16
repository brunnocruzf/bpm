<?php

namespace App\Runtime;

use App\Approval\ApprovalRounds;
use App\Authorization\Permissions;
use App\Decision\DecisionRuntime;
use App\Engine\EngineCommandDispatcher;
use App\Forms\SubmissionContext;
use App\Forms\SubmissionProcessor;
use App\Models\BpmGroup;
use App\Models\EngineCommand;
use App\Models\FormSubmission;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion;
use App\Models\TaskDraft;
use App\Models\TaskProjection;
use App\Models\User;
use App\Notifications\Notifier;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use App\Support\Correlation;
use Illuminate\Support\Facades\DB;

/**
 * Transições de tarefa: claim, liberar, reatribuir, rascunho e conclusão.
 * Conclusão: valida atribuição, versão (ETag), payload; grava submissão, contexto,
 * auditoria e comando COMPLETE na mesma transação. Sem atomicidade distribuída:
 * a tarefa fica "completing" até o engine confirmar.
 */
class TaskService
{
    public function __construct(
        private readonly SubmissionProcessor $processor,
        private readonly AttachmentService $attachments,
        private readonly SupplierActionService $actions,
        private readonly EngineCommandDispatcher $dispatcher,
        private readonly AssignmentResolver $assignments,
    ) {}

    /** Segregação de funções (config.separation): a recusa entra na auditoria, fora da transação que ela cancelaria. */
    private function refuseRequester(User $user, TaskProjection $task, string $action): void
    {
        if ($block = Access::requesterBlock($user, $task)) {
            AuditLogger::record('task.requester_blocked', 'task_projection', $task->id, ['action' => $action, 'stage' => $task->name], $task->process_instance_id, context: ['object_name' => $task->name]);
            throw ApiProblem::forbidden($block['message'], $block['code']);
        }
    }

    public function claim(User $user, TaskProjection $task): TaskProjection
    {
        $this->refuseRequester($user, $task, 'claim');

        return DB::transaction(function () use ($user, $task) {
            $task = TaskProjection::whereKey($task->id)->lockForUpdate()->firstOrFail();
            if ($task->assignee_id === $user->id && $task->status === TaskProjection::CLAIMED) {
                return $task;
            }
            if ($task->status !== TaskProjection::OPEN || $task->assignee_id !== null) {
                throw ApiProblem::conflict('Esta tarefa já foi assumida por outra pessoa ou não está mais disponível.', 'task_unavailable');
            }
            if (! Access::canClaim($user, $task)) {
                $block = Access::claimBlock($user, $task);
                throw ApiProblem::forbidden($block['message'] ?? 'Você não pode assumir esta tarefa.', $block['code'] ?? 'task_claim_forbidden');
            }
            $task->update(['status' => TaskProjection::CLAIMED, 'assignee_id' => $user->id, 'claimed_at' => now(), 'row_version' => $task->row_version + 1]);
            AuditLogger::record('task.claimed', 'task_projection', $task->id, [], $task->process_instance_id);

            return $task;
        });
    }

    public function release(User $user, TaskProjection $task): TaskProjection
    {
        return DB::transaction(function () use ($user, $task) {
            $task = TaskProjection::whereKey($task->id)->lockForUpdate()->firstOrFail();
            if ($task->status !== TaskProjection::CLAIMED || ($task->assignee_id !== $user->id && ! Permissions::allows($user, Permissions::PROCESSES_MANAGE))) {
                throw ApiProblem::conflict('Somente quem assumiu a tarefa pode liberá-la.', 'task_not_claimed');
            }
            if ($task->candidate_group === null) {
                throw ApiProblem::conflict('Esta tarefa foi atribuída diretamente e não tem grupo para onde voltar. Peça a reatribuição a um administrador de processos.', 'task_directly_assigned');
            }
            $task->update(['status' => TaskProjection::OPEN, 'assignee_id' => null, 'claimed_at' => null, 'row_version' => $task->row_version + 1]);
            AuditLogger::record('task.released', 'task_projection', $task->id, [], $task->process_instance_id);

            return $task;
        });
    }

    public function reassign(User $user, TaskProjection $task, string $targetUserId, string $justification): TaskProjection
    {
        if (! Permissions::allows($user, Permissions::PROCESSES_MANAGE)) {
            throw ApiProblem::forbidden('Reatribuição exige a permissão de administrar processos.');
        }
        $justification = trim(strip_tags($justification));
        if (mb_strlen($justification) < 10) {
            throw ApiProblem::validation(['justification' => ['Informe uma justificativa (mínimo 10 caracteres).']]);
        }
        if ($task->candidate_group === null) {
            // atribuição direta: sem grupo para conferir, vale a elegibilidade da regra da etapa
            $reason = $this->assignments->ineligibility($targetUserId, $task->stage, $task->instance);
            if ($reason !== null) {
                throw ApiProblem::validation(['userId' => ['Não é possível reatribuir: '.AssignmentResolver::REASONS[$reason]]]);
            }
            $target = User::findOrFail($targetUserId);
        } else {
            $target = User::where('id', $targetUserId)->where('is_active', true)->first();
            if ($block = Access::targetBlock($target ?? User::find($targetUserId), $task)) {
                throw ApiProblem::validation(['userId' => [$block['message']]]);
            }
            $target = User::findOrFail($targetUserId);
        }

        return DB::transaction(function () use ($task, $target, $justification) {
            $task = TaskProjection::whereKey($task->id)->lockForUpdate()->firstOrFail();
            if (! in_array($task->status, [TaskProjection::OPEN, TaskProjection::CLAIMED], true)) {
                throw ApiProblem::conflict('A tarefa não está mais aberta.', 'task_unavailable');
            }
            $previous = $task->assignee_id;
            $task->update(['status' => TaskProjection::CLAIMED, 'assignee_id' => $target->id, 'claimed_at' => now(), 'reminded_at' => null, 'row_version' => $task->row_version + 1]);
            $event = AuditLogger::record('task.reassigned', 'task_projection', $task->id, ['by' => 'manager', 'from' => $previous, 'to' => $target->id, 'toName' => $target->name, 'justification' => $justification], $task->process_instance_id);
            // política da etapa: avisar o novo responsável (idempotente por tarefa + destinatário)
            app(Notifier::class)->taskAssigned($task, 'reassigned', $event->id);

            return $task;
        });
    }

    /**
     * Reatribui a tarefa a um grupo (M12, em lote): volta para a caixa do grupo, sem responsável. Mesma exigência da
     * reatribuição a uma pessoa: permissão de administrar processos e justificativa.
     */
    public function reassignToGroup(User $user, TaskProjection $task, string $groupKey, string $justification, array $audit = []): TaskProjection
    {
        if (! Permissions::allows($user, Permissions::PROCESSES_MANAGE)) {
            throw ApiProblem::forbidden('Reatribuição exige a permissão de administrar processos.');
        }
        $justification = trim(strip_tags($justification));
        if (mb_strlen($justification) < TaskPassing::MIN_JUSTIFICATION) {
            throw ApiProblem::validation(['justification' => ['Informe uma justificativa (mínimo 10 caracteres).']]);
        }
        $group = BpmGroup::where('key', $groupKey)->first() ?? throw ApiProblem::validation(['target' => ['O grupo de destino não existe.']]);

        return DB::transaction(function () use ($task, $group, $justification, $audit) {
            $task = TaskProjection::whereKey($task->id)->lockForUpdate()->firstOrFail();
            if (! in_array($task->status, [TaskProjection::OPEN, TaskProjection::CLAIMED], true)) {
                throw ApiProblem::conflict('A tarefa não está mais aberta.', 'task_unavailable');
            }
            $previous = $task->assignee_id;
            $task->update(['status' => TaskProjection::OPEN, 'assignee_id' => null, 'claimed_at' => null, 'candidate_group' => $group->key, 'reminded_at' => null, 'row_version' => $task->row_version + 1]);
            AuditLogger::record('task.reassigned', 'task_projection', $task->id, ['by' => 'manager', 'from' => $previous, 'toGroup' => $group->key, 'toName' => $group->name, 'justification' => $justification, ...$audit], $task->process_instance_id);

            return $task;
        });
    }

    /** @param array<string,mixed> $data */
    public function saveDraft(User $user, TaskProjection $task, array $data): void
    {
        if (! Access::canWork($user, $task)) {
            throw ApiProblem::forbidden();
        }
        if (strlen((string) json_encode($data)) > 256 * 1024) {
            throw ApiProblem::validation(['data' => ['Rascunho muito grande.']]);
        }
        TaskDraft::updateOrCreate(['task_projection_id' => $task->id, 'user_id' => $user->id], ['payload' => $data]);
    }

    /** @param array<string,mixed> $data */
    public function complete(User $user, TaskProjection $task, array $data, ?int $rowVersion, bool $asTester = false, array $audit = [], bool $asService = false): TaskProjection
    {
        if (! $asTester) {
            $this->refuseRequester($user, $task, 'complete');
        }
        [$task, $command] = DB::transaction(function () use ($user, $task, $data, $rowVersion, $asTester, $audit, $asService) {
            $task = TaskProjection::whereKey($task->id)->lockForUpdate()->firstOrFail();
            if (! in_array($task->status, [TaskProjection::OPEN, TaskProjection::CLAIMED], true)) {
                throw ApiProblem::conflict('Esta tarefa já foi concluída ou está em processamento.', 'task_unavailable');
            }
            if ($rowVersion !== null && $rowVersion !== $task->row_version) {
                throw ApiProblem::conflict('A tarefa foi alterada desde que você a abriu. Recarregue a página.', 'stale_task', ['rowVersion' => $task->row_version]);
            }
            // o testador do "Testar rascunho" conclui qualquer etapa da sua solicitação de teste
            if (! $asTester && ! $asService && ! Access::canWork($user, $task)) {
                $block = Access::workBlock($user, $task);
                throw ApiProblem::forbidden($block['message'] ?? 'Você não pode concluir esta tarefa.', $block['code'] ?? 'task_work_forbidden');
            }

            $instance = ProcessInstance::whereKey($task->process_instance_id)->lockForUpdate()->firstOrFail();
            if ($instance->cancel_requested_at !== null) {
                throw ApiProblem::conflict('O cancelamento desta solicitação foi pedido; a etapa não precisa mais ser concluída.', 'instance_cancelling');
            }
            $stage = $task->stage()->with('form')->firstOrFail();
            if ($asService && ($user->auth_source !== User::SOURCE_SERVICE || $instance->is_test
                || $stage->stage_type !== ProcessStageVersion::USER_TASK
                || $stage->configValue('systemTask') !== true || $stage->configValue('visibility') !== null
                || $stage->configValue('multiApproval') !== null || $stage->configValue('simpleApproval')
                || ($task->assignee_id !== null && $task->assignee_id !== $user->id))) {
                throw ApiProblem::forbidden('Esta etapa não está disponível para conclusão pela API.', 'system_task_required');
            }
            if (! $stage->form) {
                throw ApiProblem::conflict('Etapa sem formulário associado.', 'form_missing');
            }
            if ($stage->configValue('actionPlan.mode') === 'execute') {
                $this->actions->assertAllDone($instance);
            }

            $ctx = new SubmissionContext(
                user: $user,
                instance: $instance,
                contextData: $instance->data ?? [],
                instanceInfo: ['number' => $instance->number, 'requesterName' => $instance->requester_name, 'requesterArea' => $instance->requester_area, 'startedAt' => $instance->started_at->toIso8601String()],
                resolveAttachment: $this->attachments->resolver($user, $instance),
            );
            $processed = $this->processor->process($stage->form->schema, $data, $ctx);
            $this->assignments->assertSubmission($instance->definitionVersion, $processed, $ctx);

            $revision = FormSubmission::where('process_instance_id', $instance->id)->where('stage_version_id', $stage->id)->count() + 1;
            $submission = FormSubmission::create([
                'process_instance_id' => $instance->id,
                'task_projection_id' => $task->id,
                'stage_version_id' => $stage->id,
                'form_schema_version_id' => $stage->form->id,
                'form_schema_hash' => $stage->form->hash,
                'payload' => $processed->data,
                'metadata' => $processed->metadata,
                'author_id' => $user->id,
                'author_name' => $user->name,
                'revision' => $revision,
                'created_at' => now('UTC'),
            ]);
            $instance->update(['data' => array_merge($instance->data ?? [], $processed->contextPatch())]);
            InstanceSearch::indexSubmission($instance, $stage->form->schema, $processed->data, StageVisibility::restrictedKey($instance, $stage->stage_key)); // M11 + ADR-0029
            $this->attachments->linkToInstance($instance, $processed->data);

            if ($stage->configValue('actionPlan.mode') === 'capture') {
                $field = (string) $stage->configValue('actionPlan.field', 'acoes');
                $this->actions->capture($instance, $submission, (array) ($processed->data[$field] ?? []));
            }

            $task->update([
                'status' => TaskProjection::COMPLETING,
                'assignee_id' => $task->assignee_id ?? $user->id,
                'claimed_at' => $task->claimed_at ?? now(),
                'completed_by' => $user->id,
                'completed_at' => now(),
                'row_version' => $task->row_version + 1,
            ]);
            TaskDraft::where('task_projection_id', $task->id)->delete();

            $event = AuditLogger::record('task.completed', 'task_projection', $task->id, [
                'submission' => $submission->id,
                'revision' => $revision,
                'fields' => array_keys($processed->data),
                ...($asTester || $instance->catalog?->isTourExample() ? ['actedAsTester' => true] : []),
                ...($instance->catalog?->isTourExample() ? ['tour' => true] : []), // o dono agiu no exemplo do tour (ADR-0031)
                ...$audit,
            ], $instance->id);

            // N11: o voto de uma tarefa de aprovação múltipla decide a rodada; o resultado segue ao motor como variável
            $votes = $task->approval_round_id ? app(ApprovalRounds::class)->vote($task, $processed, $user, $instance) : [];
            $variables = $votes + $processed->engineVariables() + app(DecisionRuntime::class)->gatewayVariables($instance) // N13
                + app(ApprovalRounds::class)->variablesFor($instance);

            $command = EngineCommand::create([
                'causation_id' => $event->id,
                'command' => EngineCommand::COMPLETE,
                // por submissão: após falha definitiva a tarefa reabre e uma nova conclusão gera novo comando
                'idempotency_key' => 'complete:'.$task->engine_task_id.':'.$submission->id,
                'process_instance_id' => $instance->id,
                'task_projection_id' => $task->id,
                'payload' => ['engineTaskId' => $task->engine_task_id, 'assignee' => $user->id, 'variables' => $variables],
                'state' => EngineCommand::PENDING,
                'correlation_id' => Correlation::id(),
                'available_at' => now(),
            ]);

            return [$task, $command];
        });

        $this->dispatcher->dispatch($command);

        return $task->fresh();
    }
}
