<?php

namespace Tests\Feature;

use App\FlowDoc\FlowDocRevisionService;
use App\Models\AuditEvent;
use App\Models\DefinitionVersionEvent;
use App\Models\FlowDocElement;
use App\Models\FlowDocRevision;
use App\Models\NotificationMessage;
use App\Models\ProcessCatalog;
use App\Models\UserNotification;
use App\Support\ApiProblem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class FlowDocRevisionsAndAccessTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'solicitacao_de_compra';

    private const BASE = '/api/v1/doc-flows/solicitacao_de_compra';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        config(['bpm.drafts.form_merge_minutes' => 0]);
        Mail::fake();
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

        return $this->as($user)->postJson('/api/v1/doc-flows', $body)->assertCreated()->json('flow.key');
    }

    private function takeDoc(string $key = self::KEY, string $user = 'designer', string $session = self::EDIT_SESSION): void
    {
        $this->as($user)->withHeader('X-Edit-Session', $session)
            ->postJson("/api/v1/doc-flows/$key/edit-lock", ['sessionId' => $session])
            ->assertOk();
    }

    private function releaseDoc(string $key = self::KEY, string $user = 'designer', string $session = self::EDIT_SESSION): void
    {
        $this->as($user)->withHeader('X-Edit-Session', $session)
            ->postJson("/api/v1/doc-flows/$key/edit-lock/release", ['sessionId' => $session])
            ->assertNoContent();
    }

    private function saveDoc(array $patch, string $key = self::KEY, string $user = 'designer', string $session = self::EDIT_SESSION)
    {
        $version = ProcessCatalog::where('key', $key)->firstOrFail()->draftVersion();

        return $this->as($user)->withHeader('X-Edit-Session', $session)
            ->patchJson("/api/v1/doc-flows/$key/draft", $patch + ['baseDraftVersion' => $version->lock_version]);
    }

    private function xml(string $nodes, string $diagram = ''): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<bpmn:definitions xmlns:bpmn="http://www.omg.org/spec/BPMN/20100524/MODEL" xmlns:bpmndi="http://www.omg.org/spec/BPMN/20100524/DI" xmlns:dc="http://www.omg.org/spec/DD/20100524/DC" xmlns:di="http://www.omg.org/spec/DD/20100524/DI" id="Definitions_1" targetNamespace="http://btech.local/doc">
  <bpmn:process id="Process_1" isExecutable="false">$nodes</bpmn:process>
  <bpmndi:BPMNDiagram id="Diagram_1"><bpmndi:BPMNPlane id="Plane_1" bpmnElement="Process_1">$diagram</bpmndi:BPMNPlane></bpmndi:BPMNDiagram>
