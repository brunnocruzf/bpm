<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\TaskProjection;
use App\Runtime\Access;
use App\Runtime\RuntimePresenter;
use App\Runtime\StageVisibility;
use App\Runtime\TaskPassing;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** M13: passar a tarefa a um colega do mesmo grupo. */
class TaskPassController extends ApiController
{
    public function __construct(
        private readonly TaskPassing $passing,
        private readonly RuntimePresenter $presenter,
    ) {}

    /** GET /tasks/{id}/colleagues */
    public function colleagues(string $id): JsonResponse
    {
        return response()->json(['data' => $this->passing->colleagues($this->user(), $this->visible($id))]);
    }

    /** POST /tasks/{id}/pass */
    public function pass(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['userId' => ['required', 'uuid'], 'justification' => ['required', 'string', 'max:2000']]);
        $task = $this->passing->pass($this->user(), $this->visible($id), $data['userId'], $data['justification']);

        return response()->json($this->presenter->taskSummary($task->fresh(['instance.catalog', 'assignee']), $this->user()));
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
