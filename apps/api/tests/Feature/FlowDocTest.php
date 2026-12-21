<?php

namespace Tests\Feature;

use App\Flow\CatalogAreas;
use App\Flow\DraftTestService;
use App\Flow\PublishService;
use App\FlowDoc\FlowDocFields;
use App\FlowDoc\FlowDocLabels;
use App\FlowDoc\FlowDocXml;
use App\Models\AuditEvent;
use App\Models\DefinitionVersionEvent;
use App\Models\DraftEditLock;
use App\Models\EngineCommand;
use App\Models\FlowDocElement;
use App\Models\FlowDocProfile;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion;
use App\Packages\Bpmpkg\PackageExporter;
use App\Runtime\InstanceService;
use App\Support\ApiProblem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FlowDocTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'solicitacao_de_compra';

    private const BASE = '/api/v1/doc-flows/solicitacao_de_compra';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        config(['bpm.drafts.form_merge_minutes' => 0]);
    }

    private function createDoc(array $over = [], string $user = 'designer'): string
    {
        $body = array_merge([
            'name' => 'Solicitação de compra',
            'area' => 'Compras',
            'summary' => 'Da necessidade ao recebimento.',
            'icon' => 'shopping-cart',
            'ownerId' => $this->dev('designer')->id,
            'code' => 'POP-COM-001',
            'mapping' => 'as-is',
        ], $over);
        $response = $this->as($user)->postJson('/api/v1/doc-flows', $body)->assertCreated();

        return $response->json('flow.key');
    }

    private function takeDoc(string $key = self::KEY, string $user = 'designer', string $session = self::EDIT_SESSION): void
    {
        $this->as($user)->withHeader('X-Edit-Session', $session)->postJson("/api/v1/doc-flows/$key/edit-lock", ['sessionId' => $session])->assertOk();
    }

    private function saveDoc(array $patch, string $key = self::KEY, string $user = 'designer')
    {
        $version = ProcessCatalog::where('key', $key)->firstOrFail()->draftVersion();

        return $this->as($user)->patchJson("/api/v1/doc-flows/$key/draft", $patch + ['baseDraftVersion' => $version->lock_version]);
    }

    private function xml(string $body): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<bpmn:definitions xmlns:bpmn="http://www.omg.org/spec/BPMN/20100524/MODEL" xmlns:bpmndi="http://www.omg.org/spec/BPMN/20100524/DI" xmlns:dc="http://www.omg.org/spec/DD/20100524/DC" xmlns:di="http://www.omg.org/spec/DD/20100524/DI" id="Definitions_1" targetNamespace="http://btech.local/doc">
  $body
  <bpmndi:BPMNDiagram id="Diagram_1"><bpmndi:BPMNPlane id="Plane_1" bpmnElement="Process_1" /></bpmndi:BPMNDiagram>
