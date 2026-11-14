<?php

namespace App\Http\Controllers\Api\V1;

use App\Runtime\Idempotency;
use App\Runtime\TaskBatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** POST /tasks/batch — ação em lote na caixa de tarefas (M12). Idempotency-Key obrigatória, uma por lote. */
class TaskBatchController extends ApiController
{
    public function store(Request $request, TaskBatch $batch): JsonResponse
    {
        $action = (string) $request->input('action');
        $data = $request->validate([
            'action' => ['required', Rule::in(TaskBatch::ACTIONS)],
            'taskIds' => ['required', 'array', 'min:1', 'max:'.TaskBatch::MAX],
            'taskIds.*' => ['required', 'uuid', 'distinct'],
            'target' => [Rule::requiredIf($action === 'reassign'), 'array'],
            'target.type' => ['required_with:target', Rule::in(['user', 'group'])],
            'target.id' => ['required_with:target', 'string', 'max:64'],
            'justification' => [Rule::requiredIf($action === 'reassign'), 'string', 'min:10', 'max:1000'],
            'decision' => [Rule::requiredIf($action === 'complete'), Rule::in(['approve', 'reject'])],
            'note' => ['nullable', 'string', 'max:1000'],
        ], [
            'taskIds.min' => 'Selecione pelo menos uma tarefa.',
            'taskIds.max' => 'Selecione até '.TaskBatch::MAX.' tarefas por vez.',
            'justification.required' => 'Informe o motivo da reatribuição.',
            'justification.min' => 'Informe o motivo da reatribuição (mínimo 10 caracteres).',
            'decision.required' => 'Escolha a decisão: aprovar ou reprovar.',
        ]);
        $user = $this->user();

        return Idempotency::run($request, $user, 'task.batch', fn () => [200, $batch->run($user, $data['action'], array_values($data['taskIds']), $data)], required: true);
    }
}
