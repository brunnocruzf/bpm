<?php

namespace App\Runtime;

use App\Flow\AssignmentRule;
use App\Models\AuditEvent;
use App\Models\ProcessInstance;
use App\Models\TaskProjection;
use App\Models\User;
use App\Notifications\Notifier;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * M13: quem assumiu a tarefa a passa a um colega ativo do mesmo grupo candidato, com justificativa.
 * Só nas etapas com "O responsável pode passar a tarefa" (config.allowPass) e nunca na atribuição
 * dinâmica (ADR-0020), em que não há grupo de onde escolher. A reatribuição por quem administra
 * processos continua em TaskService::reassign; as duas gravam task.reassigned, com by = self ou manager.
 */
class TaskPassing
{
    public const MIN_JUSTIFICATION = 10;

    public const MAX_JUSTIFICATION = 500;

    /** Por que o usuário não passa a tarefa, ou null se pode. */
    public static function block(User $user, TaskProjection $task): ?string
    {
        if ($task->status !== TaskProjection::CLAIMED || $task->assignee_id !== $user->id || $task->instance?->is_test) {
            return 'not_claimed';
        }
        $stage = $task->stage;
        if (! $stage || $stage->configValue('allowPass') !== true) {
            return 'disabled';
        }
        if (AssignmentRule::isDirect(AssignmentRule::of($stage))) {
            return 'dynamic';
        }
        if ($task->candidate_group === null) {
            return 'no_group';
        }

        return null;
    }

    public static function assertAllowed(User $user, TaskProjection $task): void
    {
        match (self::block($user, $task)) {
            null => null,
            'not_claimed' => throw ApiProblem::conflict('Só quem assumiu a tarefa pode passá-la a um colega.', 'task_pass_not_claimed'),
            'disabled' => throw ApiProblem::conflict('Esta etapa não permite passar a tarefa a um colega.', 'task_pass_disabled'),
            'no_group' => throw ApiProblem::conflict('Esta etapa não tem um grupo responsável, então não pode ser passada a um colega.', 'task_pass_no_group'),
            default => throw ApiProblem::conflict('Esta etapa tem o responsável definido por regra e não pode ser passada a um colega.', 'task_pass_dynamic'),
        };
    }

    /**
     * Colegas ativos do grupo candidato que executam tarefas, sem quem pergunta, com quantas tarefas abertas cada um tem.
     *
     * @return list<array{id:string,name:string,area:?string,openTasks:int}>
     */
    public function colleagues(User $user, TaskProjection $task): array
    {
        self::assertAllowed($user, $task);
        $people = User::where('is_active', true)->where('id', '!=', $user->id)->orderBy('name')->get()
            ->filter(fn (User $u) => $u->inGroup($task->candidate_group) && $u->hasRole('task_worker'))->values();
        $open = TaskProjection::whereIn('assignee_id', $people->pluck('id'))
            ->whereIn('status', [TaskProjection::OPEN, TaskProjection::CLAIMED])
            ->whereIn('process_instance_id', ProcessInstance::real()->select('id'))
            ->selectRaw('assignee_id, count(*) as total')->groupBy('assignee_id')->pluck('total', 'assignee_id');

        return $people->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'area' => $u->area, 'openTasks' => (int) ($open[$u->id] ?? 0)])->all();
    }

    public function pass(User $user, TaskProjection $task, string $targetUserId, string $justification): TaskProjection
    {
        self::assertAllowed($user, $task);
        $justification = trim(strip_tags($justification));
        $length = mb_strlen($justification);
        if ($length < self::MIN_JUSTIFICATION || $length > self::MAX_JUSTIFICATION) {
            throw ApiProblem::validation(['justification' => ['Escreva a justificativa com 10 a 500 caracteres.']]);
        }
        $target = User::where('id', $targetUserId)->where('is_active', true)->first();
        if ($target && $target->id === $user->id) {
            throw ApiProblem::validation(['userId' => ['Escolha um colega: não dá para passar a tarefa a você mesmo.']]);
        }
        if ($block = Access::targetBlock($target ?? User::find($targetUserId), $task)) {
            throw ApiProblem::validation(['userId' => [$block['message']]]);
        }

        return DB::transaction(function () use ($user, $task, $target, $justification) {
            $task = TaskProjection::with('instance', 'stage')->whereKey($task->id)->lockForUpdate()->firstOrFail();
            self::assertAllowed($user, $task); // outra aba pode ter concluído ou passado a tarefa nesse meio-tempo
            $task->update(['assignee_id' => $target->id, 'claimed_at' => now(), 'reminded_at' => null, 'row_version' => $task->row_version + 1]);
            $event = AuditLogger::record('task.reassigned', 'task_projection', $task->id, [
                'by' => 'self', 'from' => $user->id, 'fromName' => $user->name, 'to' => $target->id, 'toName' => $target->name, 'justification' => $justification,
            ], $task->process_instance_id);
            app(Notifier::class)->taskPassed($task, $user, $event->id);

            return $task;
        });
    }

    /**
     * A última passagem feita por este usuário nesta tarefa, enquanto ela estiver com outra pessoa
     * ("Você passou esta tarefa para Helena em …").
     *
     * @return array{toName:string,at:string}|null
     */
    public static function passedBy(User $user, TaskProjection $task): ?array
    {
        if ($task->assignee_id === $user->id || ! in_array($task->status, [TaskProjection::OPEN, TaskProjection::CLAIMED], true)) {
            return null;
        }
        $last = AuditEvent::where('action', 'task.reassigned')->where('entity_type', 'task_projection')->where('entity_id', $task->id)->orderByDesc('occurred_at')->first();
        if (! $last || ($last->data['by'] ?? null) !== 'self' || ($last->data['from'] ?? null) !== $user->id) {
            return null;
        }

        return ['toName' => (string) ($last->data['toName'] ?? ''), 'at' => $last->occurred_at->toIso8601String()];
    }
}