</bpmn:definitions>
XML;
    }

    private function process(string $nodes): string
    {
        return $this->xml('<bpmn:process id="Process_1" isExecutable="false">'.$nodes.'</bpmn:process>');
    }

    private function event(string $kind): DefinitionVersionEvent
    {
        return DefinitionVersionEvent::where('kind', $kind)->orderByDesc('seq')->firstOrFail();
    }

    public function test_create_document_has_only_a_draft_and_never_creates_runtime_entities(): void
    {
        $this->createDoc();
        $catalog = ProcessCatalog::where('key', self::KEY)->firstOrFail();
        $version = $catalog->draftVersion();

        $this->assertSame(ProcessCatalog::KIND_DOCUMENTATION, $catalog->kind);
        $this->assertNull($catalog->instance_prefix);
        $this->assertSame(1, $catalog->versions()->count());
        $this->assertSame(ProcessDefinitionVersion::STATUS_DRAFT, $version->status);
        $this->assertStringContainsString('<bpmn:process id="Process_1" isExecutable="false" />', $version->bpmn_xml);
        $this->assertSame('POP-COM-001', FlowDocProfile::where('catalog_id', $catalog->id)->value('code'));
        $this->assertSame(0, ProcessStageVersion::count());
        $this->assertSame(0, EngineCommand::count());
        $this->assertSame(0, ProcessInstance::count());
        $this->assertSame(1, AuditEvent::where('action', 'docflow.created')->count());
        $this->assertSame(0, DraftEditLock::count(), 'a criação não toma a edição automaticamente');

        $this->expectException(ApiProblem::class);
        try {
            $catalog->forceFill(['kind' => ProcessCatalog::KIND_PROCESS])->save();
        } finally {
            $this->assertSame(ProcessCatalog::KIND_DOCUMENTATION, $catalog->fresh()->kind);
        }
    }

    public function test_explicit_duplicate_key_conflicts_and_generated_key_gets_a_suffix(): void
    {
        $this->createDoc();
        $this->as('designer')->postJson('/api/v1/doc-flows', ['name' => 'Outro documento', 'area' => 'Compras', 'key' => self::KEY])
            ->assertStatus(409)->assertJsonPath('code', 'duplicate_key');
        $this->as('designer')->postJson('/api/v1/doc-flows', ['name' => 'Solicitação de compra', 'area' => 'Compras'])
            ->assertCreated()->assertJsonPath('flow.key', self::KEY.'_2');
        $this->assertSame(2, ProcessCatalog::documents()->count());
    }

    public function test_document_and_executable_catalogs_do_not_leak_into_each_other(): void
    {
        $this->createDoc();
        $this->as('designer')->postJson('/api/v1/flows', ['name' => 'Fluxo executável', 'category' => 'Compras'])->assertCreated();

        $processes = collect($this->as('designer')->getJson('/api/v1/catalog/processes')->assertOk()->json('data'));
        $this->assertTrue($processes->contains('key', 'fluxo_executavel'));
        $this->assertFalse($processes->contains('key', self::KEY));
        $docs = collect($this->as('designer')->getJson('/api/v1/doc-flows')->assertOk()->json('data'));
        $this->assertTrue($docs->contains('key', self::KEY));
        $this->assertFalse($docs->contains('key', 'fluxo_executavel'));
        $this->as('designer')->getJson('/api/v1/flows/'.self::KEY)->assertNotFound();
        $this->as('designer')->getJson('/api/v1/doc-flows/fluxo_executavel')->assertNotFound();
        $this->as('designer')->getJson('/api/v1/definitions/'.self::KEY.'/versions/1')->assertNotFound();
    }

    public function test_list_filters_by_area_search_and_state_without_changing_counts(): void
    {
        $this->createDoc();
        $this->as('designer')->getJson('/api/v1/doc-flows?area=Compras&q=POP-COM')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.counts.all', 1)->assertJsonPath('meta.counts.drafting', 1);
        $this->as('designer')->getJson('/api/v1/doc-flows?q=Diego%20Designer')->assertOk()->assertJsonCount(1, 'data');
        $this->as('designer')->getJson('/api/v1/doc-flows?area=Outros')->assertOk()->assertJsonCount(0, 'data');
        $this->as('designer')->getJson('/api/v1/doc-flows?state=current')
            ->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.counts.all', 1)->assertJsonPath('meta.counts.drafting', 1);
        $this->as('designer')->getJson('/api/v1/doc-flows?state=drafting')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_roles_are_enforced_on_catalog_draft_and_mutations(): void
    {
        $this->createDoc();

        $this->as('auditor')->getJson(self::BASE.'/draft')->assertOk();
        $this->as('auditor')->postJson('/api/v1/doc-flows', ['name' => 'Não permitido', 'area' => 'Compras'])->assertForbidden();
        $this->as('auditor')->patchJson(self::BASE, ['name' => 'Não permitido'])->assertForbidden();
        $this->as('auditor')->postJson(self::BASE.'/archive')->assertForbidden();
        $this->as('publisher')->getJson(self::BASE.'/draft')->assertOk();
        $this->as('publisher')->patchJson(self::BASE, ['name' => 'Pode editar por também ser designer'])->assertOk();
        $this->as('cq')->getJson('/api/v1/doc-flows')->assertOk()->assertJsonCount(0, 'data');
        $this->as('cq')->getJson(self::BASE)->assertNotFound();
        $this->as('cq')->getJson(self::BASE.'/draft')->assertNotFound();
        $this->as('cq')->postJson('/api/v1/doc-flows', ['name' => 'Não permitido', 'area' => 'Compras'])->assertForbidden();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/doc-flows')->assertUnauthorized();
    }

    public function test_catalog_update_archive_pin_and_delete_use_docflow_audit_and_confirmation(): void
    {
        $this->createDoc();
        $events = DefinitionVersionEvent::count();
        $this->as('designer')->patchJson(self::BASE, ['name' => 'Compra de materiais', 'area' => 'Outros', 'summary' => 'Resumo novo', 'icon' => 'file-text'])
            ->assertOk()->assertJsonPath('flow.name', 'Compra de materiais')->assertJsonPath('flow.area', 'Outros');
        $this->assertSame($events, DefinitionVersionEvent::count(), 'dados do cartão não entram no histórico do rascunho');
        $this->assertSame(1, AuditEvent::where('action', 'docflow.updated')->count());
        $this->as('designer')->putJson(self::BASE.'/pin')->assertNoContent();
        $this->as('designer')->getJson(self::BASE)->assertJsonPath('flow.pinned', true);
        $this->as('designer')->deleteJson(self::BASE.'/pin')->assertNoContent();

        $archived = $this->as('admin')->postJson(self::BASE.'/archive')->assertOk();
        $this->assertNotNull($archived->json('flow.archivedAt'));
        $this->as('admin')->getJson('/api/v1/doc-flows')->assertOk()->assertJsonCount(0, 'data');
        $this->as('admin')->getJson('/api/v1/doc-flows?archived=1')->assertOk()->assertJsonCount(1, 'data');
        $this->as('admin')->postJson(self::BASE.'/unarchive')->assertOk()->assertJsonPath('flow.archivedAt', null);

        $this->as('designer')->deleteJson(self::BASE)->assertStatus(422);
        $this->as('designer')->deleteJson(self::BASE.'?confirm='.self::KEY)->assertNoContent();
        $this->assertDatabaseMissing('process_catalog', ['key' => self::KEY]);
        $this->assertSame(0, FlowDocProfile::count());
        $this->assertSame(0, FlowDocElement::count());
        $this->assertSame(1, AuditEvent::where('action', 'docflow.deleted')->count());
    }

    public function test_save_requires_edit_and_current_base_version_then_synchronizes_descriptions(): void
    {
        $this->createDoc();
        $xml = $this->process(<<<'XML'
<bpmn:laneSet id="lanes"><bpmn:lane id="lane1" name="Compras"><bpmn:flowNodeRef>t1</bpmn:flowNodeRef></bpmn:lane></bpmn:laneSet>
<bpmn:userTask id="t1" name="Registrar pedido" />
<bpmn:userTask id="t2" name="Aprovar pedido" />
XML);
        $this->as('designer')->patchJson(self::BASE.'/draft', ['baseDraftVersion' => 1, 'xml' => $xml])
            ->assertStatus(423)->assertJsonPath('code', 'edit_lock_required');
        $this->takeDoc();
        $this->as('designer')->getJson(self::BASE)
            ->assertJsonPath('flow.editing.user.id', $this->dev('designer')->id)
            ->assertJsonPath('flow.editing.mine', true);
        $this->saveDoc([
            'xml' => $xml,
            'profile' => ['objective' => 'Comprar com alçada.', 'scope' => 'Da necessidade ao recebimento.', 'tags' => ['compras']],
            'elements' => [
                't1' => ['description' => 'Registra a necessidade no ERP.'],
                't2' => ['description' => 'Confere a alçada.', 'responsible' => 'Gerente financeiro'],
            ],
        ])->assertOk()->assertJsonPath('draftVersion', 2)->assertJsonPath('xmlChanged', true)
            ->assertJsonPath('validation.blockers', [])
            ->assertJsonPath('inheritedResponsible.t1.laneName', 'Compras');

        $draft = $this->as('designer')->getJson(self::BASE.'/draft')->assertOk()->json();
        $this->assertSame('Registra a necessidade no ERP.', $draft['elements']['t1']['description']);
        $this->assertSame('Gerente financeiro', $draft['elements']['t2']['responsible']);
        $this->assertStringContainsString('<bpmn:documentation>Registra a necessidade no ERP.</bpmn:documentation>', $draft['xml']);
        $this->assertArrayNotHasKey('responsible', $draft['elements']['t1']);
        $this->assertContains('doc_diagram_saved', DefinitionVersionEvent::pluck('kind'));
        $this->assertContains('doc_profile_saved', DefinitionVersionEvent::pluck('kind'));
        $this->assertSame(2, DefinitionVersionEvent::where('kind', 'doc_element_saved')->count());

        $this->as('designer')->patchJson(self::BASE.'/draft', ['baseDraftVersion' => 1, 'profile' => ['objective' => 'Velho']])
            ->assertStatus(409)->assertJsonPath('code', 'draft_changed');
        $this->saveDoc(['profile' => ['objective' => 'Comprar com alçada e critério.']])
            ->assertOk()->assertJsonPath('xmlChanged', false)->assertJsonPath('draftVersion', 3);
    }

    public function test_plain_text_limits_and_invalid_references_are_rejected(): void
    {
        $this->createDoc();
        $this->takeDoc();
        $this->saveDoc(['profile' => ['objective' => '<b>Objetivo</b>']])->assertStatus(422)->assertJsonPath('code', 'html_not_allowed');
        $this->saveDoc(['profile' => ['objective' => str_repeat('a', 601)]])->assertStatus(422);
        $this->saveDoc(['profile' => ['involvedAreas' => ['Área que não existe']]])->assertStatus(422);
        $this->saveDoc(['profile' => ['executableKey' => self::KEY]])->assertStatus(422);
        $this->saveDoc(['elements' => ['unknown' => ['description' => 'Não existe']]])->assertStatus(422);
        $this->as('designer')->patchJson(self::BASE, ['summary' => '<img src=x>'])->assertStatus(422)->assertJsonPath('code', 'html_not_allowed');
    }

    public function test_unsafe_or_malformed_xml_is_rejected_without_changing_the_draft(): void
    {
        $this->createDoc();
        $this->takeDoc();
        $cases = [
            '<!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><bpmn:definitions xmlns:bpmn="http://www.omg.org/spec/BPMN/20100524/MODEL" />',
            $this->process('<bpmn:userTask id="same" /><bpmn:userTask id="same" />'),
            $this->process('<bpmn:userTask id="t1"><bpmn:extensionElements><x:executionListener xmlns:x="urn:test" /></bpmn:extensionElements></bpmn:userTask>'),
            $this->process('<bpmn:scriptTask id="t1"><bpmn:script>alert(1)</bpmn:script></bpmn:scriptTask>'),
            '<not-xml',
        ];
        foreach ($cases as $xml) {
            $this->saveDoc(['xml' => $xml])->assertStatus(422)->assertJsonPath('code', 'invalid_bpmn');
        }
        $this->saveDoc(['xml' => str_replace('<bpmn:process', '<bpmn:process'.str_repeat(' ', FlowDocXml::MAX_BYTES + 1), $this->process(''))])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_bpmn');
        $this->assertStringContainsString('Process_1', ProcessCatalog::where('key', self::KEY)->firstOrFail()->draftVersion()->bpmn_xml);
        $this->assertSame(0, FlowDocElement::count());
    }

    public function test_xml_accepts_multiple_pools_and_every_documentable_bpmn_type(): void
    {
        $this->createDoc();
        $this->takeDoc();
        $nodes = [];
        $i = 0;
        foreach (array_keys(FlowDocXml::KINDS) as $type) {
            $i++;
            $attrs = $type === 'sequenceFlow' || $type === 'messageFlow' ? ' sourceRef="a" targetRef="b"' : '';
            $nodes[] = '<bpmn:'.$type.' id="e'.$i.'" name="Elemento '.$i.'"'.$attrs.' />';
        }
        $xml = $this->xml('<bpmn:collaboration id="Collab"><bpmn:participant id="pool1" processRef="Process_1" /><bpmn:participant id="pool2" processRef="Process_2" /></bpmn:collaboration>'
            .'<bpmn:process id="Process_1" isExecutable="false">'.implode('', $nodes).'</bpmn:process><bpmn:process id="Process_2" isExecutable="false" />');

        $this->saveDoc(['xml' => $xml])->assertOk()->assertJsonPath('xmlChanged', false);
        $this->assertSame(count(FlowDocXml::KINDS) + 2, count(FlowDocXml::elements(FlowDocXml::load($xml))));
    }

    public function test_validation_separates_blockers_and_warnings_and_inherits_lane_responsible(): void
    {
        $this->createDoc(['ownerId' => null]);
        $this->takeDoc();
        $xml = $this->process(<<<'XML'
<bpmn:laneSet id="lanes"><bpmn:lane id="lane1" name="Compras"><bpmn:flowNodeRef>t1</bpmn:flowNodeRef></bpmn:lane></bpmn:laneSet>
<bpmn:userTask id="t1" name="Registrar" />
<bpmn:userTask id="t2" name="Aprovar" />
<bpmn:exclusiveGateway id="gw" name="Aprova?" />
<bpmn:sequenceFlow id="f1" sourceRef="gw" targetRef="t1" />
<bpmn:sequenceFlow id="f2" sourceRef="gw" targetRef="t2" />
<bpmn:startEvent id="start" />
XML);
        $this->saveDoc(['xml' => $xml])->assertOk();
        $validation = $this->as('auditor')->getJson(self::BASE.'/validation')->assertOk()->json();
        $blockers = collect($validation['blockers']);
        $warnings = collect($validation['warnings']);
        foreach (['objective_missing', 'scope_missing', 'owner_missing'] as $code) {
            $this->assertTrue($blockers->contains('code', $code), $code);
        }
        $this->assertSame(2, $blockers->where('code', 'activity_description_missing')->count());
        $this->assertSame(['t2'], $blockers->where('code', 'activity_responsible_missing')->pluck('elementId')->all());
        $this->assertFalse($blockers->contains('code', 'element_unnamed'));
        $this->assertTrue($warnings->contains('code', 'gateway_criterion_missing'));
        $this->assertSame(2, $warnings->where('code', 'gateway_exit_unlabeled')->count());
        $this->assertTrue($warnings->contains('code', 'node_unlinked'));
    }

    public function test_removed_element_becomes_orphan_and_only_explicit_discard_removes_it(): void
    {
        $this->createDoc();
        $this->takeDoc();
        $xml = $this->process('<bpmn:userTask id="t1" name="Antiga"><bpmn:documentation>Texto guardado</bpmn:documentation></bpmn:userTask>');
        $this->saveDoc(['xml' => $xml, 'elements' => ['t1' => ['responsible' => 'Compras']]])->assertOk();
        $this->saveDoc(['xml' => $this->process('')])->assertOk();
        $draft = $this->as('designer')->getJson(self::BASE.'/draft')->assertOk()->json();
        $this->assertSame('t1', $draft['orphans'][0]['elementId']);
        $this->assertSame('Texto guardado', $draft['orphans'][0]['element']['description']);
        $this->assertTrue(collect($draft['validation']['warnings'])->contains('code', 'doc_orphan'));

        $kept = $this->saveDoc(['elements' => ['t1' => null]])->assertStatus(422)->assertJsonPath('code', 'orphan_kept_until_revision');
        $this->assertStringContainsString('use Descartar em Documentação de elementos removidos', (string) $kept->json('detail'));
        $this->assertStringNotContainsString('órfã', (string) $kept->json('detail'));
        $this->as('designer')->deleteJson(self::BASE.'/orphans/t1')->assertNoContent();
        $this->as('designer')->getJson(self::BASE.'/draft')->assertOk()->assertJsonCount(0, 'orphans');
        $this->assertSame(1, AuditEvent::where('action', 'docflow.saved')->where('data->orphanDiscarded', 't1')->count());
    }

    public function test_history_undo_redo_and_restore_cover_profile_elements_and_removed_descriptions(): void
    {
        $this->createDoc();
        $this->takeDoc();
        $xml = $this->process('<bpmn:userTask id="t1" name="Registrar"><bpmn:documentation>Descrição original</bpmn:documentation></bpmn:userTask>');
        $this->saveDoc(['xml' => $xml, 'profile' => ['objective' => 'Antes'], 'elements' => ['t1' => ['responsible' => 'Compras']]])->assertOk();
        $point = $this->event('doc_profile_saved');
        $this->assertSame(['diagram', 'doc', 'elems'], array_keys($this->as('designer')->getJson(self::BASE.'/history/undo-state')->json()));
        $this->saveDoc(['profile' => ['objective' => 'Depois']])->assertOk();
        $profileEvent = $this->event('doc_profile_saved');
        $detail = $this->as('designer')->getJson(self::BASE.'/history/'.$profileEvent->id)->assertOk()->json('changes');
        $objective = collect($detail)->firstWhere('label', 'Objetivo do processo');
        $this->assertSame('Antes', $objective['before']);
        $this->assertSame('Depois', $objective['after']);

        $this->as('designer')->postJson(self::BASE.'/history/'.$profileEvent->id.'/undo')->assertOk()->assertJsonPath('event.kind', 'undo');
        $this->as('designer')->getJson(self::BASE.'/draft')->assertJsonPath('profile.objective', 'Antes');
        $undo = DefinitionVersionEvent::where('kind', 'undo')->orderByDesc('seq')->firstOrFail();
        $this->as('designer')->postJson(self::BASE.'/history/'.$undo->id.'/undo')->assertOk()->assertJsonPath('event.kind', 'redo');
        $this->as('designer')->getJson(self::BASE.'/draft')->assertJsonPath('profile.objective', 'Depois');

        $this->saveDoc(['xml' => $this->process('')])->assertOk();
        $this->as('designer')->getJson(self::BASE.'/draft')->assertJsonCount(1, 'orphans');
        $diagramEvent = $this->event('doc_diagram_saved');
        $this->as('designer')->postJson(self::BASE.'/history/'.$diagramEvent->id.'/undo')->assertOk();
        $draft = $this->as('designer')->getJson(self::BASE.'/draft')->assertOk()->json();
        $this->assertSame('Descrição original', $draft['elements']['t1']['description']);
        $this->assertSame('Compras', $draft['elements']['t1']['responsible']);
        $this->assertCount(0, $draft['orphans']);

        $this->saveDoc(['profile' => ['objective' => 'Mais uma']])->assertOk();
        $this->as('designer')->postJson(self::BASE.'/history/'.$point->id.'/restore')->assertOk()->assertJsonPath('event.kind', 'restore');
        $draft = $this->as('designer')->getJson(self::BASE.'/draft')->assertOk()->json();
        $this->assertSame('Antes', $draft['profile']['objective']);
        $this->assertSame('Descrição original', $draft['elements']['t1']['description']);
    }

    public function test_consecutive_saves_of_the_same_document_part_merge_for_ten_minutes(): void
    {
        config(['bpm.drafts.form_merge_minutes' => 10]);
        $this->createDoc();
        $this->takeDoc();
        $this->saveDoc(['profile' => ['objective' => 'Primeiro']])->assertOk();
        $this->saveDoc(['profile' => ['objective' => 'Segundo']])->assertOk();
        $this->saveDoc(['profile' => ['objective' => 'Terceiro']])->assertOk();

        $this->assertSame(1, DefinitionVersionEvent::where('kind', 'doc_profile_saved')->count());
        $event = $this->event('doc_profile_saved');
        $this->assertArrayNotHasKey('objective', $event->before['flowdoc']);
        $this->assertSame('Terceiro', $event->after['flowdoc']['objective']);
        $this->as('designer')->postJson(self::BASE.'/history/'.$event->id.'/undo')->assertOk();
        $this->as('designer')->getJson(self::BASE.'/draft')->assertJsonPath('profile.objective', '');
    }

    public function test_execution_publication_test_package_and_instance_are_refused_for_documents(): void
    {
        $this->createDoc();
        $catalog = ProcessCatalog::where('key', self::KEY)->firstOrFail();
        $version = $catalog->draftVersion();
        $user = $this->dev('designer');
        $calls = [
            fn () => app(PublishService::class)->publish($version, $user),
            fn () => app(DraftTestService::class)->create($version, $user),
            fn () => app(PackageExporter::class)->export($version, $user),
            fn () => app(InstanceService::class)->start($user, self::KEY, []),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('Documento chegou a uma operação de fluxo executável.');
            } catch (ApiProblem $problem) {
                $this->assertSame('flow_is_documentation', $problem->problemCode);
            }
        }
        $this->assertSame(0, EngineCommand::count());
        $this->assertSame(0, ProcessInstance::count());
        $this->as('designer')->getJson('/api/v1/flows/'.self::KEY.'/start-form')->assertNotFound();
    }

    public function test_catalog_areas_count_and_move_documents_with_the_same_transaction(): void
    {
        $this->createDoc();
        $areas = app(CatalogAreas::class);
        $state = $areas->state('Compras');
        $this->assertSame(1, $state['counts']['total']);
        $this->assertSame(1, $state['counts']['documents']);
        $this->assertSame(0, $state['counts']['published']);
        $this->assertSame(0, $state['counts']['building']);

        $result = $areas->change('Compras', ['name' => 'Documentação', 'snapshot' => $state['snapshot']], $this->dev('admin'), false);
        $this->assertSame(1, $result['moved']);
        $this->assertSame('Documentação', ProcessCatalog::where('key', self::KEY)->value('category'));
        $this->assertSame(ProcessDefinitionVersion::STATUS_DRAFT, ProcessCatalog::where('key', self::KEY)->firstOrFail()->draftVersion()->status);
    }

    public function test_rollback_never_deletes_documents_or_turns_them_into_executable_flows(): void
    {
        $this->createDoc();
        $migration = require database_path('migrations/2026_12_18_000100_add_kind_to_process_catalog.php');
        $this->expectException(\RuntimeException::class);
        try {
            $migration->down();
        } finally {
            $this->assertSame(ProcessCatalog::KIND_DOCUMENTATION, ProcessCatalog::where('key', self::KEY)->value('kind'));
        }
    }

    public function test_less_than_sign_is_plain_text_but_markup_is_still_refused(): void
    {
        $this->createDoc();
        $this->takeDoc();
        foreach (['Valor < R$ 10 mil', 'Prazo < D+2', 'Quantidade <= 5', '1 < 2'] as $text) {
            $this->saveDoc(['profile' => ['objective' => $text]])->assertOk();
        }
        foreach (['<b>negrito</b>', '<script>alert(1)</script>', 'texto com <br/>', '<!-- x -->'] as $text) {
            $this->saveDoc(['profile' => ['objective' => $text]])->assertStatus(422)->assertJsonPath('code', 'html_not_allowed');
        }
        $this->as('designer')->patchJson(self::BASE, ['summary' => 'Prazo < D+2'])->assertOk();
        $this->as('designer')->patchJson(self::BASE, ['summary' => 'texto com <br/>'])->assertStatus(422)->assertJsonPath('code', 'html_not_allowed');
    }

    public function test_a_stale_draft_version_reuses_the_executable_editor_wording(): void
    {
        $this->createDoc();
        $this->takeDoc();
        $stale = ProcessCatalog::where('key', self::KEY)->firstOrFail()->draftVersion()->lock_version + 1;
        $response = $this->as('designer')->patchJson(self::BASE.'/draft', ['profile' => ['objective' => 'Algo'], 'baseDraftVersion' => $stale])
            ->assertStatus(409)->assertJsonPath('code', 'draft_changed');
        $this->assertStringContainsString('O rascunho foi alterado por outra pessoa. Recarregue para ver a versão atual.', (string) $response->json('detail'));
    }

    public function test_validation_findings_carry_the_type_label_and_the_link_name(): void
    {
        $this->createDoc();
        $this->takeDoc();
        $xml = $this->process(<<<'XML'
<bpmn:startEvent id="start" />
<bpmn:exclusiveGateway id="gw" name="Aprova?" />
<bpmn:userTask id="t1" name="Registrar" />
<bpmn:userTask id="t2" />
<bpmn:sequenceFlow id="f0" sourceRef="start" targetRef="gw" />
<bpmn:sequenceFlow id="f1" sourceRef="gw" targetRef="t1" />
<bpmn:sequenceFlow id="f2" sourceRef="gw" targetRef="t2" />
XML);
        $this->saveDoc(['xml' => $xml])->assertOk();
        $warnings = collect($this->as('auditor')->getJson(self::BASE.'/validation')->assertOk()->json('warnings'));
        $unnamedStart = $warnings->where('code', 'element_unnamed')->firstWhere('elementId', 'start');
        $this->assertNull($unnamedStart['elementName']);
        $this->assertSame('Evento de início', $unnamedStart['elementTypeLabel']);
        $exits = $warnings->where('code', 'gateway_exit_unlabeled')->pluck('elementName', 'elementId');
        $this->assertSame('Aprova? → Registrar', $exits['f1']);
        $this->assertSame('Aprova? → Tarefa de usuário', $exits['f2']);
        $this->assertSame('Fluxo de sequência', $warnings->firstWhere('elementId', 'f1')['elementTypeLabel']);
    }

    public function test_history_describes_links_and_event_types_with_the_screen_wording(): void
    {
        $this->createDoc();
        $this->takeDoc();
        $xml = $this->process(<<<'XML'
<bpmn:userTask id="t1" name="Registrar" />
<bpmn:userTask id="t2" name="Aprovar" />
<bpmn:intermediateCatchEvent id="wait" />
<bpmn:intermediateThrowEvent id="fire" />
<bpmn:sequenceFlow id="f1" sourceRef="t1" targetRef="t2" />
XML);
        $this->saveDoc(['xml' => $xml])->assertOk();
        $added = $this->event('doc_diagram_saved');
        $this->assertSame('Alterou o diagrama: adicionou 4 elementos, criou 1 ligação.', $added->summary);
        $changes = collect($this->as('designer')->getJson(self::BASE.'/history/'.$added->id)->assertOk()->json('changes'));
        $this->assertSame('Registrar → Aprovar', $changes->firstWhere('label', 'Ligação adicionada')['after']);
        $afters = $changes->where('label', 'Elemento adicionado')->pluck('after')->all();
        $this->assertContains('Evento intermediário (captura)', $afters);
        $this->assertContains('Evento intermediário (disparo)', $afters);

        $this->travel(11)->minutes();
        $this->takeDoc();
        $this->saveDoc(['xml' => $this->process('<bpmn:userTask id="t1" name="Registrar" /><bpmn:userTask id="t2" name="Aprovar" /><bpmn:intermediateCatchEvent id="wait" /><bpmn:intermediateThrowEvent id="fire" />')])->assertOk();
        $removed = $this->event('doc_diagram_saved');
        $this->assertNotSame($added->id, $removed->id);
        $this->assertSame('Alterou o diagrama: removeu 1 ligação.', $removed->summary);
        $detail = collect($this->as('designer')->getJson(self::BASE.'/history/'.$removed->id)->assertOk()->json('changes'))->firstWhere('label', 'Ligação removida');
        $this->assertSame('Registrar → Aprovar', $detail['before']);
        $this->assertNull($detail['after']);
    }

    public function test_field_labels_match_the_form_and_history_lines_have_no_where_suffix(): void
    {
        $this->assertSame('Documentos e links', FlowDocLabels::field('related', false));
        $this->assertSame('Sistema ou local de guarda', FlowDocLabels::field('storage', true));
        $this->assertSame('Contém dado pessoal (LGPD)', FlowDocLabels::field('personalData', true));
        $this->createDoc();
        $this->takeDoc();
        $this->saveDoc(['profile' => ['nextReviewOn' => '2027-01-10']])->assertOk();
        $event = $this->event('doc_profile_saved');
        $labels = collect($this->as('designer')->getJson(self::BASE.'/history/'.$event->id)->assertOk()->json('changes'))->pluck('label')->all();
        $this->assertContains('Próxima revisão em', $labels);
        $this->assertNotContains('Próxima revisão em do fluxo', $labels);
    }

    public function test_refusal_texts_are_in_plain_portuguese_and_html_is_detected_without_the_phrase(): void
    {
        $this->createDoc();
        $this->takeDoc();
        $html = $this->saveDoc(['profile' => ['objective' => '<b>Objetivo</b>']])->assertStatus(422)->assertJsonPath('code', 'html_not_allowed')->assertJsonPath('title', 'Texto não aceito');
        $this->assertSame('Use só texto simples: remova os trechos entre < e > (como <b> ou <div>).', $html->json('detail'));
        $this->assertSame('Objetivo do processo: aceita só texto simples. Remova os trechos entre < e > (como <b> ou <div>).', $html->json('errors')['profile.objective'][0]);
        $summary = $this->as('designer')->patchJson(self::BASE, ['summary' => '<img src=x>'])->assertStatus(422)->assertJsonPath('code', 'html_not_allowed');
        $this->assertSame(FlowDocFields::HTML_DETAIL, $summary->json('errors')['summary'][0]);

        $this->assertSame('Objetivo do processo: use no máximo 600 caracteres.', $this->saveDoc(['profile' => ['objective' => str_repeat('a', 601)]])->assertStatus(422)->json('errors')['profile.objective'][0]);
        $this->assertSame('Próxima revisão em: informe uma data válida.', $this->saveDoc(['profile' => ['nextReviewOn' => 'amanhã']])->assertStatus(422)->json('errors')['profile.nextReviewOn'][0]);
        $this->assertStringEndsWith('Escolha uma das áreas da lista.', (string) $this->saveDoc(['profile' => ['involvedAreas' => ['Área que não existe']]])->assertStatus(422)->json('errors')['profile.involvedAreas'][0]);
        $format = 'Não foi possível ler este campo. Recarregue a página e tente de novo.';
        $this->assertSame($format, $this->saveDoc(['profile' => ['campoInexistente' => 'x']])->assertStatus(422)->json('errors')['profile.campoInexistente'][0]);
        $this->assertSame('Objetivo do processo: '.lcfirst($format), $this->saveDoc(['profile' => ['objective' => ['x']]])->assertStatus(422)->json('errors')['profile.objective'][0]);
        $this->assertSame($format, $this->saveDoc(['xml' => $this->process('<bpmn:userTask id="t1" name="A" />'), 'elements' => ['t1' => 'texto']])->assertStatus(422)->json('errors')['elements.t1'][0]);
        $this->assertSame('Este elemento não está mais no diagrama. Recarregue a página para ver o rascunho atual.', $this->saveDoc(['elements' => ['nao_existe' => ['description' => 'x']]])->assertStatus(422)->json('errors')['elements.nao_existe'][0]);

        $this->assertStringEndsWith('Escolha outra chave.', (string) $this->as('designer')->postJson('/api/v1/doc-flows', ['name' => 'Outro documento', 'key' => self::KEY, 'area' => 'Compras'])->assertStatus(409)->json('detail'));

        $large = $this->saveDoc(['xml' => '<?xml version="1.0"?><a>'.str_repeat('x', 2 * 1024 * 1024).'</a>'])->assertStatus(422);
        $this->assertStringContainsString('Divida o processo em mais de um documento.', (string) json_encode($large->json(), JSON_UNESCAPED_UNICODE));
        $malformed = $this->saveDoc(['xml' => '<bpmn:definitions'])->assertStatus(422);
        $this->assertStringContainsString('Recarregue a página e tente de novo.', (string) json_encode($malformed->json(), JSON_UNESCAPED_UNICODE));
    }
}
