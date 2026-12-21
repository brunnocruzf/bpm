<?php

namespace App\FlowDoc;

use App\Audit\AuditDiff;
use App\Flow\CatalogAreas;
use App\Flow\DraftEditLocks;
use App\Flow\History\DraftHistory;
use App\Flow\Keys;
use App\Flow\StageService;
use App\Models\DefinitionVersionEvent as Event;
use App\Models\FlowDocElement;
use App\Models\FlowDocProfile;
use App\Models\FlowDocRevision;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\User;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Regras de escrita e leitura do documento de processo (N37, Back-end 1 + 2). */
final class FlowDocService
{
    public function __construct(
        private readonly FlowDocStore $store,
        private readonly FlowDocValidator $validator,
        private readonly DraftHistory $history,
        private readonly StageService $stages,
        private readonly DraftEditLocks $locks,
        private readonly FlowDocAccess $access,
    ) {}

    /** @param array<string,mixed> $data */
    public function create(array $data, User $user): ProcessCatalog
    {
        $this->plain((string) $data['name'], 'name');
        $this->plain($data['summary'] ?? null, 'summary');
        $key = $this->key($data['name'], $data['key'] ?? null);

        return DB::transaction(function () use ($data, $user, $key) {
            $areas = app(CatalogAreas::class);
            $areas->lock();
            $areas->validate($data['area']);
            $catalog = ProcessCatalog::create([
                'key' => $key,
                'kind' => ProcessCatalog::KIND_DOCUMENTATION,
                'name' => $data['name'],
                'category' => $data['area'],
                'description' => $data['summary'] ?? null,
                'icon' => $data['icon'] ?? null,
                'status' => 'active',
                'instance_prefix' => null,
                'created_by' => $user->id,
            ]);
            $version = ProcessDefinitionVersion::create([
                'catalog_id' => $catalog->id,
                'version' => 1,
                'status' => ProcessDefinitionVersion::STATUS_DRAFT,
                'bpmn_xml' => FlowDocXml::blank(),
                'settings' => [],
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);
            $profileData = FlowDocFields::profile([], array_intersect_key($data, array_flip(['code', 'mapping'])));
            FlowDocProfile::create([
                'catalog_id' => $catalog->id,
                'owner_id' => $data['ownerId'] ?? null,
                'data' => $profileData,
                'code' => $profileData['code'] ?? null,
                'tags_text' => null,
            ]);
            $this->history->note($version, $user, 'draft_created', 'Criou o documento e o rascunho.');
            AuditLogger::record('docflow.created', 'process_catalog', $catalog->id, ['key' => $catalog->key, 'version' => 1], null, $user, context: $this->context($catalog));

            return $catalog;
        });
    }

    /** Nome, área, ícone e resumo são do cartão: mudam na hora, fora do rascunho e do histórico. @param array<string,mixed> $data */
    public function update(ProcessCatalog $catalog, array $data, User $user): ProcessCatalog
    {
        $this->plain($data['name'] ?? null, 'name');
        $this->plain($data['summary'] ?? null, 'summary');

        return DB::transaction(function () use ($catalog, $data, $user) {
            if (array_key_exists('area', $data)) {
                $areas = app(CatalogAreas::class);
                $areas->lock();
                $areas->validate($data['area']);
            }
            $locked = ProcessCatalog::whereKey($catalog->id)->lockForUpdate()->firstOrFail();
            $before = $locked->only(['name', 'category', 'description', 'icon']);
            $locked->forceFill([
                'name' => array_key_exists('name', $data) ? $data['name'] : $locked->name,
                'category' => array_key_exists('area', $data) ? $data['area'] : $locked->category,
                'description' => array_key_exists('summary', $data) ? $data['summary'] : $locked->description,
                'icon' => array_key_exists('icon', $data) ? $data['icon'] : $locked->icon,
            ])->save();
            $after = $locked->only(array_keys($before));
            if ($before !== $after) {
                AuditLogger::record('docflow.updated', 'process_catalog', $locked->id, [], null, $user, diff: AuditDiff::between($before, $after), context: $this->context($locked));
            }

            return $locked;
        });
    }

    public function setArchived(ProcessCatalog $catalog, bool $archived, User $user): ProcessCatalog
    {
        return DB::transaction(function () use ($catalog, $archived, $user) {
            $locked = ProcessCatalog::whereKey($catalog->id)->lockForUpdate()->firstOrFail();
            if (($locked->status === 'archived') !== $archived) {
                $before = $locked->only(['status', 'archived_at', 'archived_by', 'archived_by_name']);
                $locked->forceFill([
                    'status' => $archived ? 'archived' : 'active',
                    'archived_at' => $archived ? now('UTC') : null,
                    'archived_by' => $archived ? $user->id : null,
                    'archived_by_name' => $archived ? $user->name : null,
                ])->save();
                AuditLogger::record($archived ? 'docflow.archived' : 'docflow.unarchived', 'process_catalog', $locked->id, [], null, $user,
                    diff: AuditDiff::between($before, $locked->only(array_keys($before))), context: $this->context($locked));
            }

            return $locked;
        });
    }

    public function delete(ProcessCatalog $catalog, string $confirm, User $user): void
    {
        if ($confirm !== $catalog->key) {
            throw ApiProblem::validation(['confirm' => ['Digite o identificador do documento para confirmar a exclusão.']]);
        }
        DB::transaction(function () use ($catalog, $user) {
            $locked = ProcessCatalog::whereKey($catalog->id)->lockForUpdate()->firstOrFail();
            $approvedRevision = FlowDocRevision::where('catalog_id', $locked->id)
                ->whereIn('status', FlowDocRevision::APPROVED_STATUSES)
                ->exists();
            $approvedVersion = ProcessDefinitionVersion::where('catalog_id', $locked->id)
                ->where(fn ($q) => $q->whereNotNull('published_at')->orWhere('status', ProcessDefinitionVersion::STATUS_PUBLISHED))->exists();
            if ($locked->current_published_version_id !== null || $approvedRevision || $approvedVersion) {
                throw ApiProblem::conflict('Este documento já teve uma revisão aprovada e não pode ser excluído. Arquive-o.', 'has_approved_revision');
            }
            AuditLogger::record('docflow.deleted', 'process_catalog', $locked->id, ['key' => $locked->key, 'name' => $locked->name], null, $user, context: $this->context($locked));
            $locked->delete();
        });
    }

    /**
     * Salva XML, documentação do fluxo e documentação dos elementos numa única transação.
     * O histórico separa as entidades alteradas; a descrição sempre termina igual ao XML.
     *
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public function saveDraft(ProcessCatalog $catalog, ProcessDefinitionVersion $version, array $data, User $user, ?string $sessionId): array
    {
        $xmlChanged = false;
        $this->history->capture($version, $user, Event::AREA_DOC, 'doc_saved', function () use ($catalog, $version, $data, $user, $sessionId, &$xmlChanged) {
            $this->locks->assertHolder($version, $user, $sessionId);
            $currentLock = (int) ProcessDefinitionVersion::whereKey($version->id)->value('lock_version');
            if ($currentLock !== (int) $data['baseDraftVersion']) {
                throw ApiProblem::conflict('O rascunho foi alterado por outra pessoa. Recarregue para ver a versão atual.', 'draft_changed', ['draftVersion' => $currentLock]);
            }

            $originalXml = $this->store->xml($version);
            $inputXml = array_key_exists('xml', $data) ? $data['xml'] : $originalXml;
            $index = FlowDocXml::elements(FlowDocXml::load($inputXml));
            $profile = FlowDocProfile::where('catalog_id', $catalog->id)->first() ?? new FlowDocProfile(['catalog_id' => $catalog->id]);
            $profileData = array_key_exists('profile', $data)
                ? FlowDocFields::profile($profile->data ?? [], $data['profile'])
                : ($profile->data ?? []);
            $rows = FlowDocElement::where('catalog_id', $catalog->id)->get()->keyBy('element_id');
            $patches = [];
            $descriptions = [];

            foreach (($data['elements'] ?? []) as $id => $patch) {
                $id = (string) $id;
                $row = $rows->get($id);
                if (! isset($index[$id])) {
                    if ($row !== null && $row->orphaned_at !== null) {
                        throw new ApiProblem(422, 'Documentação sem elemento', 'Essa documentação ficou sem elemento no diagrama e fica guardada até fechar a próxima revisão. Para removê-la, use Descartar em Documentação de elementos removidos.', 'orphan_kept_until_revision');
                    }
                    throw ApiProblem::validation(["elements.$id" => ['Este elemento não está mais no diagrama. Recarregue a página para ver o rascunho atual.']]);
                }
                if ($patch !== null && ! is_array($patch)) {
                    throw ApiProblem::validation(["elements.$id" => [ucfirst(FlowDocFields::FORMAT_ERROR)]]);
                }
                $current = $row->data ?? [];
                if ($index[$id]['description'] !== '') {
                    $current['description'] = $index[$id]['description'];
                } else {
                    unset($current['description']);
                }
                $new = $patch === null ? [] : FlowDocFields::element($current, $patch, "elements.$id");
                $patches[$id] = $new;
                if ($patch === null || array_key_exists('description', $patch)) {
                    $descriptions[$id] = (string) ($new['description'] ?? '');
                }
            }

            $finalXml = $inputXml;
            foreach ($descriptions as $id => $text) {
                if (trim($text) !== ($index[$id]['description'] ?? '')) {
                    $finalXml = FlowDocXml::withDescriptions($inputXml, $descriptions);
                    break;
                }
            }
            $xmlChanged = $finalXml !== $inputXml;
            $this->store->setXml($catalog, $version, $finalXml);
            if (array_key_exists('profile', $data)) {
                $profile->forceFill([
                    'catalog_id' => $catalog->id,
                    'data' => $profileData,
                    'code' => $profileData['code'] ?? null,
                    'tags_text' => isset($profileData['tags']) ? implode(' ', $profileData['tags']) : null,
                ])->save();
            }
            if (array_key_exists('elements', $data)) {
                $this->store->patchElements($catalog, $patches, $index);
            }
            $this->store->reconcile($catalog, $version);
            $this->stages->touch($version, $user);
            $catalog->touch();
            AuditLogger::record('docflow.saved', 'process_definition_version', $version->id, [
                'xml' => array_key_exists('xml', $data),
                'profile' => array_key_exists('profile', $data),
                'elements' => array_map('strval', array_keys($patches)),
            ], null, $user, context: $this->context($catalog) + ['definition_version' => 1]);
        });

        return $this->draftResult($catalog, $version->fresh(), $user, $sessionId, $xmlChanged);
    }

    public function discardOrphan(ProcessCatalog $catalog, ProcessDefinitionVersion $version, string $elementId, User $user, ?string $sessionId): void
    {
        $this->history->capture($version, $user, Event::AREA_ELEMENTS, 'doc_saved', function () use ($catalog, $version, $elementId, $user, $sessionId) {
            $this->locks->assertHolder($version, $user, $sessionId);
            $row = FlowDocElement::where('catalog_id', $catalog->id)->where('element_id', $elementId)->whereNotNull('orphaned_at')->first()
                ?? throw ApiProblem::notFound('Documentação sem elemento não encontrada.');
            $row->delete();
            $this->stages->touch($version, $user);
            $catalog->touch();
            AuditLogger::record('docflow.saved', 'process_definition_version', $version->id, ['orphanDiscarded' => $elementId], null, $user,
                context: $this->context($catalog) + ['definition_version' => 1]);
        });
    }

    /** @return array<string,mixed> */
    public function draft(ProcessCatalog $catalog, ProcessDefinitionVersion $version, User $user, ?string $sessionId): array
    {
        return $this->draftResult($catalog, $version, $user, $sessionId, false, true);
    }

    /** @return array{blockers:list<array<string,mixed>>,warnings:list<array<string,mixed>>} */
    public function validation(ProcessCatalog $catalog, ProcessDefinitionVersion $version): array
    {
        $xml = $this->store->xml($version);
        $doc = FlowDocXml::load($xml);
        $profile = FlowDocProfile::where('catalog_id', $catalog->id)->first();
        $docs = FlowDocElement::where('catalog_id', $catalog->id)->whereNull('orphaned_at')->get()->mapWithKeys(fn (FlowDocElement $row) => [$row->element_id => $row->data])->all();

        return $this->validator->validate(FlowDocXml::elements($doc), FlowDocXml::edges($doc), $profile->data ?? [], $profile?->owner_id, $docs, $this->store->orphans($catalog));
    }

    /**
     * Pré-carrega em lote o estado de revisões e hash do rascunho para a listagem do catálogo (sem N+1).
     *
     * @param  Collection<int,ProcessCatalog>  $catalogs
     * @param  Collection<string,FlowDocProfile>  $profiles
     * @return array<string,array{current:?FlowDocRevision,pending:?FlowDocRevision,returned:?FlowDocRevision,hasApproved:bool,draftHash:?string}>
     */
    public function loadRevisionStates(Collection $catalogs, Collection $profiles): array
    {
        $ids = $catalogs->pluck('id')->all();
        if ($ids === []) {
            return [];
        }
        $revisions = FlowDocRevision::with('review')
            ->whereIn('catalog_id', $ids)
            ->orderByDesc('number')
            ->get()
            ->groupBy('catalog_id');

        $currentCatalogIds = [];
        $states = [];
        foreach ($ids as $id) {
            $list = $revisions->get($id, collect());
            $current = $list->firstWhere('status', FlowDocRevision::STATUS_CURRENT);
            $pending = $list->firstWhere('status', FlowDocRevision::STATUS_PENDING);
            $latest = $list->first();
            $returned = ($pending === null && $latest !== null && $latest->status === FlowDocRevision::STATUS_RETURNED) ? $latest : null;
            $hasApproved = $list->contains(fn (FlowDocRevision $r) => $r->isApproved());
            if ($current !== null) {
                $currentCatalogIds[] = $id;
            }
            $states[$id] = [
                'current' => $current,
                'pending' => $pending,
                'returned' => $returned,
                'hasApproved' => $hasApproved,
                'draftHash' => null,
            ];
        }

        if ($currentCatalogIds !== []) {
            $versions = ProcessDefinitionVersion::whereIn('catalog_id', $currentCatalogIds)
                ->where('version', 1)
                ->get()
                ->keyBy('catalog_id');
            $elementsByCatalog = FlowDocElement::whereIn('catalog_id', $currentCatalogIds)
                ->whereNull('orphaned_at')
                ->get()
                ->groupBy('catalog_id');
            foreach ($currentCatalogIds as $id) {
                $ver = $versions->get($id);
                $xml = $ver ? $this->store->xml($ver) : FlowDocXml::blank();
                $profile = $profiles->get($id);
                $elMap = $elementsByCatalog->get($id, collect())
                    ->mapWithKeys(fn (FlowDocElement $r) => [$r->element_id => $r->data])
                    ->all();
                $states[$id]['draftHash'] = FlowDocRevisionService::canonicalHash(
                    $xml,
                    self::normalizeProfile($profile !== null ? $profile->data : []),
                    $elMap,
                );
            }
        }

        return $states;
    }

    /**
     * @param  array{current:?FlowDocRevision,pending:?FlowDocRevision,returned:?FlowDocRevision,hasApproved:bool,draftHash:?string}|null  $revState
     * @return array<string,mixed>
     */
    public function item(ProcessCatalog $catalog, User $viewer, ?FlowDocProfile $profile = null, ?array $editing = null, bool $pinned = false, ?array $revState = null): array
    {
        $profile ??= FlowDocProfile::with('owner')->where('catalog_id', $catalog->id)->first();
        if ($revState === null) {
            $revState = $this->loadRevisionStates(collect([$catalog]), $profile ? collect([$catalog->id => $profile]) : collect())[$catalog->id];
        }

        $current = $revState['current'];
        $pending = $revState['pending'];
        $returned = $revState['returned'];
        $hasApproved = $revState['hasApproved'];

        $canSeeDraft = $this->access->canSeeDraft($viewer, $catalog, $profile, $pending, true);
        $draftChanged = $canSeeDraft && ($current === null || $revState['draftHash'] !== $current->hash);

        $states = [];
        if ($current !== null) {
            $states[] = 'current';
        }
        if ($canSeeDraft && ($current === null || $draftChanged)) {
            $states[] = 'drafting';
        }
        if ($canSeeDraft && $pending !== null) {
            $states[] = 'in_review';
        }
        if ($canSeeDraft && $pending === null && $returned !== null) {
            $states[] = 'returned';
        }
        if ($catalog->status === 'archived') {
            $states[] = 'archived';
        }

        $owner = $profile?->owner;
        $currentReview = $current?->review;
        $returnedReview = $returned?->review;

        return [
            'key' => $catalog->key,
            'name' => $catalog->name,
            'summary' => $catalog->description,
            'area' => $catalog->category,
            'icon' => $catalog->icon,
            'code' => $profile?->data['code'] ?? null,
            'mapping' => $profile?->data['mapping'] ?? null,
            'owner' => $owner ? ['id' => $owner->id, 'name' => $owner->name] : null,
            'tags' => array_values((array) ($profile?->data['tags'] ?? [])),
            'states' => $states,
            'current' => $current ? [
                'number' => $current->number,
                'title' => $current->title,
                'approvedAt' => ($currentReview !== null ? $currentReview->decided_at : $current->requested_at)->toIso8601String(),
                'approvedBy' => [
                    'id' => $currentReview !== null ? (string) ($currentReview->decided_by ?? '') : '',
                    'name' => $currentReview !== null ? $currentReview->decided_by_name : $current->reviewer_name,
                ],
            ] : null,
            'pending' => $canSeeDraft && $pending ? [
                'number' => $pending->number,
                'title' => $pending->title,
                'requestedAt' => $pending->requested_at->toIso8601String(),
                'author' => ['id' => (string) ($pending->author_id ?? ''), 'name' => $pending->author_name],
                'reviewer' => ['type' => $pending->reviewer_type, 'id' => $pending->reviewer_id, 'name' => $pending->reviewer_name],
            ] : null,
            'returned' => $canSeeDraft && $pending === null && $returned ? [
                'number' => $returned->number,
                'decidedAt' => ($returnedReview !== null ? $returnedReview->decided_at : ($returned->updated_at ?? $returned->requested_at))->toIso8601String(),
                'comment' => $returnedReview !== null ? (string) ($returnedReview->comment ?? '') : '',
            ] : null,
            'draftChanged' => $draftChanged,
            'editing' => $canSeeDraft && $editing !== null ? [
                'user' => ['id' => $editing['id'], 'name' => $editing['name']],
                'mine' => (bool) $editing['mine'],
                'since' => $editing['since'],
            ] : null,
            'pinned' => $pinned,
            'archivedAt' => $catalog->archived_at?->toIso8601String(),
            'updatedAt' => $catalog->updated_at?->toIso8601String(),
            'permissions' => $this->access->permissions($viewer, $catalog, $profile, $pending, $hasApproved),
        ];
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    public static function normalizeProfile(array $data): array
    {
        $out = [];
        foreach (FlowDocFields::PROFILE as $field => $spec) {
            $out[$field] = $data[$field] ?? (in_array($spec['type'], ['strings', 'areas', 'risks', 'glossary', 'refs'], true) ? [] : ($spec['type'] === 'text' ? '' : null));
        }

        return $out;
    }

    /** @return array<string,mixed> */
    private function draftResult(ProcessCatalog $catalog, ProcessDefinitionVersion $version, User $user, ?string $sessionId, bool $xmlChanged, bool $withXml = false): array
    {
        $profile = FlowDocProfile::with('owner')->where('catalog_id', $catalog->id)->first();
        $rows = FlowDocElement::where('catalog_id', $catalog->id)->whereNull('orphaned_at')->get()->keyBy('element_id');
        $doc = FlowDocXml::load($this->store->xml($version));
        $index = FlowDocXml::elements($doc);
        $inherited = [];
        foreach ($index as $id => $element) {
            if ($element['kind'] === 'activity' && $element['lane'] !== null && trim((string) ($rows->get($id)?->data['responsible'] ?? '')) === '') {
                $inherited[$id] = ['laneId' => $element['lane'], 'laneName' => (string) ($element['laneName'] ?? '')];
            }
        }
        $out = [
            'draftVersion' => (int) $version->lock_version,
            'savedAt' => $version->updated_at?->toIso8601String(),
            'profile' => self::normalizeProfile($profile->data ?? []),
            'elements' => $rows->map(fn (FlowDocElement $row) => $row->data)->all(),
            'inheritedResponsible' => $inherited,
            'orphans' => $this->store->orphans($catalog),
            'validation' => $this->validation($catalog, $version),
            'edit' => $this->locks->state($version, $user, $sessionId),
        ];
        if (! $withXml) {
            $out['xmlChanged'] = $xmlChanged;
        }
        if ($withXml || $xmlChanged) {
            $out['xml'] = $this->store->xml($version);
        }

        return $out;
    }

    private function key(string $name, ?string $given): string
    {
        $suggested = $given === null || $given === '';
        $key = $suggested ? Keys::slug($name) : $given;
        if (! preg_match('/^[a-z][a-z0-9_]{2,63}$/', $key)) {
            throw ApiProblem::validation(['key' => ['Chave inválida: use minúsculas, números e _ (3 a 64 caracteres, iniciando por letra).']]);
        }
        if (! ProcessCatalog::where('key', $key)->exists()) {
            return $key;
        }
        if (! $suggested) {
            throw ApiProblem::conflict("Já existe um fluxo ou documento com a chave \"$key\". Escolha outra chave.", 'duplicate_key');
        }
        $base = substr($key, 0, 58);
        $i = 2;
        while (ProcessCatalog::where('key', "{$base}_$i")->exists()) {
            $i++;
        }

        return "{$base}_$i";
    }

    private function plain(mixed $value, string $field): void
    {
        if (is_string($value) && preg_match('/<[a-zA-Z\/!?]/', $value)) {
            throw new ApiProblem(422, 'Texto não aceito', FlowDocFields::HTML_DETAIL, 'html_not_allowed', [$field => [FlowDocFields::HTML_DETAIL]]);
        }
    }

    /** @return array<string,mixed> */
    private function context(ProcessCatalog $catalog): array
    {
        return ['flow_key' => $catalog->key, 'object_name' => $catalog->name, 'kind' => $catalog->kind];
    }
}