</bpmn:definitions>
XML;
    }

    private function populateValidDraft(string $key = self::KEY, string $user = 'designer', string $objective = 'Comprar com alçada.'): void
    {
        $this->takeDoc($key, $user);
        $xml = $this->xml(<<<'XML'
<bpmn:laneSet id="lanes"><bpmn:lane id="lane1" name="Compras"><bpmn:flowNodeRef>t1</bpmn:flowNodeRef><bpmn:flowNodeRef>t2</bpmn:flowNodeRef></bpmn:lane></bpmn:laneSet>
<bpmn:startEvent id="s1" name="Início" />
<bpmn:userTask id="t1" name="Registrar pedido" />
<bpmn:userTask id="t2" name="Aprovar pedido" />
<bpmn:endEvent id="e1" name="Fim" />
<bpmn:sequenceFlow id="f1" sourceRef="s1" targetRef="t1" />
<bpmn:sequenceFlow id="f2" sourceRef="t1" targetRef="t2" />
<bpmn:sequenceFlow id="f3" sourceRef="t2" targetRef="e1" />
XML, '<bpmndi:BPMNShape id="sh_t1" bpmnElement="t1"><dc:Bounds x="100" y="100" width="100" height="80" /></bpmndi:BPMNShape>');

        $this->saveDoc([
            'xml' => $xml,
            'profile' => [
                'objective' => $objective,
                'scope' => 'Da necessidade ao recebimento.',
            ],
            'elements' => [
                't1' => ['description' => 'Registra a necessidade no ERP.'],
                't2' => ['description' => 'Confere a alçada financeira.', 'responsible' => 'Gerente financeiro'],
            ],
        ], $key, $user)->assertOk();
    }

    public function test_close_revision_enforces_blockers_archived_lock_and_discards_orphans(): void
    {
        $this->createDoc();
        $reviewer = ['type' => 'user', 'id' => $this->dev('publisher')->id];

        // 1) Blockers impedem fechar revisão (422 revision_blockers com blockers e warnings)
        $blocked = $this->as('designer')->postJson(self::BASE.'/revisions', [
            'title' => 'Primeira revisão',
            'reviewer' => $reviewer,
        ])->assertStatus(422)->assertJsonPath('code', 'revision_blockers');
        $this->assertSame('Pendências para fechar a revisão', $blocked->json('title'));
        $this->assertNotEmpty($blocked->json('blockers'));
        $this->assertIsArray($blocked->json('warnings'));

        // Popula rascunho válido e cria uma documentação órfã para testar descarte ao fechar
        $this->populateValidDraft();
        $xmlWithExtra = $this->xml(<<<'XML'
<bpmn:laneSet id="lanes"><bpmn:lane id="lane1" name="Compras"><bpmn:flowNodeRef>t1</bpmn:flowNodeRef><bpmn:flowNodeRef>t2</bpmn:flowNodeRef><bpmn:flowNodeRef>t3</bpmn:flowNodeRef></bpmn:lane></bpmn:laneSet>
<bpmn:startEvent id="s1" name="Início" />
<bpmn:userTask id="t1" name="Registrar pedido" />
<bpmn:userTask id="t2" name="Aprovar pedido" />
<bpmn:userTask id="t3" name="Temporária" />
<bpmn:endEvent id="e1" name="Fim" />
<bpmn:sequenceFlow id="f1" sourceRef="s1" targetRef="t1" />
<bpmn:sequenceFlow id="f2" sourceRef="t1" targetRef="t2" />
<bpmn:sequenceFlow id="f3" sourceRef="t2" targetRef="e1" />
XML);
        $this->saveDoc(['xml' => $xmlWithExtra, 'elements' => ['t3' => ['description' => 'Será removida']]])->assertOk();
        // Remove t3 para virar órfã
        $this->populateValidDraft();
        $this->assertSame(1, FlowDocElement::whereNotNull('orphaned_at')->count());

        // 2) Outra pessoa/aba com a trava bloqueia POST /revisions com 423 draft_locked
        $this->as('publisher')->withHeader('X-Edit-Session', 'other-tab')
            ->postJson(self::BASE.'/revisions', ['title' => 'Bloqueada por trava', 'reviewer' => ['type' => 'user', 'id' => $this->dev('cq')->id]])
            ->assertStatus(423)
            ->assertJsonPath('code', 'draft_locked');

        // 3) Documento arquivado recusa nova revisão com 409 document_archived
        $this->as('admin')->postJson(self::BASE.'/archive')->assertOk();
        $this->as('designer')->postJson(self::BASE.'/revisions', ['title' => 'Arquivado', 'reviewer' => $reviewer])
            ->assertStatus(409)
            ->assertJsonPath('code', 'document_archived');
        $this->as('admin')->postJson(self::BASE.'/unarchive')->assertOk();

        // 4) Trava livre também permite fechar revisão
        $this->releaseDoc();
        $created = $this->as('designer')->postJson(self::BASE.'/revisions', [
            'title' => 'Revisão inicial',
            'reviewer' => $reviewer,
        ])->assertCreated();

        $created->assertJsonPath('revision.number', 1)
            ->assertJsonPath('revision.status', 'pending')
            ->assertJsonPath('revision.title', 'Revisão inicial')
            ->assertJsonPath('revision.reviewer.id', $this->dev('publisher')->id)
            ->assertJsonPath('flow.states', ['drafting', 'in_review'])
            ->assertJsonPath('flow.pending.number', 1);

        // Órfã foi descartada ao fechar a revisão e não entrou no retrato
        $this->assertSame(0, FlowDocElement::whereNotNull('orphaned_at')->count());
        $snapshot = $this->as('designer')->getJson(self::BASE.'/revisions/1')->assertOk()->json();
        $this->assertArrayNotHasKey('t3', $snapshot['elements']);

        // Hash determinístico
        $expectedHash = FlowDocRevisionService::canonicalHash($snapshot['xml'], $snapshot['profile'], $snapshot['elements']);
        $this->assertSame($expectedHash, $created->json('revision.hash'));

        // Segundo pedido aberto é recusado com 409 request_open
        $this->as('designer')->postJson(self::BASE.'/revisions', [
            'title' => 'Segunda enquanto pendente',
            'reviewer' => $reviewer,
        ])->assertStatus(409)->assertJsonPath('code', 'request_open');

        $this->assertSame(1, AuditEvent::where('action', 'docflow.revision.requested')->count());
    }

    public function test_author_cannot_choose_self_or_review_own_revision_even_as_admin(): void
    {
        $this->createDoc([], 'admin');
        $this->populateValidDraft(self::KEY, 'admin');

        // Autor não pode escolher a si mesmo como revisor
        $this->as('admin')->postJson(self::BASE.'/revisions', [
            'title' => 'Auto-revisão',
            'reviewer' => ['type' => 'user', 'id' => $this->dev('admin')->id],
        ])->assertStatus(422)->assertJsonPath('code', 'author_cannot_review');

        // Mesmo como admin, o autor não pode aprovar ou devolver a própria revisão
        $this->as('admin')->postJson(self::BASE.'/revisions', [
            'title' => 'Revisão do admin',
            'reviewer' => ['type' => 'user', 'id' => $this->dev('publisher')->id],
        ])->assertCreated();

        $this->as('admin')->postJson(self::BASE.'/revisions/1/approve', ['comment' => 'Auto'])
            ->assertStatus(403)->assertJsonPath('code', 'author_cannot_review');
        $this->as('admin')->postJson(self::BASE.'/revisions/1/return', ['comment' => 'Auto'])
            ->assertStatus(403)->assertJsonPath('code', 'author_cannot_review');

        // Em grupo revisor que contém o autor, o autor segue bloqueado mas outro membro aprova
        $this->as('admin')->postJson(self::BASE.'/revisions/1/withdraw')->assertOk();
        $admin = $this->dev('admin');
        $admin->forceFill(['groups' => ['CQ']])->save();

        $this->as('admin')->postJson(self::BASE.'/revisions', [
            'title' => 'Revisão para grupo CQ',
            'reviewer' => ['type' => 'group', 'id' => 'CQ'],
        ])->assertCreated();

        $this->as('admin')->postJson(self::BASE.'/revisions/2/approve')
            ->assertStatus(403)->assertJsonPath('code', 'author_cannot_review');
        $this->as('cq')->postJson(self::BASE.'/revisions/2/approve', ['comment' => 'Aprovado pelo CQ'])
            ->assertOk()->assertJsonPath('revision.status', 'current');
    }

    public function test_approve_promotes_current_supersedes_previous_enforces_immutability_and_blocks_delete(): void
    {
        $this->createDoc();
        $this->populateValidDraft();

        // Designa usuário comum (cq) como revisor: Opção B permite ver rascunho e aprovar
        $this->as('designer')->postJson(self::BASE.'/revisions', [
            'title' => 'Rev 1',
            'reviewer' => ['type' => 'user', 'id' => $this->dev('cq')->id],
        ])->assertCreated();

        $this->as('cq')->getJson(self::BASE.'/draft')->assertOk();
        $approved1 = $this->as('cq')->postJson(self::BASE.'/revisions/1/approve', ['comment' => 'Tudo certo.'])
            ->assertOk();
        $approved1->assertJsonPath('revision.status', 'current')
            ->assertJsonPath('revision.decision.comment', 'Tudo certo.')
            ->assertJsonPath('flow.current.number', 1)
            ->assertJsonPath('flow.draftChanged', false)
            ->assertJsonPath('flow.states', ['current']);

        // Revisão é imutável no modelo
        $rev1 = FlowDocRevision::where('number', 1)->firstOrFail();
        $this->expectException(ApiProblem::class);
        try {
            $rev1->forceFill(['title' => 'Adulterada'])->save();
        } finally {
            $this->assertSame('Rev 1', $rev1->fresh()->title);
        }
    }

    public function test_second_approval_supersedes_previous_and_delete_is_refused_after_approval(): void
    {
        $this->createDoc();
        $this->populateValidDraft();

        $this->as('designer')->postJson(self::BASE.'/revisions', [
            'title' => 'Rev 1',
            'reviewer' => ['type' => 'user', 'id' => $this->dev('cq')->id],
        ])->assertCreated();
        $this->as('cq')->postJson(self::BASE.'/revisions/1/approve')->assertOk();

        // Excluir após revisão aprovada é recusado com 409 has_approved_revision
        $this->as('admin')->deleteJson(self::BASE.'?confirm='.self::KEY)
            ->assertStatus(409)
            ->assertJsonPath('code', 'has_approved_revision');

        // Alterar rascunho acende draftChanged e o estado drafting
        $this->saveDoc(['profile' => ['objective' => 'Comprar com alçada atualizada.']])->assertOk();
        $this->as('designer')->getJson(self::BASE)
            ->assertJsonPath('flow.draftChanged', true)
            ->assertJsonPath('flow.states', ['current', 'drafting']);

        // Fecha Rev 2 para cq, mas publisher (fallback) aprova -> Rev 1 vira superseded
        $this->as('designer')->postJson(self::BASE.'/revisions', [
            'title' => 'Rev 2',
            'reviewer' => ['type' => 'user', 'id' => $this->dev('cq')->id],
        ])->assertCreated();
        $this->as('publisher')->postJson(self::BASE.'/revisions/2/approve')->assertOk()
            ->assertJsonPath('revision.status', 'current')
            ->assertJsonPath('flow.current.number', 2);

        $this->as('designer')->getJson(self::BASE.'/current')->assertOk()->assertJsonPath('revision.number', 2);
        $this->as('designer')->getJson(self::BASE.'/revisions/1')->assertOk()
            ->assertJsonPath('revision.status', 'superseded')
            ->assertJsonPath('revision.supersededBy', 2);
        $this->assertSame(2, AuditEvent::where('action', 'docflow.revision.approved')->count());
    }

    public function test_return_requires_plain_comment_and_withdraw_frees_next_revision(): void
    {
        $this->createDoc();
        $this->populateValidDraft();

        $this->as('designer')->postJson(self::BASE.'/revisions', [
            'title' => 'Rev 1',
            'reviewer' => ['type' => 'user', 'id' => $this->dev('cq')->id],
        ])->assertCreated();

        // Comentário obrigatório e texto simples na devolução
        $this->as('cq')->postJson(self::BASE.'/revisions/1/return', ['comment' => '   '])->assertStatus(422);
        $this->as('cq')->postJson(self::BASE.'/revisions/1/return', ['comment' => '<b>Ajustar</b>'])
            ->assertStatus(422)->assertJsonPath('code', 'html_not_allowed');

        // Quem não é revisor designado nem fallback não decide
        $this->as('auditor')->postJson(self::BASE.'/revisions/1/return', ['comment' => 'Sem permissão'])->assertForbidden();
        $this->as('sup')->postJson(self::BASE.'/revisions/1/approve')->assertNotFound();

        $returned = $this->as('cq')->postJson(self::BASE.'/revisions/1/return', [
            'comment' => 'Detalhar o critério de alçada acima de R$ 10 mil.',
        ])->assertOk();
        $returned->assertJsonPath('revision.status', 'returned');
        $this->as('designer')->getJson(self::BASE)->assertOk()
            ->assertJsonPath('flow.returned.number', 1)
            ->assertJsonPath('flow.returned.comment', 'Detalhar o critério de alçada acima de R$ 10 mil.')
            ->assertJsonPath('flow.states', ['drafting', 'returned']);
        $this->assertSame(1, AuditEvent::where('action', 'docflow.revision.returned')->count());

        // Novo envio cria Rev 2; só autor ou admin pode retirar
        $this->as('designer')->postJson(self::BASE.'/revisions', [
            'title' => 'Rev 2',
            'reviewer' => ['type' => 'user', 'id' => $this->dev('cq')->id],
        ])->assertCreated()->assertJsonPath('revision.number', 2);

        $this->as('publisher')->postJson(self::BASE.'/revisions/2/withdraw')->assertForbidden();
        $this->as('designer')->postJson(self::BASE.'/revisions/2/withdraw')->assertOk()
            ->assertJsonPath('revision.status', 'withdrawn')
            ->assertJsonPath('flow.pending', null);
        $this->assertSame(1, AuditEvent::where('action', 'docflow.revision.withdrawn')->count());

        // Próximo fechamento mantém numeração crescente (Rev 3)
        $this->as('designer')->postJson(self::BASE.'/revisions', [
            'title' => 'Rev 3',
            'reviewer' => ['type' => 'user', 'id' => $this->dev('cq')->id],
        ])->assertCreated()->assertJsonPath('revision.number', 3);
    }

    public function test_draft_from_revision_requires_edit_lock_restores_content_and_preserves_access(): void
    {
        $this->createDoc();
        $this->populateValidDraft(self::KEY, 'designer', 'Objetivo da Rev 1.');

        // Configura acesso customizado antes de restaurar
        $this->as('designer')->putJson(self::BASE.'/access', [
            'editors' => [$this->dev('designer')->id],
            'reviewers' => [['type' => 'group', 'id' => 'CQ']],
            'readers' => ['groupIds' => ['CQ']],
        ])->assertOk();

        $this->as('designer')->postJson(self::BASE.'/revisions', [
            'title' => 'Rev 1',
            'reviewer' => ['type' => 'group', 'id' => 'CQ'],
        ])->assertCreated();
        $this->as('cq')->postJson(self::BASE.'/revisions/1/approve')->assertOk();

        // Altera o rascunho após a Rev 1
        $this->saveDoc(['profile' => ['objective' => 'Objetivo alterado depois.']])->assertOk();
        $this->releaseDoc();

        // Sem trava exclusiva, POST /revisions/{n}/draft recusa com 423 edit_lock_required
        $this->as('designer')->postJson(self::BASE.'/revisions/1/draft')
            ->assertStatus(423)
            ->assertJsonPath('code', 'edit_lock_required');

        // Com trava, restaura conteúdo da Rev 1 e preserva controle de acesso intacto
        $this->takeDoc();
        $this->as('designer')->postJson(self::BASE.'/revisions/1/draft')
            ->assertOk()
            ->assertJsonPath('profile.objective', 'Objetivo da Rev 1.');

        $access = $this->as('designer')->getJson(self::BASE.'/access')->assertOk()->json('access');
        $this->assertSame([$this->dev('designer')->id], array_column($access['editors'], 'id'));
        $this->assertSame('CQ', $access['reviewers'][0]['id']);
        $this->assertSame('CQ', $access['readers']['groups'][0]['id']);

        $this->assertTrue(DefinitionVersionEvent::where('kind', 'draft_from_revision')->exists());
        $this->assertSame(1, AuditEvent::where('action', 'docflow.revision.draft_restored')->count());
    }

    public function test_compare_covers_elements_removed_links_docs_and_layout_only(): void
    {
        $this->createDoc();
        $this->populateValidDraft();
        $this->as('designer')->postJson(self::BASE.'/revisions', [
            'title' => 'Rev 1',
            'reviewer' => ['type' => 'user', 'id' => $this->dev('publisher')->id],
        ])->assertCreated();
        $this->as('publisher')->postJson(self::BASE.'/revisions/1/approve')->assertOk();

        // 1) Mudança apenas de posição/geometria -> layoutOnly = true
        $movedXml = $this->xml(<<<'XML'
<bpmn:laneSet id="lanes"><bpmn:lane id="lane1" name="Compras"><bpmn:flowNodeRef>t1</bpmn:flowNodeRef><bpmn:flowNodeRef>t2</bpmn:flowNodeRef></bpmn:lane></bpmn:laneSet>
<bpmn:startEvent id="s1" name="Início" />
<bpmn:userTask id="t1" name="Registrar pedido"><bpmn:documentation>Registra a necessidade no ERP.</bpmn:documentation></bpmn:userTask>
<bpmn:userTask id="t2" name="Aprovar pedido"><bpmn:documentation>Confere a alçada financeira.</bpmn:documentation></bpmn:userTask>
<bpmn:endEvent id="e1" name="Fim" />
<bpmn:sequenceFlow id="f1" sourceRef="s1" targetRef="t1" />
<bpmn:sequenceFlow id="f2" sourceRef="t1" targetRef="t2" />
<bpmn:sequenceFlow id="f3" sourceRef="t2" targetRef="e1" />
XML, '<bpmndi:BPMNShape id="sh_t1" bpmnElement="t1"><dc:Bounds x="260" y="140" width="100" height="80" /></bpmndi:BPMNShape>');
        $this->saveDoc(['xml' => $movedXml])->assertOk();

        $layoutDiff = $this->as('designer')->getJson(self::BASE.'/compare?from=current&to=draft')->assertOk()->json();
        $this->assertTrue($layoutDiff['layoutOnly']);
        $this->assertSame([], $layoutDiff['elements']);
        $this->assertSame([], $layoutDiff['docs']);
        $this->assertNotEmpty($layoutDiff['from']['xml']);
        $this->assertNotEmpty($layoutDiff['to']['xml']);

        // 2) Mudanças estruturais (adicionado, renomeado, retyped, ligação adicionada e ligação removida como 'removed') + docs + data formatada
        $changedXml = $this->xml(<<<'XML'
<bpmn:laneSet id="lanes"><bpmn:lane id="lane1" name="Compras"><bpmn:flowNodeRef>t1</bpmn:flowNodeRef><bpmn:flowNodeRef>t2</bpmn:flowNodeRef><bpmn:flowNodeRef>t4</bpmn:flowNodeRef></bpmn:lane></bpmn:laneSet>
<bpmn:startEvent id="s1" name="Início" />
<bpmn:userTask id="t1" name="Cadastrar pedido" />
<bpmn:serviceTask id="t2" name="Aprovar pedido" />
<bpmn:userTask id="t4" name="Notificar fornecedor" />
<bpmn:endEvent id="e1" name="Fim" />
<bpmn:sequenceFlow id="f1" sourceRef="s1" targetRef="t1" />
<bpmn:sequenceFlow id="f3" sourceRef="t2" targetRef="e1" />
<bpmn:sequenceFlow id="f4" sourceRef="t1" targetRef="t4" />
XML);
        $this->saveDoc([
            'xml' => $changedXml,
            'profile' => ['objective' => 'Novo objetivo revisado.', 'nextReviewOn' => '2027-06-12'],
            'elements' => ['t1' => ['description' => 'Nova descrição do cadastro.']],
        ])->assertOk();

        $diff = $this->as('designer')->getJson(self::BASE.'/compare?from=1&to=draft')->assertOk()->json();
        $this->assertFalse($diff['layoutOnly']);
        $byId = collect($diff['elements'])->keyBy('elementId');
        $this->assertSame('renamed', $byId['t1']['change']);
        $this->assertSame('retyped', $byId['t2']['change']);
        $this->assertSame('added', $byId['t4']['change']);
        $this->assertSame('linked', $byId['f4']['change']);
        // Ligação removida entra em 'removed' com "Origem → Destino"
        $this->assertSame('removed', $byId['f2']['change']);
        $this->assertSame('Registrar pedido → Aprovar pedido', $byId['f2']['name']);

        $docs = collect($diff['docs']);
        $this->assertTrue($docs->contains(fn ($d) => $d['scope'] === 'flow' && $d['field'] === 'objective'));
        $this->assertSame('12/06/2027', $docs->firstWhere('field', 'nextReviewOn')['after']);
        $this->assertTrue($docs->contains(fn ($d) => $d['scope'] === 'element' && $d['elementId'] === 't1' && $d['field'] === 'description'));

        // Comparar mesmo lado ou token inválido -> 422 com texto amigável; leitor comum -> 403
        $this->as('designer')->getJson(self::BASE.'/compare?from=1&to=1')->assertStatus(422);
        $invalid = $this->as('designer')->getJson(self::BASE.'/compare?from=invalido&to=draft')->assertStatus(422);
        $this->assertSame('Informe a revisão vigente, o rascunho ou o número de uma revisão.', $invalid->json('errors.from.0'));
        $this->as('cq')->getJson(self::BASE.'/compare?from=current&to=draft')->assertForbidden();
    }

    public function test_access_control_option_b_owner_editors_reviewers_readers_and_directory_people(): void
    {
        // Cria documento com dono que NÃO é designer (ppcpm)
        $this->createDoc(['ownerId' => $this->dev('ppcpm')->id]);
        $this->populateValidDraft();

        // Dono não-designer acessa /directory/people, /draft e PUT /access; usuário comum não-dono não acessa /directory/people
        $this->as('ppcpm')->getJson('/api/v1/directory/people?q=Carla')->assertOk();
        $this->as('sup')->getJson('/api/v1/directory/people?q=Carla')->assertForbidden();
        $this->as('ppcpm')->getJson(self::BASE.'/draft')->assertOk();

        // Designer não-dono não pode alterar /access (403)
        $this->as('designer')->putJson(self::BASE.'/access', ['readers' => 'all'])->assertForbidden();

        // Usuário sem papel autor não pode entrar em editors (422) e readers inválido recusa com texto claro
        $this->as('ppcpm')->putJson(self::BASE.'/access', [
            'editors' => [$this->dev('cq')->id],
        ])->assertStatus(422);
        $badReaders = $this->as('ppcpm')->putJson(self::BASE.'/access', [
            'readers' => 'ninguem',
        ])->assertStatus(422);
        $this->assertSame('Informe se a leitura é aberta a todos ou escolha ao menos um grupo.', $badReaders->json('errors.readers.0'));

        // Dono restringe editors para apenas [designer] -> publisher (que é designer) perde edição, admin mantém
        $this->as('ppcpm')->putJson(self::BASE.'/access', [
            'editors' => [$this->dev('designer')->id],
            'reviewers' => [['type' => 'user', 'id' => $this->dev('publisher')->id]],
        ])->assertOk()->assertJsonPath('flow.permissions.canManageAccess', true);
        $this->assertSame(1, AuditEvent::where('action', 'docflow.access.changed')->count());

        $this->releaseDoc();
        $this->as('publisher')->patchJson(self::BASE, ['name' => 'Bloqueado'])->assertForbidden();
        $this->as('publisher')->postJson(self::BASE.'/edit-lock', ['sessionId' => 'pub-tab-01'])->assertForbidden();
        $this->as('publisher')->postJson(self::BASE.'/revisions', [
            'title' => 'Bloqueado',
            'reviewer' => ['type' => 'user', 'id' => $this->dev('cq')->id],
        ])->assertForbidden();

        // Admin e designer listado continuam podendo editar
        $this->as('admin')->patchJson(self::BASE, ['summary' => 'Atualizado pelo admin'])->assertOk();
        $this->as('designer')->postJson(self::BASE.'/revisions', [
            'title' => 'Rev 1 vigente',
            'reviewer' => ['type' => 'user', 'id' => $this->dev('publisher')->id],
        ])->assertCreated();
        $this->as('publisher')->postJson(self::BASE.'/revisions/1/approve')->assertOk();

        // Abre uma Rev 2 pendente para verificar que leitor comum só vê aprovadas
        $this->as('designer')->postJson(self::BASE.'/revisions', [
            'title' => 'Rev 2 pendente',
            'reviewer' => ['type' => 'user', 'id' => $this->dev('publisher')->id],
        ])->assertCreated();

        // 1) readers = 'all': cq e sup veem vigente, não veem rascunho nem pendente, não veem listas internas de /access
        $this->as('cq')->getJson('/api/v1/doc-flows')->assertOk()->assertJsonCount(1, 'data');
        $this->as('cq')->getJson(self::BASE.'/current')->assertOk()->assertJsonPath('revision.number', 1);
        $this->as('cq')->getJson(self::BASE.'/revisions')->assertOk()->assertJsonCount(1, 'data');
        $this->as('cq')->getJson(self::BASE.'/revisions/2')->assertNotFound();
        $this->as('cq')->getJson(self::BASE.'/draft')->assertForbidden();
        $this->as('cq')->getJson(self::BASE.'/access')->assertOk()
            ->assertJsonPath('access.editors', [])
            ->assertJsonPath('access.reviewers', [])
            ->assertJsonPath('access.readers', 'all');

        // 2) readers = { groupIds: ['CQ'] }: cq vê, sup recebe 404 e some do catálogo
        $this->as('ppcpm')->putJson(self::BASE.'/access', [
            'readers' => ['groupIds' => ['CQ']],
        ])->assertOk()->assertJsonPath('access.readers.groups.0.id', 'CQ');

        $this->as('cq')->getJson(self::BASE)->assertOk();
        $this->as('sup')->getJson(self::BASE)->assertNotFound();
        $this->as('sup')->getJson('/api/v1/doc-flows')->assertOk()->assertJsonCount(0, 'data');

        // Mudar área no catálogo nunca amplia nem restringe acesso
        $this->as('designer')->patchJson(self::BASE, ['area' => 'Outros'])->assertOk();
        $this->as('cq')->getJson(self::BASE)->assertOk();
        $this->as('sup')->getJson(self::BASE)->assertNotFound();

        // 3) readers = { groupIds: [] }: só quem vê o rascunho acessa
        $this->as('ppcpm')->putJson(self::BASE.'/access', [
            'readers' => ['groupIds' => []],
        ])->assertOk()->assertJsonPath('access.readers.groups', []);
        $this->as('cq')->getJson(self::BASE)->assertNotFound();
        $this->as('auditor')->getJson(self::BASE)->assertOk();
        $this->as('ppcpm')->getJson(self::BASE)->assertOk();
    }

    public function test_pdf_export_returns_text_pdf_and_enforces_revision_visibility(): void
    {
        $this->as('designer')->postJson('/api/v1/flows', ['name' => 'Fluxo executável de compra', 'category' => 'Compras'])->assertCreated();
        $detailKey = $this->createDoc(['name' => 'Documento detalhado de apoio', 'key' => 'doc_detalhe_apoio']);

        $this->createDoc();
        $this->takeDoc();
        $xml = $this->xml(<<<'XML'
<bpmn:laneSet id="lanes"><bpmn:lane id="lane1" name="Compras"><bpmn:flowNodeRef>t1</bpmn:flowNodeRef><bpmn:flowNodeRef>t2</bpmn:flowNodeRef></bpmn:lane></bpmn:laneSet>
<bpmn:startEvent id="s1" name="Início" />
<bpmn:userTask id="t1" name="Registrar pedido" />
<bpmn:userTask id="t2" name="Aprovar pedido" />
<bpmn:endEvent id="e1" />
<bpmn:sequenceFlow id="f1" sourceRef="s1" targetRef="t1" />
<bpmn:sequenceFlow id="f2" sourceRef="t1" targetRef="t2" />
<bpmn:sequenceFlow id="f3" sourceRef="t2" targetRef="e1" />
XML);
        $this->saveDoc([
            'xml' => $xml,
            'profile' => [
                'objective' => 'Comprar com alçada.',
                'scope' => 'Da necessidade ao recebimento.',
                'executableKey' => 'fluxo_executavel_de_compra',
                'nextReviewOn' => '2027-06-12',
            ],
            'elements' => [
                't1' => ['description' => 'Registra a necessidade no ERP.', 'detailKey' => $detailKey],
                't2' => ['description' => 'Confere a alçada financeira.', 'responsible' => 'Gerente financeiro'],
            ],
        ])->assertOk();

        // Verifica estrutura do PDF: título sem duplicação em elemento sem nome, data em d/m/Y e nomes amigáveis no catálogo
        $catalog = ProcessCatalog::where('key', self::KEY)->firstOrFail();
        $doc = app(FlowDocRevisionService::class)->buildPdf($catalog, $catalog->draftVersion(), 'draft', $this->dev('designer'));
        $headings = collect($doc->blocks)->where('type', 'heading')->pluck('text')->all();
        $this->assertContains('Evento de fim', $headings);
        $this->assertNotContains('Evento de fim (Evento de fim)', $headings);
        $kvPairs = collect($doc->blocks)->where('type', 'kv')->flatMap(fn (array $b) => $b['rows'])->all();
        $this->assertContains(['Próxima revisão em', '12/06/2027'], $kvPairs);
        $this->assertContains(['Fluxo executável correspondente', 'Fluxo executável de compra'], $kvPairs);
        $this->assertContains(['Documento detalhado', 'Documento detalhado de apoio'], $kvPairs);

        // Token inválido -> 422 com texto amigável; sem vigente, current -> 404; draft -> PDF válido
        $badPdf = $this->as('designer')->getJson(self::BASE.'/pdf?revision=invalido')->assertStatus(422);
        $this->assertSame('Informe a revisão vigente, o rascunho ou o número de uma revisão.', $badPdf->json('errors.revision.0'));
        $this->as('designer')->get(self::BASE.'/pdf')->assertNotFound();
        $draftPdf = $this->as('designer')->get(self::BASE.'/pdf?revision=draft')->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $draftPdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', $draftPdf->getContent());

        // Aprova Rev 1 e cria Rev 2 pendente
        $this->as('designer')->postJson(self::BASE.'/revisions', [
            'title' => 'Rev 1',
            'reviewer' => ['type' => 'user', 'id' => $this->dev('publisher')->id],
        ])->assertCreated();
        $this->as('publisher')->postJson(self::BASE.'/revisions/1/approve')->assertOk();
        $this->as('designer')->postJson(self::BASE.'/revisions', [
            'title' => 'Rev 2',
            'reviewer' => ['type' => 'user', 'id' => $this->dev('publisher')->id],
        ])->assertCreated();

        // Leitor comum exporta vigente e Rev 1, mas recebe 403 no draft e 404 na Rev 2 pendente
        $currentPdf = $this->as('cq')->get(self::BASE.'/pdf?revision=current')->assertOk();
        $this->assertStringStartsWith('%PDF-', $currentPdf->getContent());
        $rev1Pdf = $this->as('cq')->get(self::BASE.'/pdf?revision=1')->assertOk();
        $this->assertStringStartsWith('%PDF-', $rev1Pdf->getContent());
        $this->as('cq')->getJson(self::BASE.'/pdf?revision=draft')->assertForbidden();
        $this->as('cq')->getJson(self::BASE.'/pdf?revision=2')->assertNotFound();
    }

    public function test_notifications_bell_email_and_access_revocation_filtering(): void
    {
        $this->createDoc();
        $this->populateValidDraft();

        // Coloca designer também no grupo CQ para confirmar que o autor não recebe a própria solicitação
        $designer = $this->dev('designer');
        $designer->forceFill(['groups' => ['CQ']])->save();

        $this->as('designer')->postJson(self::BASE.'/revisions', [
            'title' => 'Revisão para o CQ',
            'reviewer' => ['type' => 'group', 'id' => 'CQ'],
        ])->assertCreated();

        // Sininho + outbox de e-mail para cq (e não para designer) usando aspas padrão (“...”)
        $cq = $this->dev('cq');
        $this->assertSame(1, UserNotification::where('user_id', $cq->id)->where('type', 'docflow_review_requested')->count());
        $this->assertSame(0, UserNotification::where('user_id', $designer->id)->where('type', 'docflow_review_requested')->count());
        $reqMail = NotificationMessage::where('event', 'docflow.review_requested')->where('recipient_address', $cq->email)->firstOrFail();
        $this->assertStringContainsString('(“Revisão para o CQ”) do documento “Solicitação de compra”', $reqMail->body);
        $this->assertStringNotContainsString('«', $reqMail->body);

        $bell = $this->as('cq')->getJson('/api/v1/me/notifications')->assertOk()->json('data');
        $this->assertCount(1, $bell);
        $this->assertSame('/doc-flows/'.self::KEY.'?tab=revisoes', $bell[0]['url']);

        // Devolve com comentário longo e verifica corte limpo no sino + e-mail sem guillemets
        $longComment = 'Ajustar o escopo da compra emergencial e detalhar os limites de aprovação. '.str_repeat('Detalhe adicional. ', 20);
        $this->as('cq')->postJson(self::BASE.'/revisions/1/return', [
            'comment' => $longComment,
        ])->assertOk();
        $decisionBell = UserNotification::where('user_id', $designer->id)->where('type', 'docflow_review_decided')->firstOrFail();
        $this->assertLessThanOrEqual(300, mb_strlen((string) $decisionBell->subtitle, 'UTF-8'));
        $this->assertStringEndsWith('…', (string) $decisionBell->subtitle);
        $decMail = NotificationMessage::where('event', 'docflow.review_decided')->where('recipient_address', $designer->email)->firstOrFail();
        $this->assertStringContainsString('(“Revisão para o CQ”) do documento “Solicitação de compra”', $decMail->body);
        $this->assertStringNotContainsString('«', $decMail->body);

        $this->drainNotifications();
        $this->assertSame(0, NotificationMessage::where('state', NotificationMessage::FAILED)->count());

        // Agora cq perdeu acesso ao documento (não há mais revisão pendente para CQ nem revisão vigente) -> sininho filtra
        $this->as('cq')->getJson('/api/v1/me/notifications')->assertOk()->assertJsonCount(0, 'data');
        $this->as('cq')->getJson('/api/v1/me/notifications/summary')->assertOk()->assertJsonPath('unreadCount', 0);
    }

    public function test_validation_messages_are_portuguese_for_doc_and_revision_routes(): void
    {
        // Nome curto na criação de documento -> PT-BR
        $shortDoc = $this->as('designer')->postJson('/api/v1/doc-flows', [
            'name' => 'ab',
            'area' => 'Compras',
        ])->assertStatus(422);
        $this->assertSame('O nome do documento precisa ter pelo menos 3 caracteres.', $shortDoc->json('errors.name.0'));

        $this->createDoc();
        $this->populateValidDraft();
        $reviewer = ['type' => 'user', 'id' => $this->dev('publisher')->id];

        // Título curto (2 chars e com espaços em volta) -> PT-BR
        $shortTitle = $this->as('designer')->postJson(self::BASE.'/revisions', [
            'title' => 'ab',
            'reviewer' => $reviewer,
        ])->assertStatus(422);
        $this->assertSame('O título da revisão precisa ter pelo menos 3 caracteres.', $shortTitle->json('errors.title.0'));

        $paddedShort = $this->as('designer')->postJson(self::BASE.'/revisions', [
            'title' => '  a  ',
            'reviewer' => $reviewer,
        ])->assertStatus(422);
        $this->assertSame('O título da revisão precisa ter pelo menos 3 caracteres.', $paddedShort->json('errors.title.0'));

        // Sem revisor -> PT-BR
        $missingReviewer = $this->as('designer')->postJson(self::BASE.'/revisions', [
            'title' => 'Rev válida',
        ])->assertStatus(422);
        $this->assertSame('Escolha quem vai revisar este documento.', $missingReviewer->json('errors.reviewer.0'));

        // Devolução com comentário vazio e mínimo de 1 caractere
        $this->as('designer')->postJson(self::BASE.'/revisions', [
            'title' => 'Rev 1',
            'reviewer' => $reviewer,
        ])->assertCreated();

        $emptyReturn = $this->as('publisher')->postJson(self::BASE.'/revisions/1/return', [
            'comment' => '',
        ])->assertStatus(422);
        $this->assertSame('Informe o comentário explicando o que precisa ser ajustado.', $emptyReturn->json('errors.comment.0'));

        // 1+ caractere não-vazio continua aceito conforme OpenAPI (minLength: 1)
        $this->as('publisher')->postJson(self::BASE.'/revisions/1/return', [
            'comment' => 'ab',
        ])->assertOk()->assertJsonPath('revision.status', 'returned');
    }
}
