<?php

namespace App\Http\Controllers\Api\V1;

use App\Flow\CatalogAreas;
use App\Flow\DraftEditLocks;
use App\Flow\FlowIcons;
use App\FlowDoc\FlowDocAccess;
use App\FlowDoc\FlowDocService;
use App\Models\FlowDocProfile;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Settings\Types\CategoriesSettings;
use App\Support\ApiProblem;
use App\Tenancy\TenantDB;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/** Catálogo e rascunho dos fluxos de documentação (N37, Back-end 1 + 2). */
class FlowDocController extends ApiController
{
    public function __construct(
        private readonly FlowDocService $docs,
        private readonly DraftEditLocks $locks,
        private readonly FlowDocAccess $access,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'area' => ['nullable', 'string', 'max:60'],
            'state' => ['nullable', Rule::in(['current', 'drafting', 'in_review', 'returned', 'archived'])],
            'q' => ['nullable', 'string', 'max:120'],
            'archived' => ['sometimes', 'boolean'],
        ], [
            'area.max' => 'O filtro de área pode ter no máximo 60 caracteres.',
            'state.in' => 'Situação de filtro inválida.',
            'q.max' => 'A busca pode ter no máximo 120 caracteres.',
            'archived.boolean' => 'Filtro de arquivados inválido.',
        ]);
        $user = $this->user();
        $includeArchived = $user->hasRole('admin') && ($filters['archived'] ?? false);
        $rows = ProcessCatalog::documents()
            ->when(! $includeArchived, fn ($q) => $q->where('status', '!=', 'archived'))
            ->when(($filters['area'] ?? null) !== null, function ($q) use ($filters) {
                $area = $filters['area'];
                if ($area === CategoriesSettings::FALLBACK) {
                    $q->whereNotIn('category', array_diff(app(CatalogAreas::class)->names(), [$area]));
                } else {
                    $q->where('category', $area);
                }
            })
            ->orderBy('category')
            ->orderBy('name')
            ->get();

        $profiles = FlowDocProfile::with('owner')->whereIn('catalog_id', $rows->pluck('id'))->get()->keyBy('catalog_id');
        $revStates = $this->docs->loadRevisionStates($rows, $profiles);

        $rows = $rows->filter(function (ProcessCatalog $catalog) use ($user, $profiles, $revStates) {
            $rev = $revStates[$catalog->id];

            return $this->access->canSee($user, $catalog, $profiles->get($catalog->id), $rev['current'], $rev['pending'], true);
        })->values();

        $q = mb_strtolower(trim((string) ($filters['q'] ?? '')));
        if ($q !== '') {
            $rows = $rows->filter(function (ProcessCatalog $catalog) use ($profiles, $q) {
                $profile = $profiles->get($catalog->id);
                $haystack = mb_strtolower(implode(' ', [
                    $catalog->name, (string) $catalog->description, (string) ($profile?->data['code'] ?? ''),
                    (string) ($profile?->owner->name ?? ''), implode(' ', (array) ($profile?->data['tags'] ?? [])),
                ]));

                return str_contains($haystack, $q);
            })->values();
        }

        $editors = $this->locks->draftEditors($rows->pluck('id')->all(), $user);
        $pins = TenantDB::table('user_pinned_flows')->where('user_id', $user->id)->whereIn('catalog_id', $rows->pluck('id'))->pluck('catalog_id')->flip();
        $allItems = $rows->map(fn (ProcessCatalog $catalog) => $this->docs->item(
            $catalog,
            $user,
            $profiles->get($catalog->id),
            $editors[$catalog->id] ?? null,
            isset($pins[$catalog->id]),
            $revStates[$catalog->id],
        ))->values();

        $state = $filters['state'] ?? null;
        $items = $state !== null
            ? $allItems->filter(fn (array $item) => in_array($state, $item['states'], true))->values()
            : $allItems;

        return response()->json(['data' => $items, 'meta' => ['counts' => $this->counts($allItems)]]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireRole('designer', 'admin');
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:90'],
            'area' => ['required', 'string', 'max:60'],
            'key' => ['nullable', 'string', 'max:64'],
            'icon' => ['nullable', 'string', Rule::in(FlowIcons::ALL)],
            'summary' => ['nullable', 'string', 'max:240'],
            'ownerId' => ['nullable', 'uuid', 'exists:users,id'],
            'code' => ['nullable', 'string', 'max:40'],
            'mapping' => ['nullable', Rule::in(['as-is', 'to-be'])],
        ], $this->docMessages());
        $catalog = $this->docs->create($data, $this->user());

        return response()->json(['flow' => $this->docs->item($catalog, $this->user())], 201);
    }

    public function show(string $key): JsonResponse
    {
        $catalog = $this->findCatalog($key, ProcessCatalog::KIND_DOCUMENTATION);
        $this->access->assertCanSee($this->user(), $catalog);

        $pinned = TenantDB::table('user_pinned_flows')->where('user_id', $this->user()->id)->where('catalog_id', $catalog->id)->exists();

        return response()->json(['flow' => $this->docs->item($catalog, $this->user(), editing: $this->editing($catalog), pinned: $pinned)]);
    }

    public function update(Request $request, string $key): JsonResponse
    {
        $catalog = $this->findCatalog($key, ProcessCatalog::KIND_DOCUMENTATION);
        $this->access->assertCanEdit($this->user(), $catalog);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:3', 'max:90'],
            'area' => ['sometimes', 'string', 'max:60'],
            'icon' => ['sometimes', 'nullable', 'string', Rule::in(FlowIcons::ALL)],
            'summary' => ['sometimes', 'nullable', 'string', 'max:240'],
        ], $this->docMessages());
        $catalog = $this->docs->update($catalog, $data, $this->user());

        return response()->json(['flow' => $this->docs->item($catalog, $this->user())]);
    }

    public function destroy(Request $request, string $key): Response
    {
        $catalog = $this->findCatalog($key, ProcessCatalog::KIND_DOCUMENTATION);
        $this->access->assertCanEdit($this->user(), $catalog);
        $this->docs->delete($catalog, (string) $request->query('confirm', ''), $this->user());

        return response()->noContent();
    }

    public function archive(string $key): JsonResponse
    {
        return $this->archived($key, true);
    }

    public function unarchive(string $key): JsonResponse
    {
        return $this->archived($key, false);
    }

    public function pin(string $key): Response
    {
        $catalog = $this->pinnable($key);
        TenantDB::table('user_pinned_flows')->insertOrIgnore(TenantDB::stamp(['user_id' => $this->user()->id, 'catalog_id' => $catalog->id, 'pinned_at' => now('UTC')]));

        return response()->noContent();
    }

    public function unpin(string $key): Response
    {
        $catalog = $this->pinnable($key);
        TenantDB::table('user_pinned_flows')->where('user_id', $this->user()->id)->where('catalog_id', $catalog->id)->delete();

        return response()->noContent();
    }

    public function draft(Request $request, string $key): JsonResponse
    {
        [$catalog, $version] = $this->readableDraft($key);

        return response()->json($this->docs->draft($catalog, $version, $this->user(), DraftEditLockController::sessionHeader($request)));
    }

    public function saveDraft(Request $request, string $key): JsonResponse
    {
        $catalog = $this->findCatalog($key, ProcessCatalog::KIND_DOCUMENTATION);
        $this->access->assertCanEdit($this->user(), $catalog);
        $version = $this->findVersion($catalog, 1);
        $data = $request->validate([
            'baseDraftVersion' => ['required', 'integer', 'min:1'],
            'xml' => ['sometimes', 'string'],
            'profile' => ['sometimes', 'array'],
            'elements' => ['sometimes', 'array'],
        ], [
            'baseDraftVersion.required' => 'Recarregue o rascunho antes de salvar.',
            'baseDraftVersion.integer' => 'Recarregue o rascunho antes de salvar.',
            'baseDraftVersion.min' => 'Recarregue o rascunho antes de salvar.',
            'xml.string' => 'Não foi possível ler o desenho enviado. Recarregue a página e tente de novo.',
            'profile.array' => 'Não foi possível ler a documentação do fluxo. Recarregue a página e tente de novo.',
            'elements.array' => 'Não foi possível ler a documentação dos elementos. Recarregue a página e tente de novo.',
        ]);

        return response()->json($this->docs->saveDraft($catalog, $version, $data, $this->user(), DraftEditLockController::sessionHeader($request)));
    }

    public function validation(string $key): JsonResponse
    {
        [$catalog, $version] = $this->readableDraft($key);

        return response()->json($this->docs->validation($catalog, $version));
    }

    public function discardOrphan(Request $request, string $key, string $elementId): Response
    {
        $catalog = $this->findCatalog($key, ProcessCatalog::KIND_DOCUMENTATION);
        $this->access->assertCanEdit($this->user(), $catalog);
        $this->docs->discardOrphan($catalog, $this->findVersion($catalog, 1), $elementId, $this->user(), DraftEditLockController::sessionHeader($request));

        return response()->noContent();
    }

    /** @return array{0:ProcessCatalog,1:ProcessDefinitionVersion} */
    private function readableDraft(string $key): array
    {
        $catalog = $this->findCatalog($key, ProcessCatalog::KIND_DOCUMENTATION);
        $this->access->assertCanSeeDraft($this->user(), $catalog);

        return [$catalog, $this->findVersion($catalog, 1)];
    }

    private function archived(string $key, bool $archived): JsonResponse
    {
        $this->requireRole('admin');
        $catalog = $this->docs->setArchived($this->findCatalog($key, ProcessCatalog::KIND_DOCUMENTATION), $archived, $this->user());

        return response()->json(['flow' => $this->docs->item($catalog, $this->user())]);
    }

    private function pinnable(string $key): ProcessCatalog
    {
        $catalog = $this->findCatalog($key, ProcessCatalog::KIND_DOCUMENTATION);
        if ($catalog->status === 'archived') {
            throw ApiProblem::notFound('Documento não encontrado.');
        }
        $this->access->assertCanSee($this->user(), $catalog);

        return $catalog;
    }

    /** @return array<string,mixed>|null */
    private function editing(ProcessCatalog $catalog): ?array
    {
        return $this->locks->draftEditors([$catalog->id], $this->user())[$catalog->id] ?? null;
    }

    /** @param Collection<int,array<string,mixed>> $items @return array<string,int> */
    private function counts(Collection $items): array
    {
        $counts = [
            'all' => $items->count(),
            'current' => 0,
            'drafting' => 0,
            'in_review' => 0,
            'returned' => 0,
            'archived' => 0,
        ];
        foreach ($items as $item) {
            foreach ((array) ($item['states'] ?? []) as $st) {
                if (isset($counts[$st])) {
                    $counts[$st]++;
                }
            }
        }

        return $counts;
    }

    /** @return array<string,string> */
    private function docMessages(): array
    {
        return [
            'name.required' => 'Informe um nome para o documento.',
            'name.string' => 'Informe um nome válido para o documento.',
            'name.min' => 'O nome do documento precisa ter pelo menos 3 caracteres.',
            'name.max' => 'O nome do documento pode ter no máximo 90 caracteres.',
            'area.required' => 'Escolha a área do documento.',
            'area.string' => 'Escolha uma área válida.',
            'area.max' => 'O nome da área pode ter no máximo 60 caracteres.',
            'key.string' => 'Chave inválida.',
            'key.max' => 'A chave pode ter no máximo 64 caracteres.',
            'icon.in' => FlowIcons::MESSAGE,
            'icon.string' => FlowIcons::MESSAGE,
            'summary.string' => 'Resumo inválido.',
            'summary.max' => 'O resumo pode ter no máximo 240 caracteres.',
            'ownerId.uuid' => 'Informe um dono válido.',
            'ownerId.exists' => 'Escolha uma pessoa ativa para ser o dono do documento.',
            'code.string' => 'Código inválido.',
            'code.max' => 'O código pode ter no máximo 40 caracteres.',
            'mapping.in' => 'Escolha "como é hoje" (as-is) ou "como deve ser" (to-be).',
        ];
    }
}
