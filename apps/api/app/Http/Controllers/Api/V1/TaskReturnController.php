<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\TaskProjection;
use App\Runtime\Access;
use App\Runtime\RuntimePresenter;
use App\Runtime\StageVisibility;
use App\Runtime\TaskReturn;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** M09: devolver a solicitação a uma etapa já concluída. */
class TaskReturnController extends ApiController
{
    public function __construct(
        private readonly TaskReturn $returns,
        private readonly RuntimePresenter $presenter,
    ) {}

    /** GET /tasks/{id}/return-targets */
    public function targets(string $id): JsonResponse
    {
        $task = $this->visible($id);
        if (! TaskReturn::canReturn($this->user(), $task)) {
            throw TaskReturn::enabled($task)
                ? ApiProblem::forbidden('Só quem pode executar esta etapa pode devolver a solicitação.')
                : ApiProblem::conflict('Esta etapa não permite devolver a solicitação.', 'task_return_disabled');
        }

        // isOpening é só interno (dispensa o grupo do solicitante na abertura)
        return response()->json(['data' => array_map(fn ($t) => array_diff_key($t, ['isOpening' => true]), $this->returns->targets($task, $this->user()))]);
    }

    /** POST /tasks/{id}/return */
    public function store(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['targetStageKey' => ['required', 'string', 'max:80'], 'reason' => ['required', 'string', 'max:2000']]);
        $task = $this->returns->request($this->user(), $this->visible($id), $data['targetStageKey'], $data['reason']);

        return response()->json([
            'task' => $this->presenter->taskSummary($task->fresh(['instance.catalog', 'assignee']), $this->user()),
            'message' => 'Devolução enviada. Processando no engine.',
        ], 202);
    }

    private function visible(string $id): TaskProjection
    {
        $task = TaskProjection::with('instance.catalog', 'stage')->find($id);
        if (! $task || ! Access::canViewInstance($this->user(), $task->instance)) {
            throw ApiProblem::notFound('Tarefa não encontrada ou sem permissão de acesso.');
        }
        StageVisibility::assertTaskVisible($this->user(), $task); // ADR-0029

        return $task;
    }
}
