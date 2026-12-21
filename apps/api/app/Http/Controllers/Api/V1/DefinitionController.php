<?php

namespace App\Http\Controllers\Api\V1;

use App\Flow\BpmnGenerator;
use App\Flow\BpmnImporter;
use App\Flow\DraftEditLocks;
use App\Flow\FlowDeletionService;
use App\Flow\FlowGraph;
use App\Flow\FlowPresenter;
use App\Flow\FormSchemaService;
use App\Flow\History\DraftHistory;
use App\Flow\PublishService;
use App\Flow\StageService;
use App\Flow\VersionService;
use App\Forms\FormioSchema;
use App\Migration\InstanceMigrations;
use App\Migration\MigrationCheck;
use App\Models\FormSchemaVersion;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** Versões, etapas, rotas, formulários, BPMN, validação e publicação. */
class DefinitionController extends ApiController
{
    public function __construct(private readonly DraftEditLocks $locks, private readonly DraftHistory $history) {}

    /** Alteração do rascunho com o evento do histórico na mesma transação. */
    private function recorded(ProcessDefinitionVersion $version, string $area, string $kind, callable $mutation): mixed
    {
        return $this->history->capture($version, $this->user(), $area, $kind, $mutation);
    }

    private function readable(string $key, int|string $v): ProcessDefinitionVersion
    {
        if (! $this->canReadDefinitions()) {
            throw ApiProblem::forbidden();
        }

        return $this->findVersion($this->findCatalog($key), $v);
    }

    /** Alteração do rascunho: papel de edição e, em rascunho, a edição exclusiva da aba (X-Edit-Session). */
    private function writable(Request $request, string $key, int|string $v): ProcessDefinitionVersion
    {
        $this->requireRole('designer', 'admin');
        $version = $this->findVersion($this->findCatalog($key), $v);
        if ($version->isDraft()) {
            $this->locks->assertHolder($version, $this->user(), DraftEditLockController::sessionHeader($request));
        }

        return $version;
    }

    private function stage(ProcessDefinitionVersion $version, string $stageKey): ProcessStageVersion
    {
        return ProcessStageVersion::where('definition_version_id', $version->id)->where('stage_key', $stageKey)->first()
            ?? throw ApiProblem::notFound('Etapa não encontrada.');
    }

    private function form(ProcessDefinitionVersion $version, string $formKey): FormSchemaVersion
    {
        return FormSchemaVersion::where('definition_version_id', $version->id)->where('form_key', $formKey)->first()
            ?? throw ApiProblem::notFound('Formulário não encontrado.');
    }

    public function versions(string $key): JsonResponse
    {
        if (! $this->canReadDefinitions()) {
            throw ApiProblem::forbidden();
        }
        $catalog = $this->findCatalog($key);

        return response()->json(['data' => $catalog->versions()->with('latestDeploy')->get()->map(fn ($v) => [
            'version' => $v->version, 'status' => $v->status, 'hash' => $v->hash,
            'publishedAt' => $v->published_at?->toIso8601String(), 'engineDeployed' => $v->engine_definition_id !== null,
            ...FlowPresenter::deployment($v),
        ])]);
    }

    /** POST /definitions/{key}/versions — novo rascunho clonado da última versão. */
    public function createDraft(Request $request, string $key, VersionService $service): JsonResponse
    {
        $this->requireRole('designer', 'admin');
        $data = $request->validate(['sessionId' => ['nullable', 'string', 'regex:/^[A-Za-z0-9\-_:.]{8,64}$/']]);
        $catalog = $this->findCatalog($key);
        $existing = $catalog->draftVersion();
        $version = $service->createDraft($catalog, $this->user());
        // rascunho novo já sai com a edição; um existente só é tomado se estiver livre
        $sessionId = $data['sessionId'] ?? null;
        if ($sessionId !== null && ($existing === null || $this->locks->active($version) === null)) {
            $this->locks->acquire($version, $this->user(), $sessionId);
        }

        return response()->json([...FlowPresenter::version($version), 'edit' => $this->locks->state($version, $this->user(), $sessionId)], 201);
    }

    /** Descarta o rascunho em edição de um fluxo já publicado (a versão publicada continua valendo). */
    public function discardDraft(Request $request, string $key, string $v, FlowDeletionService $service): Response
    {
        $version = $this->writable($request, $key, $v);
        $service->discardDraft($version->catalog, $version, $this->user());

        return response()->noContent();
    }

    public function show(Request $request, string $key, string $v): JsonResponse
    {
        $version = $this->readable($key, $v);

        return response()->json([...FlowPresenter::version($version), 'edit' => $this->locks->state($version, $this->user(), DraftEditLockController::sessionHeader($request))]);
    }

