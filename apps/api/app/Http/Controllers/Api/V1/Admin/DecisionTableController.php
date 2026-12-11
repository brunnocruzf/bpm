<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Authorization\Permissions;
use App\Decision\DecisionDefinition;
use App\Decision\DecisionTableService;
use App\Http\Controllers\Api\V1\ApiController;
use App\Models\DecisionTable;
use App\Models\DecisionTableVersion;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Regras de decisão editáveis (N13). Tudo exige processes.manage. */
class DecisionTableController extends ApiController
{
    public function __construct(private readonly DecisionTableService $tables) {}

    public function index(): JsonResponse
    {
        Gate::authorize(Permissions::PROCESSES_MANAGE);

        return response()->json(['data' => $this->tables->list()]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize(Permissions::PROCESSES_MANAGE);
        $table = $this->tables->create($request->validate($this->rules(true)), $this->user());

        return response()->json($this->tables->present($table), 201);
    }

    public function show(string $id): JsonResponse
    {
        Gate::authorize(Permissions::PROCESSES_MANAGE);

        return response()->json($this->tables->present($this->find($id)));
    }

    public function saveDraft(Request $request, string $id): JsonResponse
    {
        Gate::authorize(Permissions::PROCESSES_MANAGE);
        $table = $this->tables->saveDraft($this->find($id), $request->validate($this->rules(false)), $this->user());

        return response()->json($this->tables->present($table));
    }

    public function discardDraft(string $id): JsonResponse
    {
        Gate::authorize(Permissions::PROCESSES_MANAGE);

        return response()->json($this->tables->present($this->tables->discardDraft($this->find($id), $this->user())));
    }

    public function destroy(string $id): JsonResponse
    {
        Gate::authorize(Permissions::PROCESSES_MANAGE);
        $this->tables->deleteUnused($this->find($id));

        return response()->json(null, 204);
    }

    public function test(Request $request, string $id): JsonResponse
    {
        Gate::authorize(Permissions::PROCESSES_MANAGE);
        $data = $request->validate(['inputs' => ['present', 'array'], 'useDraft' => ['sometimes', 'boolean']]);

        return response()->json($this->tables->test($this->find($id), (array) $data['inputs'], (bool) ($data['useDraft'] ?? false)));
    }

    public function publishDiff(string $id): JsonResponse
    {
        Gate::authorize(Permissions::PROCESSES_MANAGE);

        return response()->json($this->tables->publishDiff($this->find($id)));
    }

    public function publish(string $id): JsonResponse
    {
        Gate::authorize(Permissions::PROCESSES_MANAGE);

        return response()->json($this->tables->present($this->tables->publish($this->find($id), $this->user())));
    }

    public function versions(string $id): JsonResponse
    {
        Gate::authorize(Permissions::PROCESSES_MANAGE);
        $table = $this->find($id);

        return response()->json(['data' => $table->versions()->get()->map(fn (DecisionTableVersion $v) => [
            'version' => $v->version, 'publishedAt' => $v->published_at->toIso8601String(), 'publishedBy' => ['name' => $v->published_by_name ?? 'Sistema'],
        ])->reverse()->values()]);
    }

    public function version(string $id, int $version): JsonResponse
    {
        Gate::authorize(Permissions::PROCESSES_MANAGE);
        $v = DecisionTableVersion::where('decision_table_id', $this->find($id)->id)->where('version', $version)->first() ?? throw ApiProblem::notFound();

        return response()->json($this->tables->presentVersion($v));
    }

    public function usages(string $id): JsonResponse
    {
        Gate::authorize(Permissions::PROCESSES_MANAGE);

        return response()->json(['data' => $this->tables->usedIn($this->find($id)->id)]);
    }

    private function find(string $id): DecisionTable
    {
        return DecisionTable::find($id) ?? throw ApiProblem::notFound('Regra de decisão não encontrada.');
    }

    /** @return array<string,mixed> */
    private function rules(bool $creating): array
    {
        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'inputs' => ['sometimes', 'array', 'max:'.DecisionDefinition::MAX_INPUTS],
            'output' => ['sometimes', 'array'],
            'rows' => ['sometimes', 'array', 'max:'.DecisionDefinition::MAX_ROWS],
            'defaultRow' => ['sometimes', 'array'],
        ];
    }
}
