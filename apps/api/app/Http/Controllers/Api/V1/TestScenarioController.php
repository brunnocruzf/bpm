<?php

namespace App\Http\Controllers\Api\V1;

use App\Flow\Scenarios\ScenarioPresenter;
use App\Flow\Scenarios\TestScenarios;
use App\Models\DraftTest;
use App\Models\DraftTestScenario;
use App\Models\DraftTestScenarioRun as Run;
use App\Models\ProcessCatalog;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** M04: cenários de teste do fluxo (guardar um teste, reexecutar sem interação, ver a diferença de caminho). */
class TestScenarioController extends ApiController
{
    public function __construct(private readonly TestScenarios $scenarios) {}

    private function readable(string $key): ProcessCatalog
    {
        if (! $this->canReadDefinitions()) {
            throw ApiProblem::forbidden();
        }

        return $this->findCatalog($key);
    }

    private function manageable(string $key): ProcessCatalog
    {
        if (! TestScenarios::canManage($this->user())) {
            throw new ApiProblem(403, 'Acesso negado', 'Só quem pode editar este fluxo pode guardar e reexecutar cenários.', 'scenario_forbidden');
        }

        return $this->findCatalog($key);
    }

    private function scenario(ProcessCatalog $catalog, string $id): DraftTestScenario
    {
        return DraftTestScenario::where('catalog_id', $catalog->id)->whereKey($id)->first() ?? throw ApiProblem::notFound('Cenário não encontrado.');
    }

    /** Lista, com a situação de cada cenário contra o rascunho aberto. Cada consulta avança uma reexecução em andamento. */
    public function index(string $key): JsonResponse
    {
        $catalog = $this->readable($key);
        if (TestScenarios::canManage($this->user())) {
            $this->scenarios->advanceFor($catalog, $this->user());
        }

        return response()->json($this->listing($catalog));
    }

    public function store(Request $request, string $key): JsonResponse
    {
        $catalog = $this->manageable($key);
        $data = $request->validate(['testId' => ['required', 'uuid'], 'name' => ['required', 'string', 'max:200'], 'replaceId' => ['nullable', 'uuid']]);
        $test = DraftTest::where('catalog_id', $catalog->id)->whereKey($data['testId'])->first();
        if (! $test || ($test->user_id !== $this->user()->id && ! $this->user()->hasRole('admin'))) {
            throw new ApiProblem(404, 'Não encontrado', 'Este teste não existe mais: o rascunho foi descartado ou removido.', 'test_gone');
        }
        $scenario = $this->scenarios->record($catalog, $test, $data['name'], $data['replaceId'] ?? null, $this->user());

        return response()->json(ScenarioPresenter::scenario($scenario, null, null), 201);
    }

    /** Reexecuta todos (ou os indicados) contra o rascunho aberto. A resposta traz o estado de cada um; a tela consulta a lista até terminar. */
    public function run(Request $request, string $key): JsonResponse
    {
        $catalog = $this->manageable($key);
        $data = $request->validate(['ids' => ['nullable', 'array', 'max:100'], 'ids.*' => ['uuid']]);
        $draft = $catalog->draftVersion() ?? throw ApiProblem::conflict('Este fluxo não tem rascunho aberto. Para testar, crie uma nova versão.', 'version_not_draft');
        $this->scenarios->start($catalog, $draft, $this->user(), $data['ids'] ?? null);

        return response()->json($this->listing($catalog), 202);
    }

    /** Adota o caminho obtido na última reexecução que falhou ("Atualizar cenário com este caminho"). */
    public function accept(string $key, string $id): JsonResponse
    {
        $catalog = $this->manageable($key);
        $scenario = $this->scenarios->accept($this->scenario($catalog, $id), $this->user());

        return response()->json($this->presentOne($catalog, $scenario));
    }

    public function destroy(string $key, string $id): Response
    {
        $catalog = $this->manageable($key);
        $this->scenarios->delete($this->scenario($catalog, $id), $this->user());

        return response()->noContent();
    }

    /** @return array<string,mixed> */
    private function listing(ProcessCatalog $catalog): array
    {
        $draft = $catalog->draftVersion();
        $runs = $this->scenarios->lastRuns($catalog->id, $draft);
        $graph = ScenarioPresenter::graphOf($draft);
        $items = DraftTestScenario::where('catalog_id', $catalog->id)->orderBy('name')->get()
            ->map(fn (DraftTestScenario $s) => ScenarioPresenter::scenario($s, $runs[$s->id] ?? null, $graph))->values()->all();
        $last = collect($runs)->max(fn (Run $r) => $r->ended_at->timestamp ?? $r->created_at?->timestamp);

        return [
            'data' => $items,
            'summary' => ScenarioPresenter::summary($items),
            'limit' => TestScenarios::max(),
            'draftVersion' => $draft?->version,
            'running' => $this->scenarios->hasActive($catalog, $this->user()),
            'lastRunAt' => $last ? date('c', (int) $last) : null,
            'blockPublishOnFailingScenarios' => ScenarioPresenter::flag($catalog),
        ];
    }

    /** @return array<string,mixed> */
    private function presentOne(ProcessCatalog $catalog, DraftTestScenario $scenario): array
    {
        $draft = $catalog->draftVersion();

        return ScenarioPresenter::scenario($scenario, $this->scenarios->lastRuns($catalog->id, $draft)[$scenario->id] ?? null, ScenarioPresenter::graphOf($draft));
    }
}
