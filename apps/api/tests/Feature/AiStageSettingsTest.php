<?php

namespace Tests\Feature;

use App\Ai\AiAgentService;
use App\Ai\AiContextBuilder;
use App\Ai\AiFieldSpec;
use App\Ai\AiProposalRejected;
use App\Ai\AiProposalValidator;
use App\Flow\FlowBlueprint;
use App\Flow\FlowGraph;
use App\Flow\FlowValidator;
use App\Flow\FormSchemaService;
use App\Flow\History\DraftSnapshot;
use App\Flow\StageService;
use App\Models\DefinitionVersionEvent;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Agente de BPM (B14): subprocesso (chamar fluxo), e-mail da etapa, devolução e aprovação por várias pessoas. */
class AiStageSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/definitions/solicitacao_de_compra/versions/1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $res = $this->as('designer')->postJson('/api/v1/flows', ['name' => 'Solicitação de compra', 'category' => 'Compras'])->assertCreated();
        $this->takeEdit($res->json('flow.key'), 1);
    }

    private function version(): ProcessDefinitionVersion
    {
        return ProcessCatalog::where('key', 'solicitacao_de_compra')->firstOrFail()->versions()->where('version', 1)->firstOrFail();
    }

    private function enable(): void
    {
        $body = ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-1'];
        $this->as('admin')->putJson('/api/v1/admin/settings/ai-agent', $body)->assertOk();
        $this->as('admin')->postJson('/api/v1/admin/settings/ai-agent/test')->assertOk();
        $this->as('admin')->putJson('/api/v1/admin/settings/ai-agent', ['enabled' => true] + $body)->assertOk();
        $this->as('designer')->postJson('/api/v1/me/ai-agent/consent')->assertNoContent();
    }

    /** @return array<string,mixed> */
    private function ask(string $prompt): array
    {
        $created = $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => $prompt])->assertStatus(202);
        app(AiAgentService::class)->process($created->json('id'));

        return $this->as('designer')->getJson(self::BASE.'/ai-agent/conversations/'.$created->json('id'))->assertOk()->json();
    }

    /** @param list<string> $selected */
    private function applyAll(array $conversation): void
    {
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations/'.$conversation['id'].'/apply', ['selectedItemIds' => array_column($conversation['proposal']['items'], 'id')])
            ->assertOk();
    }

    private function undoLast(): void
    {
        $event = DefinitionVersionEvent::where('kind', 'ai_applied')->latest('seq')->firstOrFail();
        $this->as('designer')->postJson(self::BASE.'/history/'.$event->id.'/undo')->assertOk();
    }

    private function firstTask(): ProcessStageVersion
    {
        return ProcessStageVersion::where('definition_version_id', $this->version()->id)->where('stage_type', 'user_task')->orderBy('position')->firstOrFail();
    }

    /** Acrescenta uma segunda tarefa ao rascunho e devolve a etapa nova. */
    private function secondTask(): ProcessStageVersion
    {
        $stage = app(StageService::class)->add($this->version(), 'user_task', 'etapa_1', 'Conferência', $this->dev('designer'));
        app(StageService::class)->update($stage, ['lane' => 'SUP'], $this->dev('designer'));

        return $stage->fresh();
    }

    /** Fluxo publicado e implantado que este fluxo pode chamar como subprocesso (B14). */
    private function createCallableFlow(): void
    {
        FlowBlueprint::create([
            'key' => 'cadastro_de_fornecedor', 'name' => 'Cadastro de fornecedor', 'category' => 'Compras', 'prefix' => 'CF',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => 'start', 'lane' => null],
                ['key' => 'abertura', 'name' => 'Abertura', 'type' => 'user_task', 'lane' => 'SUP', 'form' => ['components' => [
                    ['type' => 'textfield', 'key' => 'cnpj', 'label' => 'CNPJ', 'validate' => ['required' => true]],
                    ['type' => 'textfield', 'key' => 'razao_social', 'label' => 'Razão social'],
                ]]],
                ['key' => 'tratamento', 'name' => 'Tratamento', 'type' => 'user_task', 'lane' => 'SUP', 'form' => ['components' => [
                    ['type' => 'textfield', 'key' => 'status_cadastro', 'label' => 'Status do cadastro'],
                ]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => 'end'],
            ],
            'transitions' => [['inicio', 'abertura'], ['abertura', 'tratamento'], ['tratamento', 'fim']],
        ], $this->dev('designer'));
        $catalog = ProcessCatalog::where('key', 'cadastro_de_fornecedor')->firstOrFail();
        $published = $catalog->versions()->where('version', 1)->firstOrFail();
        $published->update(['status' => ProcessDefinitionVersion::STATUS_PUBLISHED, 'engine_definition_id' => 'ev-test-cadastro', 'published_at' => now()]);
        $catalog->update(['current_published_version_id' => $published->id]);
    }

    // ------------------------------------------------------------ validador

    /** @return array<string,mixed> */
    private function context(array $override = []): array
    {
        $stage = fn (string $key, string $name, string $type, array $fields = [], array $config = []) => ['key' => $key, 'name' => $name, 'description' => '', 'type' => $type, 'group' => null, 'assignment' => 'group', 'fields' => $fields,
            'config' => $config + ['sla' => null, 'reminders' => null, 'operation' => null, 'timer' => null]];
        $field = fn (string $key, string $label, string $type) => ['key' => $key, 'label' => $label, 'type' => $type, 'required' => false, 'description' => '', 'placeholder' => ''];

        return $override + [
            'flow' => ['name' => 'Fluxo'],
            'stages' => [
                $stage('inicio', 'Início', 'start'),
                $stage('aprovacao', 'Aprovação', 'user_task', [$field('valor', 'Valor', 'number'), $field('cnpj', 'CNPJ', 'textfield'), $field('status_cadastro', 'Status do cadastro', 'textfield')]),
                $stage('revisada', 'Revisada', 'user_task'),
                $stage('fim', 'Fim', 'end'),
            ],
            'routes' => [['from' => 'inicio', 'to' => 'aprovacao', 'label' => null, 'condition' => null, 'default' => false], ['from' => 'aprovacao', 'to' => 'revisada', 'label' => null, 'condition' => null, 'default' => false], ['from' => 'revisada', 'to' => 'fim', 'label' => null, 'condition' => null, 'default' => false]],
            'groups' => [['key' => 'COMPRAS', 'name' => 'Compras'], ['key' => 'DIRETORIA', 'name' => 'Diretoria']],
            'operations' => [],
            'businessCalendar' => false,
            'callableFlows' => [
                ['key' => 'CADASTRO_FORNECEDOR', 'name' => 'Cadastro de fornecedor', 'version' => 3,
                    'inputs' => [['key' => 'cnpj', 'label' => 'CNPJ', 'required' => true], ['key' => 'razao_social', 'label' => 'Razão social', 'required' => false]],
                    'outputs' => [['key' => 'status', 'label' => 'Status do cadastro']]],
            ],
        ];
    }

    /**
     * Aceita uma operação única ou uma lista delas.
     *
     * @param  array<string,mixed>|list<array<string,mixed>>  $op
     * @return list<array<string,mixed>>
     */
    private function validate(array $op, ?array $context = null): array
    {
        $ops = isset($op['op']) ? [$op] : $op;

        return (new AiProposalValidator)->validate($ops, $context ?? $this->context());
    }

    /** @param array<string,mixed> $op */
    private function rejects(array $op, ?array $context = null): string
    {
        try {
            $this->validate([$op], $context);
        } catch (AiProposalRejected $e) {
            return $e->getMessage();
        }
        $this->fail('a operação devia ser recusada: '.json_encode($op));
    }

    /** @param array<string,mixed> $extra @return array<string,mixed> */
    private function stageOp(array $extra): array
    {
        return ['op' => 'add_stage', 'ref' => 'new:1', 'name' => 'Nova', 'after' => 'aprovacao'] + $extra;
    }

    public function test_call_flow_stage_becomes_a_stage_item_with_the_mapping_in_the_preview(): void
    {
        $item = $this->validate($this->stageOp(['type' => 'call_flow', 'callFlow' => ['flowKey' => 'CADASTRO_FORNECEDOR', 'wait' => true,
            'inputs' => [['from' => 'cnpj', 'to' => 'cnpj']], 'outputs' => [['from' => 'status', 'to' => 'status_cadastro']]]]))[0];
        $this->assertSame(['stage', 'new', 'service_task', []], [$item['type'], $item['change'], $item['preview']['kind'], $item['pending']]);
        $this->assertSame(['flowKey' => 'CADASTRO_FORNECEDOR', 'flowName' => 'Cadastro de fornecedor', 'wait' => true,
            'inputs' => [['from' => 'cnpj', 'fromLabel' => 'CNPJ', 'to' => 'cnpj', 'toLabel' => 'CNPJ']],
            'outputs' => [['from' => 'status', 'fromLabel' => 'Status do cadastro', 'to' => 'status_cadastro', 'toLabel' => 'Status do cadastro']],
        ], $item['preview']['config']['callFlow']);
        $this->assertStringContainsString('abre uma solicitação de "Cadastro de fornecedor" e espera ela terminar; envia 1 campo e traz 1 campo de volta', $item['description']);
        $this->assertSame('call_flow', $item['op']['type']);
        $this->assertSame('CADASTRO_FORNECEDOR', $item['op']['callFlow']['flowKey']);

        // sem o fluxo escolhido e com entrada obrigatória sem origem: pendência, não recusa (decisão do Produto)
        $pending = $this->validate($this->stageOp(['type' => 'call_flow']))[0];
        $this->assertSame(['Escolha o fluxo que a etapa vai chamar.'], $pending['pending']);
        $missing = $this->validate($this->stageOp(['type' => 'call_flow', 'callFlow' => ['flowKey' => 'CADASTRO_FORNECEDOR']]))[0];
        $this->assertSame(['Faltam entradas obrigatórias do fluxo chamado: «CNPJ».'], $missing['pending']);
    }

    public function test_call_flow_refuses_what_it_does_not_do(): void
    {
        foreach ([
            ['callFlow' => ['flowKey' => 'ORCAMENTO']], // não publicado ou fora da lista
            ['callFlow' => ['flowKey' => 'solicitacao_de_compra']], // o próprio fluxo
            ['callFlow' => ['flowKey' => 'CADASTRO_FORNECEDOR', 'wait' => 'sim']],
            ['callFlow' => ['flowKey' => 'CADASTRO_FORNECEDOR', 'inputs' => 'cnpj']],
            ['callFlow' => ['flowKey' => 'CADASTRO_FORNECEDOR', 'inputs' => [['from' => 'campo_inexistente', 'to' => 'cnpj']]]],
            ['callFlow' => ['flowKey' => 'CADASTRO_FORNECEDOR', 'inputs' => [['from' => 'cnpj', 'to' => 'campo_inexistente']]]],
            ['callFlow' => ['flowKey' => 'CADASTRO_FORNECEDOR', 'inputs' => [['from' => 'cnpj', 'to' => 'cnpj'], ['from' => 'valor', 'to' => 'cnpj']]]],
            // a mesma origem para dois destinos é legítima (o valor é lido duas vezes): não é recusa
            ['callFlow' => ['flowKey' => 'CADASTRO_FORNECEDOR', 'outputs' => [['from' => 'campo_filho_inexistente', 'to' => 'valor']]]],
            ['callFlow' => ['flowKey' => 'CADASTRO_FORNECEDOR', 'outputs' => [['from' => 'status', 'to' => 'campo_local_inexistente']]]],
            ['callFlow' => ['flowKey' => 'CADASTRO_FORNECEDOR', 'outputs' => [['from' => 'status', 'to' => 'status_cadastro']], 'wait' => false]],
            ['callFlow' => ['flowKey' => 'CADASTRO_FORNECEDOR', 'version' => 2]], // o agente chama a publicada mais recente
            ['callFlow' => ['flowKey' => 'CADASTRO_FORNECEDOR', 'quorum' => 2]],
            ['operation' => 'ax.transferAndBlock'], // propriedade de outro tipo de etapa
        ] as $extra) {
            $this->rejects($this->stageOp(['type' => 'call_flow'] + $extra));
        }
    }

    public function test_add_multi_approval_stage_supports_a_person_field_and_reports_missing_configuration(): void
    {
        $context = $this->context();
        $context['stages'][1]['fields'][] = ['key' => 'aprovadores', 'label' => 'Aprovadores', 'type' => 'person', 'required' => false, 'description' => '', 'placeholder' => ''];
        $decision = ['op' => 'add_form_field', 'stage' => 'new:1', 'field' => ['key' => 'decisao', 'label' => 'Decisão', 'type' => 'radio', 'required' => true, 'options' => [['label' => 'Aprovar'], ['label' => 'Reprovar']]]];
        $items = $this->validate([
            $this->stageOp(['type' => 'multi_approval', 'multiApproval' => ['approvers' => ['source' => 'field', 'field' => 'aprovadores'], 'mode' => 'sequential', 'rule' => ['type' => 'majority']]]),
            $decision,
        ], $context);

        $this->assertSame([], $items[0]['pending'], 'o campo de decisão criado na mesma proposta atende a etapa nova');
        $this->assertSame('multi_approval', $items[0]['op']['type']);
        $this->assertSame(['source' => 'field', 'field' => 'aprovadores'], $items[0]['op']['multiApproval']['approvers']);
        $this->assertSame(['kind' => 'field', 'name' => 'Aprovadores'], $items[0]['preview']['config']['multiApproval']['approvers']);
        $this->assertStringContainsString('maioria', $items[0]['preview']['config']['multiApproval']['text']);
        $this->assertStringContainsString('em sequência', $items[0]['preview']['config']['multiApproval']['text']);

        $pending = $this->validate($this->stageOp(['type' => 'multi_approval']))[0]['pending'];
        $this->assertSame([
            'Escolha o grupo dos aprovadores.',
            'Inclua no formulário da etapa um campo de escolha obrigatório com as opções Aprovar e Reprovar.',
        ], $pending);
        $this->assertStringContainsString('modo grupo', $this->rejects($this->stageOp(['type' => 'multi_approval', 'assignment' => ['mode' => 'requester']])));
    }

    public function test_set_stage_notification_becomes_a_changed_item_with_an_example_text(): void
    {
        $op = ['op' => 'set_stage_notification', 'stage' => 'aprovacao', 'enabled' => true, 'subject' => 'Nova tarefa: {{etapa}} ({{protocolo}})',
            'body' => "Olá, {{responsavel}}.\n\nA solicitação {{protocolo}} chegou à etapa \"{{etapa}}\".\n\nAbra a tarefa: {{link}}"];
        $item = $this->validate($op)[0];
        $this->assertSame(['stage', 'changed', ['notification']], [$item['type'], $item['change'], $item['preview']['changes']]);
        $this->assertSame(['enabled' => false, 'groupPolicy' => 'members'], $item['preview']['before']['notification']);
        $after = $item['preview']['after']['notification'];
        $this->assertTrue($after['enabled']);
        $this->assertTrue($after['textChanged']);
        $this->assertSame('Nova tarefa: {{etapa}} ({{protocolo}})', $after['subject']);
        $this->assertStringContainsString('exemplo', $after['subjectExample'], 'a prévia usa valores marcados como exemplo');
        $this->assertStringContainsString('exemplo', $after['bodyExample']);
        $this->assertStringNotContainsString('{{', $after['bodyExample'], 'a prévia vem renderizada, sem o molde');
        $this->assertSame(['op' => 'set_stage_notification', 'stage' => 'aprovacao', 'enabled' => true, 'subject' => $op['subject'], 'body' => $op['body']], $item['op']);

        // desligar numa etapa que já tem e-mail: o texto atual fica (o contexto não o traz) e a prévia mostra os padrões
        $withNotify = $this->context();
        $withNotify['stages'][2]['config']['notify'] = ['enabled' => true, 'groupPolicy' => 'members'];
        $off = $this->validate(['op' => 'set_stage_notification', 'stage' => 'revisada', 'enabled' => false], $withNotify)[0];
        $this->assertFalse($off['preview']['after']['notification']['enabled']);
        $this->assertNull($off['preview']['after']['notification']['subject']);
    }

    public function test_set_stage_notification_refuses_what_it_does_not_do(): void
    {
        $op = ['op' => 'set_stage_notification', 'stage' => 'aprovacao', 'enabled' => true];
        $this->assertSame('Só uma tarefa avisa por e-mail quem a recebe: escolha uma etapa de tarefa.', $this->rejects(['op' => 'set_stage_notification', 'stage' => 'fim', 'enabled' => true]));
        $this->assertStringContainsString('O texto do e-mail não pode ser usado', $this->rejects($op + ['body' => 'O valor do pedido é {{valor_do_pedido}}. Abra: {{link}}']));
        $this->assertStringContainsString('O texto do e-mail não pode ser usado', $this->rejects($op + ['body' => 'Corpo sem o link da tarefa.']));
        $this->assertStringContainsString('O texto do e-mail não pode ser usado', $this->rejects($op + ['subject' => str_repeat('x', 201)]));
        $this->assertStringContainsString('O texto do e-mail não pode ser usado', $this->rejects($op + ['body' => str_repeat('x', 3993).' {{link}}']));
        $this->assertStringContainsString('members) ou à caixa do grupo (group_mailbox', $this->rejects($op + ['groupPolicy' => 'todos']));
        $this->rejects($op + ['extra' => 1]);
        $this->rejects(['op' => 'set_stage_notification', 'stage' => 'aprovacao', 'enabled' => 'sim']);
        $this->assertStringContainsString('já está assim', $this->rejects(['op' => 'set_stage_notification', 'stage' => 'aprovacao', 'enabled' => false]));
    }

    public function test_set_stage_return_refuses_the_opening_stage_and_multi_approval(): void
    {
        $item = $this->validate(['op' => 'set_stage_return', 'stage' => 'revisada', 'allowReturn' => true])[0];
        $this->assertSame(['stage', 'changed', ['return']], [$item['type'], $item['change'], $item['preview']['changes']]);
        $this->assertSame(['allowReturn' => false], $item['preview']['before']['return']);
        $this->assertSame(['allowReturn' => true], $item['preview']['after']['return']);

        // a de abertura não devolve: não há etapa anterior
        $this->assertStringContainsString('é a de abertura', $this->rejects(['op' => 'set_stage_return', 'stage' => 'aprovacao', 'allowReturn' => true]));
        $this->assertStringContainsString('Só quem executa uma tarefa', $this->rejects(['op' => 'set_stage_return', 'stage' => 'inicio', 'allowReturn' => true]));
        $this->rejects(['op' => 'set_stage_return', 'stage' => 'revisada', 'allowReturn' => 'sim']);
        $this->rejects(['op' => 'set_stage_return', 'stage' => 'revisada', 'allowReturn' => true, 'extra' => 1]);
        $this->assertStringContainsString('já está assim', $this->rejects(['op' => 'set_stage_return', 'stage' => 'revisada', 'allowReturn' => false]));
        // aprovação por várias pessoas não devolve: o aprovador só vota
        $multi = $this->context();
        $multi['stages'][2]['config']['multiApproval'] = ['approvers' => ['source' => 'group', 'group' => 'COMPRAS'], 'mode' => 'parallel', 'rule' => ['type' => 'all']];
        $this->assertStringContainsString('não pode ser devolvida', $this->rejects(['op' => 'set_stage_return', 'stage' => 'revisada', 'allowReturn' => true], $multi));
    }

    public function test_set_multi_approval_becomes_an_item_with_text_and_pending_for_the_decision_field(): void
    {
        $op = ['op' => 'set_multi_approval', 'stage' => 'revisada', 'approvers' => ['source' => 'group', 'group' => 'DIRETORIA'], 'mode' => 'parallel', 'rule' => ['type' => 'min', 'min' => 2]];
        $item = $this->validate($op)[0];
        $this->assertSame(['stage', 'changed', ['multiApproval']], [$item['type'], $item['change'], $item['preview']['changes']]);
        $this->assertNull($item['preview']['before']['multiApproval']);
        $this->assertSame('Precisam aprovar pelo menos 2 membros do grupo Diretoria, em paralelo.', $item['preview']['after']['multiApproval']['text']);
        $this->assertSame(['Inclua no formulário da etapa um campo de escolha obrigatório com as opções Aprovar e Reprovar.'], $item['pending']);
        $this->assertSame(['type' => 'min', 'min' => 2], $item['op']['rule']);

        // o campo de decisão pode vir na mesma proposta: a pendência some
        $decision = ['op' => 'add_form_field', 'stage' => 'revisada', 'field' => ['key' => 'decisao', 'label' => 'Decisão', 'type' => 'radio', 'required' => true, 'options' => [['label' => 'Aprovar'], ['label' => 'Reprovar']]]];
        $items = $this->validate([$decision, $op]);
        $this->assertSame([], $items[1]['pending']);
    }

    public function test_set_multi_approval_refuses_what_it_does_not_do_and_coexists_with_simple_approval(): void
    {
        $op = ['op' => 'set_multi_approval', 'stage' => 'revisada', 'approvers' => ['source' => 'group', 'group' => 'DIRETORIA'], 'rule' => ['type' => 'all']];
        $this->assertStringContainsString('não escolhe pessoas', $this->rejects(['approvers' => ['source' => 'list', 'users' => ['u1', 'u2']]] + $op));
        $this->assertStringContainsString('não existe', $this->rejects(['op' => 'set_multi_approval', 'stage' => 'revisada', 'approvers' => ['source' => 'group', 'group' => 'RH']]));
        $this->assertStringContainsString('campo de pessoa', $this->rejects(['op' => 'set_multi_approval', 'stage' => 'revisada', 'approvers' => ['source' => 'field', 'field' => 'campo_inexistente']]));
        $this->assertStringContainsString('Modo de aprovação inválido', $this->rejects($op + ['mode' => 'round_robin']));
        $this->rejects(['rule' => ['type' => 'min', 'min' => 0]] + $op);
        $this->rejects(['rule' => ['type' => 'min', 'min' => 21]] + $op);
        $this->rejects($op + ['decisionField' => 'valor']);
        $this->rejects($op + ['quorum' => 2]);
        $this->rejects(['op' => 'set_multi_approval', 'stage' => 'inicio', 'approvers' => ['source' => 'group', 'group' => 'DIRETORIA']]);
        $this->assertStringContainsString('é a de abertura', $this->rejects(['op' => 'set_multi_approval', 'stage' => 'aprovacao', 'approvers' => ['source' => 'group', 'group' => 'DIRETORIA']]));

        // devolução ligada recusa; a mesma proposta pode desligar a devolução antes (fica só a pendência do campo de decisão)
        $withReturn = $this->context();
        $withReturn['stages'][2]['config']['allowReturn'] = true;
        $this->assertStringContainsString('desligar a devolução', $this->rejects($op, $withReturn));
        $items = $this->validate([['op' => 'set_stage_return', 'stage' => 'revisada', 'allowReturn' => false], $op], $withReturn);
        $this->assertSame(['Inclua no formulário da etapa um campo de escolha obrigatório com as opções Aprovar e Reprovar.'], $items[1]['pending']);

        // a aprovação simples da etapa continua como está: as duas convivem na configuração
        $simple = $this->context();
        $simple['stages'][2]['config']['simpleApproval'] = true;
        $item = $this->validate($op, $simple)[0];
        $this->assertSame([], array_diff(['stage', 'changed'], [$item['type'], $item['change']]));
    }

    // ------------------------------------------------------------ contexto

    public function test_the_context_lists_only_published_and_implanted_flows_to_call(): void
    {
        $this->createCallableFlow();
        $context = app(AiContextBuilder::class)->build($this->version());
        $flows = $context['callableFlows'];
        $this->assertCount(1, $flows);
        $this->assertSame('cadastro_de_fornecedor', $flows[0]['key']);
        $this->assertSame(['key' => 'cnpj', 'label' => 'CNPJ', 'required' => true], $flows[0]['inputs'][0]);
        $this->assertNotNull(collect($flows[0]['outputs'])->firstWhere('key', 'status_cadastro'), 'as saídas trazem os campos do fluxo chamado');
        foreach ($flows as $flow) {
            $this->assertNotSame('solicitacao_de_compra', $flow['key'], 'o próprio fluxo não entra na lista');
        }
    }

    public function test_the_context_does_not_expose_email_text_or_person_ids(): void
    {
        $stage = $this->secondTask();
        $person = User::where('username', '!=', 'designer')->firstOrFail();
        $stage->update(['config' => [
            'notifyAssignee' => ['enabled' => true, 'groupPolicy' => 'members', 'onReassign' => true, 'subject' => 'Texto interno do e-mail', 'body' => 'Abra: {{link}}'],
            'multiApproval' => ['approvers' => ['source' => 'list', 'users' => [$person->id]], 'mode' => 'parallel', 'rule' => ['type' => 'all'], 'rejectEndsNow' => false, 'showWho' => true, 'decisionField' => null],
        ]]);

        $context = app(AiContextBuilder::class)->build($this->version());
        $config = collect($context['stages'])->firstWhere('key', $stage->stage_key)['config'];
        $this->assertSame(['enabled' => true, 'groupPolicy' => 'members'], $config['notify']);
        $this->assertSame(['source' => 'list'], $config['multiApproval']['approvers']);
        $json = (string) json_encode($config, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Texto interno do e-mail', $json);
        $this->assertStringNotContainsString(strtolower($person->id), $json);
    }

    // ------------------------------------------------------------ aplicação

    public function test_applying_a_call_flow_stage_creates_the_integration_and_one_undo_removes_it(): void
    {
        $this->enable();
        $this->createCallableFlow();
        $before = DraftSnapshot::take($this->version());

        $c = $this->ask('#mock:call_flow Depois da aprovação, chame o cadastro de fornecedor');
        $this->assertSame('proposal', $c['status']);
        $item = $c['proposal']['items'][0];
        $this->assertSame('service_task', $item['preview']['kind']);
        $this->assertSame('cadastro_de_fornecedor', $item['preview']['config']['callFlow']['flowKey'] ?? null);
        $this->assertStringContainsString('Faltam entradas obrigatórias do fluxo chamado', $item['pending'][0] ?? '', 'o CNPJ é obrigatório no fluxo chamado e o rascunho não tem origem');
        $this->applyAll($c);

        $stage = ProcessStageVersion::where('definition_version_id', $this->version()->id)->where('stage_type', 'service_task')->firstOrFail();
        $this->assertSame('cadastro_de_fornecedor', $stage->config['callFlow']['flowKey'] ?? null);
        $this->undoLast();
        $this->assertSame($before, DraftSnapshot::take($this->version()));
    }

    public function test_applying_a_notification_merges_the_text_and_keeps_the_rest_of_the_config(): void
    {
        $this->enable();
        $task = $this->firstTask();
        app(StageService::class)->update($task, ['config' => [
            'notifyOnComplete' => ['COMPRAS'], 'slaValue' => 4, 'slaUnit' => 'hours',
            'visibility' => ['by' => 'people', 'groups' => ['SUP']],
            'notifyAssignee' => ['enabled' => false, 'groupPolicy' => 'members', 'onReassign' => false, 'subject' => 'Assunto anterior', 'body' => 'Abra: {{link}}'],
        ]], $this->dev('designer'));
        $before = DraftSnapshot::take($this->version());

        $c = $this->ask('#mock:notify Avise por e-mail quando a tarefa chegar');
        $this->assertSame('proposal', $c['status']);
        $this->applyAll($c);

        $config = $task->fresh()->config;
        $this->assertTrue($config['notifyAssignee']['enabled']);
        $this->assertSame('Nova tarefa: {{etapa}} ({{protocolo}})', $config['notifyAssignee']['subject']);
        $this->assertStringContainsString('{{link}}', (string) $config['notifyAssignee']['body']);
        $this->assertSame(['COMPRAS'], $config['notifyOnComplete'], 'o resto da configuração da etapa fica como está');
        $this->assertSame(4, $config['slaValue']);
        $this->assertSame('hours', $config['slaUnit']);
        $this->assertSame(['show' => true, 'by' => 'people', 'users' => [], 'groups' => ['SUP']], $config['visibility']);
        $this->assertFalse($config['notifyAssignee']['onReassign'], 'o aviso na reatribuição também é preservado');

        $this->undoLast();
        $this->assertSame($before, DraftSnapshot::take($this->version()));
    }

    public function test_applying_a_return_and_a_multi_approval_merges_the_config_and_one_undo_restores(): void
    {
        $this->enable();
        $second = $this->secondTask();
        // o mock aprova pelo primeiro grupo do contexto: dá a ele aprovadores suficientes para a regra de mínimo 2
        $groupKey = app(AiContextBuilder::class)->build($this->version())['groups'][0]['key'];
        foreach (User::where('username', '!=', 'designer')->take(2)->get() as $member) {
            $member->update(['groups' => array_values(array_unique([...(array) $member->groups, $groupKey]))]);
        }
        $before = DraftSnapshot::take($this->version());
        $errorsBefore = $this->flowErrors();

        $c = $this->ask('#mock:return Permita devolver a solicitação');
        $this->assertSame('proposal', $c['status']);
        $this->applyAll($c);
        $this->assertTrue($second->fresh()->config['allowReturn']);
        $this->undoLast();
        $this->assertSame($before, DraftSnapshot::take($this->version()));

        $c = $this->ask('#mock:multi_approval Essa aprovação precisa de dois dos três diretores');
        $this->assertSame('proposal', $c['status']);
        $this->assertCount(2, $c['proposal']['items'], 'o campo de decisão Aprovar/Reprovar vem na mesma proposta');
        $this->applyAll($c);
        $config = $second->fresh()->config;
        $this->assertSame(['type' => 'min', 'min' => 2], $config['multiApproval']['rule']);
        $this->assertSame('parallel', $config['multiApproval']['mode']);
        $components = json_encode($second->fresh('form')->form->schema['components'] ?? []);
        $this->assertStringContainsString('"decisao"', (string) $components, 'o campo de decisão foi criado no formulário da etapa');
        $this->assertSame([], $this->newFlowErrors($errorsBefore, $this->flowErrors()), 'o fluxo aplicado não deixa erro novo no validador de rascunho');
        $this->undoLast();
        $this->assertSame($before, DraftSnapshot::take($this->version()));
    }

    public function test_applying_a_multi_approval_keeps_the_simple_approval_of_the_stage(): void
    {
        $this->enable();
        $second = $this->secondTask();
        // aprovação simples marcada como o editor marca: formulário com a escolha Aprovar/Reprovar e config.simpleApproval
        $form = $second->fresh('form')->form;
        $schema = (array) $form->schema;
        $schema['components'] = [...(array) ($schema['components'] ?? []), AiFieldSpec::component(['key' => 'decisao', 'label' => 'Decisão', 'type' => 'radio', 'required' => true, 'options' => [['label' => 'Aprovar'], ['label' => 'Reprovar']]])];
        app(FormSchemaService::class)->save($form, $schema, null, $this->dev('designer'));
        app(StageService::class)->update($second->fresh(), ['config' => ['simpleApproval' => true]], $this->dev('designer'));
        $groupKey = app(AiContextBuilder::class)->build($this->version())['groups'][0]['key'];
        foreach (User::where('username', '!=', 'designer')->take(2)->get() as $member) {
            $member->update(['groups' => array_values(array_unique([...(array) $member->groups, $groupKey]))]);
        }

        $c = $this->ask('#mock:multi_approval Essa aprovação precisa de dois dos três diretores');
        $this->assertSame('proposal', $c['status']);
        $this->assertCount(1, $c['proposal']['items'], 'o campo de decisão já existe, então a proposta é só da aprovação');
        $this->applyAll($c);
        $config = $second->fresh()->config;
        $this->assertSame(['type' => 'min', 'min' => 2], $config['multiApproval']['rule']);
        $this->assertTrue($config['simpleApproval'], 'a aprovação simples da etapa não é ligada nem desligada pelo agente');
    }

    /** Erros do validador de rascunho, por código e etapa. @return list<array{code:string,stageKey:?string}> */
    private function flowErrors(): array
    {
        return array_map(fn ($p) => ['code' => (string) $p['code'], 'stageKey' => $p['stageKey'] ?? null],
            array_values(array_filter(app(FlowValidator::class)->validate(FlowGraph::load($this->version())), fn ($p) => ($p['severity'] ?? '') === 'error')));
    }

    /** Erros que apareceram depois da mudança e não havia antes. @param list<array{code:string,stageKey:?string}> $before @param list<array{code:string,stageKey:?string}> $after @return list<array{code:string,stageKey:?string}> */
    private function newFlowErrors(array $before, array $after): array
    {
        $had = array_map(fn ($e) => $e['code'].'|'.($e['stageKey'] ?? ''), $before);

        return array_values(array_filter($after, fn ($e) => ! in_array($e['code'].'|'.($e['stageKey'] ?? ''), $had, true)));
    }
}
