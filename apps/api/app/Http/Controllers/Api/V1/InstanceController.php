<?php

namespace App\Http\Controllers\Api\V1;

use App\Approval\ApprovalPresenter;
use App\Flow\FlowGraph;
use App\Forms\SubmissionContext;
use App\Forms\SubmissionProcessor;
use App\Models\ProcessInstance;
use App\Models\TaskProjection;
use App\Runtime\Access;
use App\Runtime\GridFilters;
use App\Runtime\Idempotency;
use App\Runtime\InstanceCancellation;
use App\Runtime\InstanceService;
use App\Runtime\PerformanceMetrics;
use App\Runtime\RuntimePresenter;
use App\Runtime\StageVisibility;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InstanceController extends ApiController
{
    public function __construct(private readonly RuntimePresenter $presenter) {}

    /** Formulário de abertura ("Iniciar") da versão publicada. */
    public function startForm(string $key, SubmissionProcessor $processor): JsonResponse
    {
        $catalog = $this->findCatalog($key);
        $catalog->assertAcceptsRequests();
        $version = $catalog->publishedVersion ?? throw ApiProblem::conflict('Este fluxo ainda não possui versão publicada.', 'not_published');
        $user = $this->user();
        $opening = FlowGraph::load($version)->openingStage();
        $ctx = new SubmissionContext(user: $user, instance: null, instanceInfo: ['requesterName' => $user->name, 'requesterArea' => $user->area], preview: true);

        return response()->json([
            'flow' => ['key' => $catalog->key, 'name' => $catalog->name, 'description' => $catalog->description, 'category' => $catalog->category],
            'version' => $version->version,
            'deployed' => $version->isDeployed(),
            'canStart' => Access::canStart($user, $catalog),
            'stage' => $opening ? ['key' => $opening->stage_key, 'name' => $opening->name, 'description' => $opening->description] : null,
            'form' => $opening?->form ? ['id' => $opening->form->id, 'title' => $opening->form->title, 'schema' => $opening->form->schema] : null,
            'data' => $opening?->form ? $processor->prefill($opening->form->schema, $ctx) : (object) [],
        ]);
    }

    /** POST /process-instances — exige Idempotency-Key. */
    public function store(Request $request, InstanceService $service): JsonResponse
    {
        $data = $request->validate(['flowKey' => ['required', 'string', 'max:64'], 'data' => ['present', 'array']]);
        $user = $this->user();

        return Idempotency::run($request, $user, 'instance.start', function () use ($service, $user, $data) {
            $instance = $service->start($user, $data['flowKey'], $data['data']);

            return [202, ['instance' => $this->presenter->instanceSummary($instance->load('catalog', 'definitionVersion'), $user), 'message' => 'Solicitação recebida. Processando no engine.']];
        }, required: true);
    }

    /** GET /process-instances — grid filtrado pela autorização do usuário. */
    public function index(Request $request): JsonResponse
    {
        $user = $this->user();
        $query = Access::visibleInstances($user, withOwnTour: true)->with(['catalog', 'definitionVersion', 'tasks' => fn ($q) => $q->whereIn('status', TaskProjection::ACTIVE)->with('assignee')]);

        if ($flow = $request->query('flow')) {
            $query->whereHas('catalog', fn ($q) => $q->where('key', $flow));
        }
        if ($status = $request->query('status')) {
            $query->whereIn('status', explode(',', (string) $status));
        }
        if ($request->query('scope') === 'mine') {
            $query->where('requester_id', $user->id);
        }
        GridFilters::instances($query, $request);
        $perPage = min(100, max(5, (int) $request->query('perPage', 20)));
        GridFilters::sortInstances($query, $request);
        $page = $query->paginate($perPage);
        $hidden = StageVisibility::hiddenKeysFor($user, $page->items()); // ADR-0029: uma consulta para a página inteira

        return response()->json([
            'data' => collect($page->items())->map(fn ($i) => $this->presenter->instanceSummary($i, $user, $hidden[$i->id] ?? []))->all(),
            'meta' => ['page' => $page->currentPage(), 'perPage' => $page->perPage(), 'total' => $page->total(), 'lastPage' => $page->lastPage()],
        ]);
    }

    public function metrics(Request $request): JsonResponse
    {
        $user = $this->user();
        $base = Access::visibleInstances($user);
        if ($flow = $request->query('flow')) {
            $base->whereHas('catalog', fn ($q) => $q->where('key', $flow));
        }
        $ids = (clone $base)->pluck('id');
        $hiddenTasks = StageVisibility::hiddenTaskIdsFor($user, $ids); // ADR-0029: etapa restrita não entra nas contagens de quem não a vê
        $completedTasks = TaskProjection::whereIn('process_instance_id', $ids)->whereNotIn('id', $hiddenTasks)->where('status', TaskProjection::COMPLETED)->whereNotNull('due_at')->where('completed_at', '>=', now()->subDays(30))->get(['due_at', 'completed_at']);
        $onTime = $completedTasks->count() ? round(100 * $completedTasks->filter(fn ($t) => $t->completed_at <= $t->due_at)->count() / $completedTasks->count()) : null;

        return response()->json([
            'running' => (clone $base)->whereIn('status', [ProcessInstance::STARTING, ProcessInstance::RUNNING])->count(),
            'awaitingMe' => TaskProjection::whereIn('process_instance_id', $ids)->whereIn('status', [TaskProjection::OPEN, TaskProjection::CLAIMED])
                ->where(fn ($q) => $q->where('assignee_id', $user->id)->orWhere(fn ($q2) => $q2->whereNull('assignee_id')->whereIn('candidate_group', $user->groups ?: ['__none__'])))->count(),
            'completedThisMonth' => (clone $base)->where('status', ProcessInstance::COMPLETED)->where('ended_at', '>=', now()->startOfMonth())->count(),
            'onTimePercent' => $onTime,
            'overdueTasks' => TaskProjection::whereIn('process_instance_id', $ids)->whereNotIn('id', $hiddenTasks)->whereIn('status', [TaskProjection::OPEN, TaskProjection::CLAIMED])->where('due_at', '<', now())->count(),
        ]);
    }

    /** GET /process-instances/performance — aba Desempenho do /monitor, sempre de um fluxo. */
    public function performance(Request $request, PerformanceMetrics $metrics): JsonResponse
    {
        $v = $request->validate([
            'flow' => ['required', 'string', 'max:120'],
            'version' => ['nullable', 'integer', 'min:1'],
            'period' => ['nullable', 'integer', 'in:30,90,180,365'],
            'area' => ['nullable', 'string', 'max:120'],
        ]);

        return response()->json($metrics->for($this->user(), [
            'flow' => $v['flow'], 'version' => $v['version'] ?? null, 'period' => (int) ($v['period'] ?? 30), 'area' => $v['area'] ?? null,
        ]));
    }

    public function show(string $id): JsonResponse
    {
        $instance = $this->visible($id);

        return response()->json($this->presenter->instanceDetail($instance, $this->user()));
    }

    /** POST /process-instances/{id}/cancel — exige Idempotency-Key (N01). */
    public function cancel(Request $request, string $id, InstanceCancellation $cancellation): JsonResponse
    {
        $instance = $this->visible($id);
        $user = $this->user();

        return Idempotency::run($request, $user, 'instance.cancel:'.$instance->id, function () use ($request, $instance, $user, $cancellation) {
            $data = $request->validate([
                'reason' => ['required', 'string', 'min:10', 'max:500'],
                'confirmIntegrations' => ['sometimes', 'boolean'],
            ], ['reason.required' => 'Informe o motivo do cancelamento.', 'reason.min' => 'Descreva o motivo com pelo menos 10 caracteres.', 'reason.max' => 'O motivo pode ter até 500 caracteres.']);
            $instance = $cancellation->request($instance, $user, trim($data['reason']), (bool) ($data['confirmIntegrations'] ?? false));

            return [202, [
                'instance' => $this->presenter->instanceSummary($instance, $user),
                'cancellation' => $cancellation->present($instance),
                'message' => 'Cancelamento pedido. A solicitação será encerrada em instantes.',
            ]];
        }, required: true);
    }

    public function timeline(string $id): JsonResponse
    {
        return response()->json(['data' => $this->presenter->timeline($this->visible($id), $this->user())]);
    }

    /** Votos da aprovação múltipla (N11): quem respondeu e, depois da decisão, o voto de cada um. */
    public function approvals(string $id): JsonResponse
    {
        return response()->json(['data' => ApprovalPresenter::panel($this->visible($id), $this->user())]);
    }

    private function visible(string $id): ProcessInstance
    {
        $instance = ProcessInstance::with('catalog', 'definitionVersion')->find($id);
        if (! $instance || ! Access::canViewInstance($this->user(), $instance)) {
            throw ApiProblem::notFound('Solicitação não encontrada ou sem permissão de acesso.');
        }

        return $instance;
    }
}
