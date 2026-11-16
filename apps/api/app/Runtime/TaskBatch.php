<?php

namespace App\Runtime;

use App\Flow\SimpleApproval;
use App\Models\TaskProjection;
use App\Models\User;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Support\Str;
use Throwable;

/**
 * M12: ações em lote na caixa de tarefas (assumir, liberar, reatribuir e concluir aprovação simples). Cada tarefa
 * passa pelo mesmo serviço e pelas mesmas checagens da ação individual (Access::canWork/canClaim incluídos), em
 * transação própria e com a própria auditoria: a falha de uma não desfaz as outras. Um evento `task.batch` resume o lote.
 */
class TaskBatch
{
    public const MAX = 50;

    public const ACTIONS = ['claim', 'release', 'reassign', 'complete'];

    public function __construct(private readonly TaskService $tasks, private readonly RuntimePresenter $presenter) {}

    /**
     * @param  list<string>  $taskIds
     * @param  array<string,mixed>  $options  reassign: target{type,id}, justification; complete: decision, note
     * @return array{batchId:string, action:string, total:int, succeeded:int, failed:int, items:list<array<string,mixed>>}
     */
    public function run(User $user, string $action, array $taskIds, array $options): array
    {
        $batchId = (string) Str::uuid();
        $items = [];
        foreach ($taskIds as $id) {
            $items[] = $this->item($user, $action, (string) $id, $options, $batchId);
        }
        $succeeded = count(array_filter($items, fn ($i) => $i['ok']));

        AuditLogger::record('task.batch', 'task_batch', $batchId, [
            'action' => $action,
            'total' => count($items),
            'succeeded' => $succeeded,
            'failed' => count($items) - $succeeded,
            'items' => array_map(fn ($i) => array_filter(['taskId' => $i['taskId'], 'number' => $i['number'], 'ok' => $i['ok'], 'code' => $i['code']], fn ($v) => $v !== null), $items),
            ...($action === 'reassign' ? ['target' => $options['target'] ?? null, 'justification' => $options['justification'] ?? null] : []),
            ...($action === 'complete' ? ['decision' => $options['decision'] ?? null, 'note' => $options['note'] ?? null] : []),
        ]);

        return ['batchId' => $batchId, 'action' => $action, 'total' => count($items), 'succeeded' => $succeeded, 'failed' => count($items) - $succeeded, 'items' => $items];
    }

    /** @return array<string,mixed> */
    private function item(User $user, string $action, string $id, array $options, string $batchId): array
    {
        $task = Str::isUuid($id) ? TaskProjection::with('instance.catalog', 'stage.form')->find($id) : null;
        if (! $task || ! Access::canViewInstance($user, $task->instance) || ! StageVisibility::isVisible($user, $task->instance, $task->stage_key)) { // ADR-0029
            return $this->failure($id, null, null, ApiProblem::notFound('Tarefa não encontrada ou sem permissão de acesso.'));
        }

        try {
            $updated = match ($action) {
                'claim' => $this->tasks->claim($user, $task),
                'release' => $this->tasks->release($user, $task),
                'reassign' => $this->reassign($user, $task, $options, $batchId),
                'complete' => $this->complete($user, $task, $options, $batchId),
            };

            return [
                'taskId' => $task->id, 'number' => $task->instance->number, 'taskName' => $task->name, 'ok' => true, 'code' => null, 'message' => null,
                'task' => $this->presenter->taskSummary($updated->fresh(['instance.catalog', 'assignee', 'stage']), $user),
            ];
        } catch (ApiProblem $e) {
            return $this->failure($task->id, $task->instance->number, $task->name, $e);
        } catch (Throwable $e) {
            report($e);

            return $this->failure($task->id, $task->instance->number, $task->name, new ApiProblem(500, 'Erro', 'Não foi possível processar esta tarefa agora. Tente de novo; nada foi alterado nela.', 'task_batch_error'));
        }
    }

    /** @param array<string,mixed> $options */
    private function reassign(User $user, TaskProjection $task, array $options, string $batchId): TaskProjection
    {
        $target = (array) ($options['target'] ?? []);
        $justification = (string) ($options['justification'] ?? '');
        $audit = ['batchId' => $batchId];
        if (($target['type'] ?? '') === 'group') {
            return $this->tasks->reassignToGroup($user, $task, (string) ($target['id'] ?? ''), $justification, $audit);
        }

        return $this->tasks->reassign($user, $task, (string) ($target['id'] ?? ''), $justification);
    }

    /** @param array<string,mixed> $options */
    private function complete(User $user, TaskProjection $task, array $options, string $batchId): TaskProjection
    {
        $rule = SimpleApproval::forStage($task->stage);
        if (! $rule['ok']) {
            throw ApiProblem::conflict('Esta etapa não é uma aprovação simples; abra a tarefa para concluí-la.', 'not_simple_approval');
        }
        $value = ($options['decision'] ?? '') === 'approve' ? $rule['approve'] : $rule['reject'];
        $note = trim(strip_tags((string) ($options['note'] ?? '')));

        return $this->tasks->complete($user, $task, [(string) $rule['field'] => $value], null, false, array_filter([
            'batchId' => $batchId,
            'batchDecision' => $options['decision'] ?? null,
            'batchNote' => $note !== '' ? mb_substr($note, 0, 1000) : null,
        ], fn ($v) => $v !== null));
    }

    /** @return array<string,mixed> */
    private function failure(string $id, ?string $number, ?string $name, ApiProblem $e): array
    {
        $message = $e->errors !== [] ? (string) (array_values($e->errors)[0][0] ?? $e->getMessage()) : $e->getMessage();

        return ['taskId' => $id, 'number' => $number, 'taskName' => $name, 'ok' => false, 'code' => $e->problemCode, 'message' => $message, 'task' => null];
    }
}