    /** PATCH .../settings — meta total do fluxo, versionada com o rascunho (M14). */
    public function updateSettings(Request $request, string $key, string $v): JsonResponse
    {
        $version = $this->writable($request, $key, $v);
        $data = $request->validate([
            'targetDurationDays' => ['present', 'nullable', 'integer', 'min:1', 'max:3650'],
            'lockVersion' => ['sometimes', 'integer'],
        ]);
        StageService::assertDraft($version, isset($data['lockVersion']) ? (int) $data['lockVersion'] : null);
        $this->recorded($version, 'settings', 'settings_updated', function () use ($version, $data) {
            $settings = (array) ($version->settings ?? []);
            if ($data['targetDurationDays'] === null) {
                unset($settings['targetDurationDays']);
            } else {
                $settings['targetDurationDays'] = (int) $data['targetDurationDays'];
            }
            $version->forceFill(['settings' => $settings, 'updated_by' => $this->user()->id]);
            $version->lock_version++;
            $version->save();
        });

        return response()->json([...FlowPresenter::version($version->fresh()), 'edit' => $this->locks->state($version->fresh(), $this->user(), DraftEditLockController::sessionHeader($request))]);
    }

    public function addStage(Request $request, string $key, string $v, StageService $service): JsonResponse
    {
        $version = $this->writable($request, $key, $v);
        $data = $request->validate([
            'type' => ['required', 'string'],
            'after' => ['nullable', 'string', 'max:64'],
            'name' => ['nullable', 'string', 'max:120'],
        ]);
        $stage = $this->recorded($version, 'stage', 'stage_added', fn () => $service->add($version, $data['type'], $data['after'] ?? null, $data['name'] ?? null, $this->user()));

        return response()->json(['stage' => ['key' => $stage->stage_key], 'version' => FlowPresenter::version($version->fresh())], 201);
    }

    public function updateStage(Request $request, string $key, string $v, string $stageKey, StageService $service): JsonResponse
    {
        $version = $this->writable($request, $key, $v);
        $attrs = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'type' => ['sometimes', 'string'],
            'lane' => ['sometimes', 'nullable', 'string', 'max:40'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'config' => ['sometimes', 'array'],
            'lockVersion' => ['sometimes', 'integer'],
        ]);
        $this->recorded($version, 'stage', 'stage_updated', fn () => $service->update($this->stage($version, $stageKey), $attrs, $this->user()));

