<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditDiff;
use App\Flow\CatalogAreas;
use App\Flow\DraftEditLocks;
use App\Flow\FlowDeletionService;
use App\Flow\FlowFactory;
use App\Flow\FlowIcons;
use App\Flow\FlowPresenter;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessInstance;
use App\Models\StartDraft;
use App\Runtime\Access;
use App\Settings\Types\CategoriesSettings;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FlowController extends ApiController
{
    /** GET /catalog/processes — catálogo permitido ao usuário. */
    public function catalog(Request $request, DraftEditLocks $locks): JsonResponse
    {
        $user = $this->user();
        $designer = $this->canReadDefinitions();

        $query = ProcessCatalog::query()->regular()->with('publishedVersion')->orderBy('category')->orderBy('name'); // o exemplo do tour não é listado (ADR-0031)
        if (! ($user->hasRole('admin') && $request->boolean('includeArchived'))) {
            $query->where('status', '!=', 'archived');
        }
        if (! $designer) {
            $query->whereNotNull('current_published_version_id')->where('status', 'active');
        }
        if ($category = $request->query('category')) {
            if ($category === CategoriesSettings::FALLBACK) {
                $query->whereNotIn('category', array_diff(app(CatalogAreas::class)->names(), [$category]));
            } else {
                $query->where('category', $category);
            }
        }
        if ($q = trim((string) $request->query('q', ''))) {
            $query->where(fn ($w) => $w->where('name', 'like', "%$q%")->orWhere('description', 'like', "%$q%"));
        }

        $totals = ProcessInstance::real()->selectRaw('catalog_id, count(*) as total')->groupBy('catalog_id')->pluck('total', 'catalog_id');
        $open = ProcessInstance::real()->whereIn('status', [ProcessInstance::STARTING, ProcessInstance::RUNNING])->selectRaw('catalog_id, count(*) as total')->groupBy('catalog_id')->pluck('total', 'catalog_id');
        $catalogs = $query->get();
        $editors = $designer ? $locks->draftEditors($catalogs->pluck('id')->all(), $user) : [];
        $startDrafts = StartDraft::where('user_id', $user->id)->whereIn('catalog_id', $catalogs->pluck('id'))->where('expires_at', '>', now())->get()->keyBy('catalog_id');
        $pins = DB::table('user_pinned_flows')->where('user_id', $user->id)->pluck('catalog_id')->flip();
        $items = $catalogs->map(fn (ProcessCatalog $c) => [
            ...FlowPresenter::catalog($c, (int) ($totals[$c->id] ?? 0), (int) ($open[$c->id] ?? 0)),
            'pinned' => isset($pins[$c->id]),
            'canStart' => $c->publishedVersion?->isDeployed() && Access::canStart($user, $c),
            'draftEditor' => $editors[$c->id] ?? null,
            'startDraft' => Access::canStart($user, $c) && isset($startDrafts[$c->id]) ? ['savedAt' => $startDrafts[$c->id]->saved_at->toIso8601String()] : null,
        ]);

        return response()->json(['data' => $items]);
    }

    public function instanceFlows(): JsonResponse
    {
        $ids = Access::visibleInstances($this->user())->select('catalog_id');
        $items = ProcessCatalog::regular()->whereIn('id', $ids)->orderBy('category')->orderBy('name')->get()
            ->map(fn (ProcessCatalog $catalog) => FlowPresenter::catalog($catalog));

        return response()->json(['data' => $items]);
    }

    /** POST /flows — fluxo + versão draft + Etapa 1 + formulário vazio + Start→Etapa 1→Fim. */
    public function store(Request $request, FlowFactory $factory): JsonResponse
    {
        $this->requireRole('designer', 'admin');
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:90'],
            'key' => ['nullable', 'string', 'max:64'],
            'category' => ['required', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:240'],
            'icon' => ['nullable', 'string', Rule::in(FlowIcons::ALL)],
            'instancePrefix' => ['nullable', 'string', 'regex:/^[A-Za-z]{2,6}$/'],
        ], $this->iconMessages());
        $catalog = $factory->create($data, $this->user());
        $version = $catalog->latestVersion();

        return response()->json([
            'flow' => FlowPresenter::catalog($catalog),
            'version' => FlowPresenter::version($version),
        ], 201);
    }

    public function show(string $key, DraftEditLocks $locks): JsonResponse
    {
        $catalog = $this->findCatalog($key);
        if (! $this->canReadDefinitions() && ! $catalog->current_published_version_id) {
            throw ApiProblem::notFound('Fluxo não encontrado.');
        }

        return response()->json([
            'flow' => [
                ...FlowPresenter::catalog($catalog, ProcessInstance::real()->where('catalog_id', $catalog->id)->count(), ProcessInstance::real()->where('catalog_id', $catalog->id)->whereIn('status', [ProcessInstance::STARTING, ProcessInstance::RUNNING])->count()),
                'draftEditor' => $this->canReadDefinitions() ? ($locks->draftEditors([$catalog->id], $this->user())[$catalog->id] ?? null) : null,
            ],
            'versions' => $catalog->versions()->with('latestDeploy')->get()->map(fn (ProcessDefinitionVersion $v) => [
                'version' => $v->version,
                'status' => $v->status,
                'hash' => $v->hash,
                'publishedAt' => $v->published_at?->toIso8601String(),
                'engineDeployed' => $v->engine_definition_id !== null,
                'createdAt' => $v->created_at?->toIso8601String(),
                ...FlowPresenter::deployment($v),
                'updatedAt' => $v->updated_at?->toIso8601String(),
            ]),
        ]);
    }

    /** Exclui um fluxo que nunca foi publicado (somente rascunho, sem solicitações). Confirmação: ?confirm=<identificador>. */
    public function destroy(Request $request, string $key, FlowDeletionService $service): Response
    {
        $this->requireRole('designer', 'admin');
        $service->deleteFlow($this->findCatalog($key), (string) $request->query('confirm', ''), $this->user());

        return response()->noContent();
    }

    public function archive(string $key): JsonResponse
    {
        return $this->setArchived($key, true);
    }

    public function unarchive(string $key): JsonResponse
    {
        return $this->setArchived($key, false);
    }

    private function setArchived(string $key, bool $archived): JsonResponse
    {
        $this->requireRole('admin');
        $catalog = DB::transaction(function () use ($key, $archived) {
            $catalog = ProcessCatalog::where('key', $key)->lockForUpdate()->first() ?? throw ApiProblem::notFound('Fluxo não encontrado.');
            if (($catalog->status === 'archived') !== $archived) {
                $before = $catalog->only(['status', 'archived_at', 'archived_by', 'archived_by_name']);
                $catalog->status = $archived ? 'archived' : 'active';
                $catalog->archived_at = $archived ? now('UTC') : null;
                $catalog->archived_by = $archived ? $this->user()->id : null;
                $catalog->archived_by_name = $archived ? $this->user()->name : null;
                $catalog->save();
                AuditLogger::record($archived ? 'flow.archived' : 'flow.unarchived', 'process_catalog', $catalog->id, [], diff: AuditDiff::between($before, $catalog->only(array_keys($before))), context: ['object_name' => $catalog->name, 'flow_key' => $catalog->key]);
            }

            return $catalog;
        });

        return response()->json(['flow' => FlowPresenter::catalog($catalog)]);
    }

    public function pin(string $key): Response
    {
        $catalog = $this->pinnable($key);
        DB::table('user_pinned_flows')->insertOrIgnore(['user_id' => $this->user()->id, 'catalog_id' => $catalog->id, 'pinned_at' => now('UTC')]);

        return response()->noContent();
    }

    public function unpin(string $key): Response
    {
        $catalog = $this->pinnable($key);
        DB::table('user_pinned_flows')->where('user_id', $this->user()->id)->where('catalog_id', $catalog->id)->delete();

        return response()->noContent();
    }

    private function pinnable(string $key): ProcessCatalog
    {
        $catalog = $this->findCatalog($key);
        if ($catalog->status === 'archived' || (! $this->canReadDefinitions() && (! $catalog->current_published_version_id || $catalog->status !== 'active'))) {
            throw ApiProblem::notFound('Fluxo não encontrado.');
        }

        return $catalog;
    }

    /** @return array<string,string> */
    private function iconMessages(): array
    {
        return ['icon.in' => FlowIcons::MESSAGE, 'icon.string' => FlowIcons::MESSAGE];
    }

    public function update(Request $request, string $key): JsonResponse
    {
        $this->requireRole('designer', 'admin');
        $catalog = $this->findCatalog($key);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:3', 'max:90'],
            'category' => ['sometimes', 'string', 'max:60'],
            'description' => ['sometimes', 'nullable', 'string', 'max:240'],
            'instancePrefix' => ['sometimes', 'string', 'regex:/^[A-Za-z]{2,6}$/'],
            'initiatorGroups' => ['sometimes', 'nullable', 'array'],
            'initiatorGroups.*' => ['string', 'exists:bpm_groups,key'],
            'requesterCanCancel' => ['sometimes', 'boolean'],
            'blockPublishOnFailingScenarios' => ['sometimes', 'boolean'],
            'calendarId' => ['sometimes', 'nullable', 'uuid', 'exists:business_calendar,id'],
            'icon' => ['sometimes', 'nullable', 'string', Rule::in(FlowIcons::ALL)],
        ], $this->iconMessages());

        return DB::transaction(function () use ($catalog, $data) {
            $areas = app(CatalogAreas::class);
            $areas->lock();
            $catalog = ProcessCatalog::whereKey($catalog->id)->lockForUpdate()->firstOrFail();
            if (array_key_exists('category', $data)) {
                $areas->validate($data['category'], $areas->effective($catalog->category));
            }
            $before = $catalog->only(['name', 'category', 'description', 'icon', 'instance_prefix', 'initiator_groups', 'requester_can_cancel', 'calendar_id', 'block_publish_on_failing_scenarios']);
            $catalog->fill(array_filter([
                'name' => $data['name'] ?? null,
                'category' => $data['category'] ?? null,
                'instance_prefix' => isset($data['instancePrefix']) ? strtoupper($data['instancePrefix']) : null,
            ], fn ($v) => $v !== null));
            if (array_key_exists('description', $data)) {
                $catalog->description = $data['description'];
            }
            if (array_key_exists('initiatorGroups', $data)) {
                $catalog->initiator_groups = $data['initiatorGroups'] ?: null;
            }
            if (array_key_exists('requesterCanCancel', $data)) {
                $catalog->requester_can_cancel = (bool) $data['requesterCanCancel']; // vale na hora, inclusive para solicitações em andamento (N01)
            }
            if (array_key_exists('blockPublishOnFailingScenarios', $data)) {
                $catalog->block_publish_on_failing_scenarios = (bool) $data['blockPublishOnFailingScenarios']; // M04
            }
            if (array_key_exists('calendarId', $data)) {
                $catalog->calendar_id = $data['calendarId'];
            }
            if (array_key_exists('icon', $data)) {
                $catalog->icon = $data['icon']; // propriedade do fluxo: não cria versão nem muda hash; null limpa
            }
            $catalog->save();
            AuditLogger::record('flow.updated', 'process_catalog', $catalog->id, ['fields' => array_keys($data)], diff: AuditDiff::between($before, $catalog->only(array_keys($before))), context: ['object_name' => $catalog->name, 'flow_key' => $catalog->key]);

            return response()->json(['flow' => FlowPresenter::catalog($catalog)]);
        });
    }
}
