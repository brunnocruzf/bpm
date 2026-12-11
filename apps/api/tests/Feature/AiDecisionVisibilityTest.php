<?php

namespace Tests\Feature;

use App\Ai\AiAgentService;
use App\Ai\AiContextBuilder;
use App\Ai\AiProposalRejected;
use App\Ai\AiProposalValidator;
use App\Decision\DecisionTableService;
use App\Flow\History\DraftSnapshot;
use App\Flow\StageService;
use App\Models\DecisionTable;
use App\Models\DefinitionVersionEvent;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Agente de BPMN (B15): regras de decisão em tabela e visibilidade da etapa. */
class AiDecisionVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/definitions/solicitacao_de_compra/versions/1';

    private const SETTINGS = '/api/v1/admin/settings/ai-agent';

    private const PUBLISHED_ID = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';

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
        $this->as('admin')->putJson(self::SETTINGS, $body)->assertOk();
        $this->as('admin')->postJson(self::SETTINGS.'/test')->assertOk();
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => true] + $body)->assertOk();
        $this->as('designer')->postJson('/api/v1/me/ai-agent/consent')->assertNoContent();
    }

    /** @return array<string,mixed> */
    private function ask(string $prompt): array
    {
        $created = $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => $prompt])->assertStatus(202);
        app(AiAgentService::class)->process($created->json('id'));

        return $this->as('designer')->getJson(self::BASE.'/ai-agent/conversations/'.$created->json('id'))->assertOk()->json();
    }

    private function applyAll(array $conversation): void
    {
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations/'.$conversation['id'].'/apply', ['selectedItemIds' => array_column($conversation['proposal']['items'], 'id')])->assertOk();
    }

    private function undoLast(): void
    {
        $event = DefinitionVersionEvent::where('kind', 'ai_applied')->latest('seq')->firstOrFail();
        $this->as('designer')->postJson(self::BASE.'/history/'.$event->id.'/undo')->assertOk();
    }

    private function stage(string $key): ProcessStageVersion
    {
        return ProcessStageVersion::where('definition_version_id', $this->version()->id)->where('stage_key', $key)->firstOrFail();
    }

    // ------------------------------------------------------------ contexto do validador

    /** @return array<string,mixed> */
    private function context(): array
    {
        $field = fn (string $key, string $label, string $type, array $extra = []) => ['key' => $key, 'label' => $label, 'type' => $type, 'required' => false, 'description' => '', 'placeholder' => ''] + $extra;
        $task = fn (string $key, string $name, array $fields) => ['key' => $key, 'name' => $name, 'description' => '', 'type' => 'user_task', 'group' => null, 'assignment' => ['mode' => 'group'], 'fields' => $fields,
            'config' => ['sla' => null, 'reminders' => null, 'operation' => null, 'timer' => null, 'visibility' => null]];

        return [
            'flow' => ['name' => 'Pedido'],
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'description' => '', 'type' => 'start', 'group' => null, 'assignment' => ['mode' => 'group'], 'fields' => [], 'config' => []],
                $task('abertura', 'Abertura', [
                    $field('valor_pedido', 'Valor do pedido', 'currency'),
                    $field('tipo', 'Tipo', 'select', ['options' => [['label' => 'Confidencial', 'value' => 'confidencial'], ['label' => 'Normal', 'value' => 'normal']]]),
                ]),
                $task('aprovacao', 'Aprovação', [
                    $field('parecer', 'Parecer', 'textarea'),
                ]),
                ['key' => 'decisao', 'name' => 'Alçada?', 'description' => '', 'type' => 'exclusive_gateway', 'group' => null, 'assignment' => ['mode' => 'group'], 'fields' => [], 'config' => ['decision' => null]],
                ['key' => 'fim', 'name' => 'Fim', 'description' => '', 'type' => 'end', 'group' => null, 'assignment' => ['mode' => 'group'], 'fields' => [], 'config' => []],
            ],
            'routes' => [
                ['from' => 'inicio', 'to' => 'abertura', 'label' => null, 'condition' => null, 'default' => false],
                ['from' => 'abertura', 'to' => 'aprovacao', 'label' => null, 'condition' => null, 'default' => false],
                ['from' => 'abertura', 'to' => 'decisao', 'label' => null, 'condition' => null, 'default' => false],
                ['from' => 'decisao', 'to' => 'fim', 'label' => null, 'condition' => null, 'default' => true],
                ['from' => 'aprovacao', 'to' => 'fim', 'label' => null, 'condition' => null, 'default' => false],
            ],
            'groups' => [
                ['key' => 'EV_COMPRAS', 'name' => 'Compras'],
                ['key' => 'EV_FINANCEIRO', 'name' => 'Financeiro'],
                ['key' => 'EV_DIRETORIA', 'name' => 'Diretoria'],
            ],
            'userRefs' => [],
            'decisionTables' => [[
                'id' => self::PUBLISHED_ID, 'name' => 'Alçada existente',
                'inputs' => [['key' => 'valor', 'label' => 'Valor', 'type' => 'currency']],
                'results' => ['Gestor', 'Comitê'],
            ]],
            'operations' => [],
            'businessCalendar' => false,
            'validation' => ['valid' => true, 'problems' => []],
        ];
    }

    /** @return array<string,mixed> */
    private function createOp(array $overrides = []): array
    {
        return $overrides + [
            'op' => 'create_decision_table', 'ref' => 'table:1', 'name' => 'Alçada nova',
            'inputs' => [['key' => 'valor', 'label' => 'Valor do pedido', 'type' => 'currency']],
            'rows' => [
                ['conditions' => ['valor' => '<= 5.000,00'], 'result' => 'Gestor'],
                ['conditions' => ['valor' => '> 5.000,00'], 'result' => 'Comitê'],
            ],
            'defaultResult' => 'Comitê',
        ];
    }

    /** @param list<array<string,mixed>> $operations */
    private function rejectedMessage(array $operations, ?array $context = null): string
    {
        try {
            (new AiProposalValidator)->validate($operations, $context ?? $this->context());
        } catch (AiProposalRejected $e) {
            return $e->getMessage();
        }
        $this->fail('a proposta devia ter sido recusada');
    }

    // ------------------------------------------------------------ create_decision_table

    public function test_create_table_item_comes_unchecked_with_note_and_cell_texts(): void
    {
        $items = (new AiProposalValidator)->validate([$this->createOp()], $this->context());

        $this->assertSame('decision_table', $items[0]['type']);
        $this->assertSame('new', $items[0]['change']);
        $this->assertFalse($items[0]['selected'], 'a regra nasce desmarcada, como as remoções do B07');
        $this->assertStringContainsString('não é desfeita pelo Desfazer', $items[0]['preview']['note']);
        $this->assertSame([['label' => 'Valor do pedido', 'type' => 'currency']], $items[0]['preview']['inputs']);
        $this->assertSame('<= 5.000,00', $items[0]['preview']['rows'][0]['conditionsText']['valor']);
        $this->assertSame('Comitê', $items[0]['preview']['defaultResult']);
    }

    public function test_create_table_rejects_invalid_cell_naming_row_and_column(): void
    {
        $message = $this->rejectedMessage([$this->createOp(['rows' => [
            ['conditions' => ['valor' => '<= 5.000,00'], 'result' => 'Gestor'],
            ['conditions' => ['valor' => 'cinco mil'], 'result' => 'Comitê'],
        ]])]);
        $this->assertStringContainsString('Linha 2, Valor do pedido', $message);
    }

    public function test_create_table_rejects_duplicate_name_and_more_than_40_rows(): void
    {
        $this->assertStringContainsString('Já existe uma regra com este nome', $this->rejectedMessage([
            $this->createOp(['name' => 'alçada existente']),
        ]));

        $rows = array_map(fn ($i) => ['conditions' => ['valor' => '<= '.$i.',00'], 'result' => 'Nível '.$i], range(1, 41));
        $this->assertStringContainsString('até 40 linhas', $this->rejectedMessage([
            $this->createOp(['rows' => $rows]),
        ]));

        $this->assertStringContainsString('linha padrão', $this->rejectedMessage([
            $this->createOp(['defaultResult' => '']),
        ]));
    }

    // ------------------------------------------------------------ ligação (atribuição e gateway)

    public function test_assignee_referencing_a_created_table_is_pending_until_published(): void
    {
        $items = (new AiProposalValidator)->validate([
            $this->createOp(),
            ['op' => 'set_assignee', 'stage' => 'aprovacao', 'mode' => 'decision_table', 'decisionTableId' => 'table:1',
                'inputs' => ['valor' => 'valor_pedido'], 'fallbackGroup' => 'EV_COMPRAS',
                'resultGroupMap' => ['Gestor' => 'EV_COMPRAS', 'Comitê' => 'EV_DIRETORIA']],
        ], $this->context());

        $this->assertSame('table:1', $items[1]['op']['decisionTableId']);
        $this->assertContains('i1', $items[1]['dependsOn']);
        $this->assertContains('Publique a regra «Alçada nova» em Regras de decisão antes de publicar este fluxo.', $items[1]['pending']);
        $this->assertSame('Alçada nova', $items[1]['preview']['after']['decisionTable']['name']);
    }

    public function test_gateway_decision_preview_and_column_without_field(): void
    {
        $items = (new AiProposalValidator)->validate([
            ['op' => 'set_gateway_decision', 'stage' => 'decisao', 'decisionTableId' => self::PUBLISHED_ID, 'inputs' => ['valor' => 'valor_pedido']],
        ], $this->context());

        $this->assertSame(['decision'], $items[0]['preview']['changes']);
        $this->assertNull($items[0]['preview']['before']['decisionTable']);
        $this->assertSame('Alçada existente', $items[0]['preview']['after']['decisionTable']['name']);
        $this->assertContains('Defina a condição de cada saída da decisão.', $items[0]['pending']);
        $this->assertStringNotContainsString('Publique a regra', implode(' ', $items[0]['pending']), 'regra publicada não pede publicação');

        $this->assertStringContainsString('Escolha um campo existente para a coluna "Categoria"', $this->rejectedMessage([
            $this->createOp(['name' => 'Outra', 'inputs' => [
                ['key' => 'valor', 'label' => 'Valor', 'type' => 'currency'],
                ['key' => 'categoria', 'label' => 'Categoria', 'type' => 'string'],
            ]]),
            ['op' => 'set_gateway_decision', 'stage' => 'decisao', 'ref' => 'table:1', 'inputs' => ['valor' => 'valor_pedido']],
        ]));
    }

    public function test_route_condition_on_the_decision_result(): void
    {
        $items = (new AiProposalValidator)->validate([
            $this->createOp(),
            ['op' => 'set_gateway_decision', 'stage' => 'decisao', 'ref' => 'table:1', 'inputs' => ['valor' => 'valor_pedido']],
            ['op' => 'set_route', 'from' => 'decisao', 'to' => 'aprovacao',
                'condition' => ['match' => 'all', 'rules' => [['field' => 'decisao_decisao', 'operator' => 'eq', 'value' => 'Gestor']]]],
        ], $this->context());
        $this->assertSame('condition', $items[2]['type']);

        $this->assertStringContainsString('não existe na regra', $this->rejectedMessage([
            $this->createOp(),
            ['op' => 'set_gateway_decision', 'stage' => 'decisao', 'ref' => 'table:1', 'inputs' => ['valor' => 'valor_pedido']],
            ['op' => 'set_route', 'from' => 'decisao', 'to' => 'aprovacao',
                'condition' => ['match' => 'all', 'rules' => [['field' => 'decisao_decisao', 'operator' => 'eq', 'value' => 'Presidência']]]],
        ]));
    }

    // ------------------------------------------------------------ visibilidade

    public function test_visibility_by_group_and_by_field_previews(): void
    {
        $items = (new AiProposalValidator)->validate([
            ['op' => 'set_stage_visibility', 'stage' => 'aprovacao', 'visibility' => ['show' => true, 'by' => 'people', 'groups' => ['EV_FINANCEIRO']]],
        ], $this->context());
        $this->assertSame(['visibility'], $items[0]['preview']['changes']);
        $this->assertSame('Visível para Financeiro.', $items[0]['preview']['text']);
        $this->assertSame(['show', 'by', 'groups'], array_keys($items[0]['op']['visibility']));

        $items = (new AiProposalValidator)->validate([
            ['op' => 'set_stage_visibility', 'stage' => 'aprovacao', 'visibility' => ['show' => false, 'by' => 'field', 'conditions' => [['component' => 'tipo', 'operator' => 'isEqual', 'value' => 'confidencial']]]],
        ], $this->context());
        $this->assertStringContainsString('Oculta quando', $items[0]['preview']['text']);
        $this->assertSame('tipo', $items[0]['op']['visibility']['conditions'][0]['component']);
    }

    public function test_visibility_rejects_people_list_opening_and_later_fields(): void
    {
        $this->assertStringContainsString('nunca lista de pessoas', $this->rejectedMessage([
            ['op' => 'set_stage_visibility', 'stage' => 'aprovacao', 'visibility' => ['show' => true, 'by' => 'people', 'users' => ['11111111-1111-1111-1111-111111111111']]],
        ]));

        $this->assertStringContainsString('etapa de abertura', $this->rejectedMessage([
            ['op' => 'set_stage_visibility', 'stage' => 'abertura', 'visibility' => ['show' => true, 'by' => 'people', 'groups' => ['EV_COMPRAS']]],
        ]));

        // campo que só existe na própria etapa: não pode condicionar a visibilidade dela
        $this->assertStringContainsString('Visibilidade inválida', $this->rejectedMessage([
            ['op' => 'set_stage_visibility', 'stage' => 'aprovacao', 'visibility' => ['show' => true, 'by' => 'field', 'conditions' => [['component' => 'parecer', 'operator' => 'isNotEmpty', 'value' => null]]]],
        ]));
    }

    // ------------------------------------------------------------ contexto

    public function test_context_tables_have_sample_rows_and_draft_rules_never_go(): void
    {
        $service = app(DecisionTableService::class);
        $user = $this->dev('admin');
        $rows = [];
        for ($i = 1; $i <= 6; $i++) {
            $rows[] = ['conditions' => ['valor' => '<= '.($i * 1000).',00'], 'result' => 'Nível '.$i];
        }
        $table = $service->create([
            'name' => 'Faixas publicadas',
            'inputs' => [['key' => 'valor', 'label' => 'Valor', 'type' => 'currency']],
            'output' => ['key' => 'nivel', 'label' => 'Nível'],
            'rows' => $rows,
            'defaultRow' => ['result' => 'Nível 6'],
        ], $user);
        $service->publish($table, $user);
        $service->create([
            'name' => 'Só rascunho',
            'inputs' => [['key' => 'valor', 'label' => 'Valor', 'type' => 'currency']],
            'rows' => [['conditions' => ['valor' => '<= 1,00'], 'result' => 'X']],
            'defaultRow' => ['result' => 'X'],
        ], $user);

        $tables = AiContextBuilder::decisionTables();
        $names = array_column($tables, 'name');
        $this->assertContains('Faixas publicadas', $names);
        $this->assertNotContains('Só rascunho', $names, 'regra em rascunho nunca vai ao provedor');
        $published = collect($tables)->firstWhere('name', 'Faixas publicadas');
        $this->assertCount(5, $published['sampleRows']);
        $this->assertSame('Nível 6', $published['defaultResult']);
    }

    public function test_context_stage_visibility_summary_has_no_user_ids(): void
    {
        $stage = $this->stage('etapa_1');
        app(StageService::class)->update($stage, ['config' => [...(array) $stage->config, 'visibility' => [
            'show' => true, 'by' => 'people', 'users' => ['11111111-1111-1111-1111-111111111111'], 'groups' => ['CQ'],
        ]]], $this->dev('designer'));

        $context = app(AiContextBuilder::class)->build($this->version());
        $found = collect($context['stages'])->firstWhere('key', 'etapa_1');
        $this->assertSame(['show' => true, 'by' => 'people', 'groups' => ['CQ']], $found['config']['visibility']);
        $this->assertStringNotContainsString('11111111-1111-1111-1111-111111111111', (string) json_encode($context['stages']));
    }

    // ------------------------------------------------------------ aplicação (mock)

    public function test_mock_decision_table_creates_a_draft_rule_linked_and_undo_keeps_the_rule(): void
    {
        $this->enable();
        $before = DraftSnapshot::take($this->version());

        $c = $this->ask('#mock:decision_table alçada');
        $this->assertSame('proposal', $c['status']);
        $this->applyAll($c);

        $table = DecisionTable::where('name', 'Alçada de aprovação')->firstOrFail();
        $this->assertNull($table->published_version, 'a regra nasce rascunho, nunca publicada pelo agente');
        $this->assertCount(3, $table->draft['rows']);

        $after = $this->as('designer')->getJson(self::BASE.'/ai-agent/conversations/'.$c['id'])->assertOk()->json();
        $this->assertSame([$table->id], $after['applied']['createdDecisionTables'] ?? null);

        $assignment = $this->stage('etapa_1')->configValue('assignment') ?? [];
        $this->assertSame('decision_table', $assignment['mode'] ?? null);
        $this->assertSame($table->id, $assignment['decisionTableId'] ?? null);

        $this->undoLast();
        $this->assertSame($before, DraftSnapshot::take($this->version()), 'o Desfazer reverte o rascunho do fluxo');
        $this->assertNotNull(DecisionTable::find($table->id), 'mas a regra criada NÃO é desfeita (objeto próprio)');
    }

    public function test_mock_visibility_applies_and_undo_restores(): void
    {
        $this->enable();
        app(StageService::class)->add($this->version(), 'user_task', 'etapa_1', 'Aprovação', $this->dev('designer'));
        $before = DraftSnapshot::take($this->version());

        $c = $this->ask('#mock:visibility só o grupo vê');
        $this->assertSame('proposal', $c['status']);
        $this->applyAll($c);

        $stage = ProcessStageVersion::where('definition_version_id', $this->version()->id)
            ->where('name', 'Aprovação')->firstOrFail();
        $visibility = $stage->fresh()->configValue('visibility');
        $this->assertSame('people', $visibility['by'] ?? null);
        $this->assertNotSame([], $visibility['groups'] ?? []);

        $this->undoLast();
        $this->assertSame($before, DraftSnapshot::take($this->version()));
    }
}