        return response()->json(FlowPresenter::version($version->fresh()));
    }

    public function deleteStage(Request $request, string $key, string $v, string $stageKey, StageService $service): JsonResponse
    {
        $version = $this->writable($request, $key, $v);
        $this->recorded($version, 'stage', 'stage_deleted', fn () => $service->delete($this->stage($version, $stageKey), $this->user()));

        return response()->json(FlowPresenter::version($version->fresh()));
    }

    public function reorderStages(Request $request, string $key, string $v, StageService $service): JsonResponse
    {
        $version = $this->writable($request, $key, $v);
        $data = $request->validate(['keys' => ['required', 'array', 'max:500'], 'keys.*' => ['string', 'max:64']]);
        $this->recorded($version, 'stage', 'stages_reordered', fn () => $service->reorder($version, $data['keys'], $this->user()));

        return response()->json(FlowPresenter::version($version->fresh()));
    }

    public function setTransitions(Request $request, string $key, string $v, string $stageKey, StageService $service): JsonResponse
    {
        $version = $this->writable($request, $key, $v);
        $data = $request->validate([
            'transitions' => ['present', 'array', 'max:20'],
            'transitions.*.target' => ['required', 'string', 'max:64'],
            'transitions.*.condition' => ['nullable', 'array'],
            'transitions.*.isDefault' => ['nullable', 'boolean'],
            'transitions.*.label' => ['nullable', 'string', 'max:120'],
        ]);
        $this->recorded($version, 'stage', 'transitions_changed', fn () => $service->setTransitions($this->stage($version, $stageKey), $data['transitions'], $this->user()));

        return response()->json(FlowPresenter::version($version->fresh()));
    }

    /** GET .../forms/{formKey} — somente schema; sem credenciais nem URLs administrativas. */
    public function showForm(string $key, string $v, string $formKey): JsonResponse
    {
        $version = $this->readable($key, $v);
        $form = $this->form($version, $formKey);

        return response()->json([
            'id' => $form->id, 'formKey' => $form->form_key, 'title' => $form->title, 'status' => $form->status,
            'hash' => $form->hash, 'stageKey' => $form->stage?->stage_key, 'schema' => $form->schema,
            'lockVersion' => $version->lock_version,
        ]);
    }

    /** PUT .../forms/{formKey} — salva schema Form.io apenas em rascunho, após sanitização. */
    public function saveForm(Request $request, string $key, string $v, string $formKey, FormSchemaService $service): JsonResponse
    {
        $version = $this->writable($request, $key, $v);
        $data = $request->validate([
            'schema' => ['required', 'array'],
            'schema.components' => ['present', 'array'],
            'title' => ['nullable', 'string', 'max:160'],
            'lockVersion' => ['nullable', 'integer'],
        ]);
        $form = $this->recorded($version, 'form', 'form_saved', fn () => $service->save($this->form($version, $formKey), $data['schema'], $data['title'] ?? null, $this->user(), $data['lockVersion'] ?? null));

        return response()->json([
            'id' => $form->id, 'formKey' => $form->form_key, 'title' => $form->title, 'hash' => $form->hash,
            'schema' => $form->schema, 'lockVersion' => $version->fresh()->lock_version,
            'fieldCount' => count(FormioSchema::dataComponents($form->schema['components'] ?? [])),
            'warnings' => $service->warnings(),
        ]);
    }

    public function copyForm(Request $request, string $key, string $v, string $formKey, FormSchemaService $service): JsonResponse
    {
        $version = $this->writable($request, $key, $v);
        $data = $request->validate(['sourceFormId' => ['required', 'uuid']]);
        $source = FormSchemaVersion::find($data['sourceFormId']) ?? throw ApiProblem::notFound('Formulário modelo não encontrado.');
        $form = $this->recorded($version, 'form', 'form_copied', fn () => $service->copyFrom($this->form($version, $formKey), $source, $this->user()));

        return response()->json(['id' => $form->id, 'formKey' => $form->form_key, 'schema' => $form->schema]);
    }

    /** Biblioteca para "usar como modelo" (cópia independente). */
    public function formLibrary(Request $request): JsonResponse
    {
        $this->requireRole('designer', 'admin');
        $q = trim((string) $request->query('q', ''));
        $forms = DB::table('form_schema_version')
            ->join('process_definition_version as v', 'v.id', '=', 'form_schema_version.definition_version_id')
            ->join('process_catalog as c', 'c.id', '=', 'v.catalog_id')
            ->where('c.kind', ProcessCatalog::KIND_PROCESS)
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('form_schema_version.title', 'like', "%$q%")->orWhere('c.name', 'like', "%$q%")))
            ->orderByDesc('form_schema_version.updated_at')
            ->limit(50)
            ->get(['form_schema_version.id', 'form_schema_version.title', 'form_schema_version.form_key', 'form_schema_version.schema', 'c.name as flow_name', 'v.version']);

        return response()->json(['data' => $forms->map(fn (object $f) => [
            'id' => $f->id, 'title' => $f->title, 'formKey' => $f->form_key, 'flowName' => $f->flow_name, 'version' => (int) $f->version,
            'fieldCount' => count(FormioSchema::dataComponents((array) (json_decode((string) $f->schema, true)['components'] ?? []))),
        ])]);
    }

    /** BPMN XML: rascunho gerado na hora; publicada devolve o artefato congelado. */
    public function bpmn(string $key, string $v, BpmnGenerator $generator): Response
    {
        $version = $this->readable($key, $v);
        $xml = $version->isDraft() || ! $version->bpmn_xml ? $generator->generate(FlowGraph::load($version)) : $version->bpmn_xml;

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'inline; filename="'.$version->catalog->key.'-v'.$version->version.'.bpmn"',
        ]);
    }

    public function importBpmn(Request $request, string $key, string $v, BpmnImporter $importer): JsonResponse
    {
        $version = $this->writable($request, $key, $v);
        $data = $request->validate(['xml' => ['required', 'string', 'max:2097152']]);
        $summary = $this->recorded($version, 'diagram', 'diagram_imported', fn () => $importer->import($version, $data['xml'], $this->user()));

        return response()->json(['summary' => $summary, 'version' => FlowPresenter::version($version->fresh())]);
    }

    public function validateVersion(Request $request, string $key, string $v, PublishService $service): JsonResponse
    {
        $version = $this->readable($key, $v);
        if ($version->isDraft() && DraftEditLocks::canEdit($this->user())) {
            $this->locks->assertHolder($version, $this->user(), DraftEditLockController::sessionHeader($request));
        }
        $problems = $service->validate($version);

        return response()->json(['problems' => $problems, 'valid' => ! collect($problems)->contains('severity', 'error')]);
    }

    public function publish(Request $request, string $key, string $v, PublishService $service): JsonResponse
    {
        $this->requireRole('publisher', 'admin');
        $version = $this->findVersion($this->findCatalog($key), $v);
        if ($version->isDraft()) {
            $this->locks->assertHolderOrFree($version, $this->user(), DraftEditLockController::sessionHeader($request));
        }
        // N14: "aplicar também às solicitações em andamento": confere a compatibilidade antes de publicar
        $request->validate(['migrate' => ['sometimes', 'boolean']]);
        $migrate = $version->isDraft() && $request->boolean('migrate');
        $check = $migrate ? app(MigrationCheck::class)->for($version->catalog, $version) : null;
        if ($check && $check['runningCount'] > 0 && ! $check['compatible']) {
            throw new ApiProblem(422, 'Migração não permitida', 'Esta mudança não pode ser aplicada às solicitações em andamento. Publique só para as novas.', 'migration_incompatible', [], ['reasons' => $check['reasons']]);
        }
        $published = $service->publish($version, $this->user());
        $this->locks->clear($published, $this->user(), 'published');
        $migration = null;
        if ($check && $check['runningCount'] > 0 && ($from = ProcessDefinitionVersion::where('catalog_id', $published->catalog_id)->where('version', $check['fromVersion'])->first())) {
            $migrations = app(InstanceMigrations::class);
            $migration = $migrations->present($migrations->request($from, $published, $this->user()), false);
        }

        return response()->json(FlowPresenter::version($published) + ['migration' => $migration], 202);
    }
}
