<?php

namespace Tests\Feature;

use App\Ai\AiAgentService;
use App\Ai\AiContextBuilder;
use App\Ai\AiProposalApplier;
use App\Ai\AiProposalRejected;
use App\Ai\AiProposalValidator;
use App\Flow\FlowBlueprint as B;
use App\Flow\FlowGraph;
use App\Flow\FlowValidator;
use App\Flow\History\DraftSnapshot;
use App\Flow\StageService;
use App\Forms\FormioBuilder as F;
use App\Forms\FormioSchema;
use App\Models\AiConversation;
use App\Models\DefinitionVersionEvent;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion as S;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Agente de BPMN (B07): remover etapa e campo, com impacto, e campos dentro de um repetidor. */
class AiRemovalTest extends TestCase
{
    use RefreshDatabase;

    private const FLOW = 'remocao_b07';

    private const BASE = '/api/v1/definitions/remocao_b07/versions/1';

    private const SETTINGS = '/api/v1/admin/settings/ai-agent';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $spec = [
            'key' => self::FLOW, 'name' => 'Remoção B07', 'category' => 'Teste', 'prefix' => 'RB7',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'CQ'],
                ['key' => 'solicitacao', 'name' => 'Solicitação', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [
                    F::number('valor_total', 'Valor total'),
                    F::text('categoria', 'Categoria'),
                    F::textarea('justificativa', 'Justificativa', ['when' => ['categoria' => 'outro']]),
                    F::number('total', 'Total') + ['calculation' => ['op' => 'multiply', 'args' => [['field' => 'valor_total'], ['number' => 2]]]],
                    F::text('obs', 'Observação'),
                    F::datagrid('itens', 'Itens', [F::text('item', 'Item'), F::number('qtd', 'Quantidade')]),
                ]]],
                ['key' => 'decisao', 'name' => 'Valor alto?', 'type' => S::EXCLUSIVE_GATEWAY],
                ['key' => 'aprovacao', 'name' => 'Aprovação', 'type' => S::USER_TASK, 'lane' => 'SUP', 'form' => ['components' => [F::textarea('parecer', 'Parecer')]]],
                ['key' => 'conferencia', 'name' => 'Conferência', 'type' => S::USER_TASK, 'lane' => 'SUP', 'form' => ['components' => [F::text('nota', 'Nota')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [
                ['inicio', 'solicitacao'], ['solicitacao', 'decisao'],
                ['decisao', 'aprovacao', ['when' => ['match' => 'all', 'rules' => [['field' => 'valor_total', 'operator' => 'gt', 'value' => 5000]]], 'label' => 'Valor alto']],
                ['decisao', 'conferencia', ['default' => true, 'label' => 'Caso contrário']],
                ['aprovacao', 'conferencia'], ['conferencia', 'fim'],
            ],
        ];
        B::create($spec, $this->dev('designer'));
        $this->takeEdit(self::FLOW, 1);
    }

    private function version(): ProcessDefinitionVersion
    {
        return ProcessCatalog::where('key', self::FLOW)->firstOrFail()->versions()->where('version', 1)->firstOrFail();
    }

    private function stage(string $key): S
    {
        return S::where('definition_version_id', $this->version()->id)->where('stage_key', $key)->firstOrFail();
    }

    /** @return array<string,array<string,mixed>> componentes de dado da tarefa, por chave (com filhos de repetidor) */
    private function fields(string $stage = 'solicitacao'): array
    {
        $out = [];
        foreach (FormioSchema::dataComponents((array) ($this->stage($stage)->fresh()->form->schema['components'] ?? [])) as $c) {
            $out[$c['key']] = $c;
            foreach (($c['type'] ?? '') === 'datagrid' ? FormioSchema::dataComponents((array) ($c['components'] ?? [])) : [] as $child) {
                $out[$c['key'].'.'.$child['key']] = $child;
            }
        }

        return $out;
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

    /** @return array<string,mixed> */
    private function context(): array
    {
        return app(AiContextBuilder::class)->build($this->version());
    }

    /**
     * Passa as operações pelo validador de proposta e pelo cálculo de impacto reais (como o job da fila).
     *
     * @param  list<array<string,mixed>>  $ops
     * @return list<array<string,mixed>>
     */
    private function assess(array $ops): array
    {
        $items = (new AiProposalValidator)->validate($ops, $this->context());

        return app(AiAgentService::class)->withImpact(['status' => 'proposal', 'proposal' => ['items' => $items]], $this->version(), $this->dev('designer'))['proposal']['items'] ?? [];
    }

    /** @param list<array<string,mixed>> $ops */
    private function refusal(array $ops): string
    {
        $items = (new AiProposalValidator)->validate($ops, $this->context());
        $update = app(AiAgentService::class)->withImpact(['status' => 'proposal', 'proposal' => ['items' => $items]], $this->version(), $this->dev('designer'));
        $this->assertSame('invalid', $update['status'], json_encode($update));

        return (string) $update['response_text'];
    }

    /** @param array<string,mixed> $op */
    private function rejects(array $op): string
    {
        try {
            (new AiProposalValidator)->validate([$op], $this->context());
        } catch (AiProposalRejected $e) {
            return $e->getMessage();
        }
        $this->fail('devia ser recusado: '.json_encode($op));
    }

    private function applyOps(array $ops): void
    {
        app(AiProposalApplier::class)->apply($this->version(), $this->dev('designer'), $ops);
    }

    // ------------------------------------------------------------ contexto

    public function test_the_context_marks_removable_stages_usage_summaries_and_repeater_columns(): void
    {
        $stages = collect($this->context()['stages'])->keyBy('key');
        $this->assertFalse($stages['inicio']['deletable']);
        $this->assertFalse($stages['fim']['deletable'], 'último fim');
        foreach (['solicitacao', 'decisao', 'aprovacao', 'conferencia'] as $key) {
            $this->assertTrue($stages[$key]['deletable'], $key);
        }

        $fields = collect($stages['solicitacao']['fields'])->keyBy('key');
        $this->assertSame(['route_condition' => 1, 'calculation' => 1], $fields['valor_total']['usedBy']);
        $this->assertSame(['field_condition' => 1], $fields['categoria']['usedBy']);
        $this->assertArrayNotHasKey('usedBy', $fields['obs'], 'sem uso, sem resumo');
        $this->assertArrayNotHasKey('parent', $fields['itens']);
        $this->assertSame('itens', $fields['item']['parent']);
        $this->assertSame('itens', $fields['qtd']['parent']);
        $this->assertSame('datagrid', $fields['itens']['type']);
    }

    public function test_the_last_human_task_and_the_last_end_are_not_deletable(): void
    {
        $context = $this->context();
        foreach ($context['stages'] as $n => $s) {
            if (in_array($s['key'], ['aprovacao', 'conferencia'], true)) {
                unset($context['stages'][$n]);
            }
        }
        $context['stages'] = array_values($context['stages']);
        $context['routes'] = [];
        $this->assertStringContainsString('última', (function () use ($context) {
            try {
                (new AiProposalValidator)->validate([['op' => 'remove_stage', 'stage' => 'solicitacao']], $context);
            } catch (AiProposalRejected $e) {
                return $e->getMessage();
            }

            return '';
        })());
    }

    // ------------------------------------------------------------ validador

    public function test_removing_the_start_the_last_end_or_a_new_stage_is_refused(): void
    {
        $this->assertStringContainsString('início', $this->rejects(['op' => 'remove_stage', 'stage' => 'inicio']));
        $this->assertStringContainsString('último', $this->rejects(['op' => 'remove_stage', 'stage' => 'fim']));
        $this->assertStringContainsString('inexistente', $this->rejects(['op' => 'remove_stage', 'stage' => 'nao_existe']));
        $this->assertStringContainsString('só a chave', $this->rejects(['op' => 'remove_stage', 'stage' => 'conferencia', 'motivo' => 'x']));
        try {
            (new AiProposalValidator)->validate([
                ['op' => 'add_stage', 'ref' => 'new:1', 'name' => 'Nova', 'type' => 'user_task', 'after' => 'solicitacao'],
                ['op' => 'remove_stage', 'stage' => 'new:1'],
            ], $this->context());
            $this->fail('devia recusar');
        } catch (AiProposalRejected $e) {
            $this->assertStringContainsString('que já existe', $e->getMessage());
        }
    }

    public function test_a_removal_cannot_coexist_with_operations_that_use_what_is_removed(): void
    {
        $remove = ['op' => 'remove_stage', 'stage' => 'conferencia'];
        foreach ([
            ['op' => 'set_route', 'from' => 'aprovacao', 'to' => 'conferencia'],
            ['op' => 'set_route', 'from' => 'conferencia', 'to' => 'fim'],
            ['op' => 'add_stage', 'ref' => 'new:1', 'name' => 'Nova', 'type' => 'user_task', 'after' => 'conferencia'],
            ['op' => 'rename_stage', 'stage' => 'conferencia', 'name' => 'Outro nome'],
            ['op' => 'add_form_field', 'stage' => 'conferencia', 'field' => ['key' => 'novo', 'label' => 'Novo', 'type' => 'textfield']],
        ] as $other) {
            try {
                (new AiProposalValidator)->validate([$remove, $other], $this->context());
                $this->fail('devia recusar: '.json_encode($other));
            } catch (AiProposalRejected $e) {
                $this->assertStringContainsString('removida nesta mesma proposta', $e->getMessage(), json_encode($other));
            }
        }
        // o mesmo vale quando a operação vem antes da remoção
        $this->expectException(AiProposalRejected::class);
        (new AiProposalValidator)->validate([['op' => 'set_route', 'from' => 'aprovacao', 'to' => 'conferencia'], $remove], $this->context());
    }

    public function test_a_field_removed_in_the_proposal_cannot_be_used_by_it(): void
    {
        $remove = ['op' => 'remove_form_field', 'stage' => 'solicitacao', 'key' => 'obs'];
        $uses = [
            ['op' => 'update_form_field', 'stage' => 'solicitacao', 'key' => 'obs', 'label' => 'Novo rótulo'],
            ['op' => 'set_route', 'from' => 'decisao', 'to' => 'aprovacao', 'condition' => ['match' => 'all', 'rules' => [['field' => 'obs', 'operator' => 'empty']]]],
            ['op' => 'add_form_field', 'stage' => 'solicitacao', 'field' => ['key' => 'novo', 'label' => 'Novo', 'type' => 'textfield', 'visible' => ['conditions' => [['field' => 'obs', 'operator' => 'isEmpty']]]]],
        ];
        foreach ($uses as $other) {
            try {
                (new AiProposalValidator)->validate([$remove, $other], $this->context());
                $this->fail('devia recusar: '.json_encode($other));
            } catch (AiProposalRejected $e) {
                $this->assertMatchesRegularExpression('/removido nesta mesma proposta|não existe/', $e->getMessage(), json_encode($other));
            }
        }
        $this->assertStringContainsString('Campo inexistente', $this->rejects(['op' => 'remove_form_field', 'stage' => 'solicitacao', 'key' => 'fantasma']));
        $this->assertStringContainsString('só a etapa e a chave', $this->rejects(['op' => 'remove_form_field', 'stage' => 'solicitacao', 'key' => 'obs', 'motivo' => 'x']));
        $this->assertStringContainsString('tarefa que já existe', $this->rejects(['op' => 'remove_form_field', 'stage' => 'decisao', 'key' => 'obs']));
    }

    // ------------------------------------------------------------ item e impacto

    public function test_removing_an_unused_field_has_no_references_and_arrives_unselected(): void
    {
        $item = $this->assess([['op' => 'remove_form_field', 'stage' => 'solicitacao', 'key' => 'obs']])[0];
        $this->assertSame(['form_field', 'removed', false], [$item['type'], $item['change'], $item['selected']]);
        $this->assertSame([], $item['preview']['references']);
        $this->assertSame([], $item['pending']);
        $this->assertSame('obs', $item['preview']['field']['key']);
        $this->assertSame('Solicitação', $item['preview']['stageName']);
        $this->assertSame(['op' => 'remove_form_field', 'stage' => 'solicitacao', 'key' => 'obs'], $item['op']);
    }

    public function test_a_field_used_only_by_a_display_rule_becomes_a_warning_and_the_proposal_goes_on(): void
    {
        $item = $this->assess([['op' => 'remove_form_field', 'stage' => 'solicitacao', 'key' => 'categoria']])[0];
        $references = $item['preview']['references'];
        $this->assertNotEmpty($references);
        $this->assertSame(['warning'], array_values(array_unique(array_column($references, 'severity'))));
        $this->assertSame('field_condition', $references[0]['kind']);
        $this->assertSame('Solicitação', $references[0]['where']);
        $this->assertNotSame('', $references[0]['text']);
        $this->assertSame($references[0]['text'], $item['pending'][0], 'a tela já escreve o rótulo "Falta decidir:"');
        $this->assertSame(['kind', 'severity', 'where', 'text'], array_keys($references[0]));
    }

    public function test_a_field_used_by_a_route_condition_or_a_formula_is_refused_listing_where(): void
    {
        // a fórmula do campo calculado cita valor_total
        $message = $this->refusal([['op' => 'remove_form_field', 'stage' => 'solicitacao', 'key' => 'valor_total']]);
        $this->assertStringContainsString('Não dá para remover isso sem quebrar o fluxo', $message);
        $this->assertStringContainsString('Remover o campo "Valor total"', $message);
        $this->assertStringContainsString('fórmula', mb_strtolower($message));

        // sem a fórmula (limpa na mesma proposta), sobra a condição da rota "Valor alto"
        $message = $this->refusal([
            ['op' => 'update_form_field', 'stage' => 'solicitacao', 'key' => 'total', 'calculation' => null],
            ['op' => 'remove_form_field', 'stage' => 'solicitacao', 'key' => 'valor_total'],
        ]);
        $this->assertStringContainsString('Valor total', $message);
        $this->assertStringNotContainsString('fórmula', mb_strtolower($message));
    }

    public function test_removing_a_middle_stage_shows_the_reconnected_routes_and_the_impact(): void
    {
        $item = $this->assess([['op' => 'remove_stage', 'stage' => 'conferencia']])[0];
        $this->assertSame(['stage', 'removed', false], [$item['type'], $item['change'], $item['selected']]);
        $this->assertSame(['stageKey' => 'conferencia', 'name' => 'Conferência', 'kind' => 'user_task'], array_intersect_key($item['preview'], array_flip(['stageKey', 'name', 'kind'])));
        $this->assertEqualsCanonicalizing(
            [['fromName' => 'Valor alto?', 'toName' => 'Fim'], ['fromName' => 'Aprovação', 'toName' => 'Fim']],
            $item['preview']['reconnect']
        );
        $this->assertIsArray($item['preview']['references']);
        foreach ($item['preview']['references'] as $r) {
            $this->assertSame('warning', $r['severity'], 'o que sobra é aviso, nunca erro');
        }
    }

    public function test_a_stage_that_is_the_target_of_the_deadline_action_cannot_be_removed(): void
    {
        app(StageService::class)->update($this->stage('aprovacao'), ['config' => ['slaValue' => 2, 'slaUnit' => 'days', 'onDue' => 'route', 'dueTargetKey' => 'conferencia']], $this->dev('designer'));
        $message = $this->refusal([['op' => 'remove_stage', 'stage' => 'conferencia']]);
        $this->assertStringContainsString('ação ao vencer o prazo', $message);
    }

    public function test_a_decision_stage_has_no_reconnection(): void
    {
        $this->assertSame([], (new AiProposalValidator)->validate([['op' => 'remove_stage', 'stage' => 'decisao']], $this->context())[0]['preview']['reconnect']);
    }

    // ------------------------------------------------------------ aplicação

    public function test_applying_a_field_removal_saves_the_form_and_one_undo_restores_everything(): void
    {
        $this->enable();
        $before = DraftSnapshot::take($this->version());
        $c = $this->ask('#mock:remove_field Tire um campo');
        $this->assertSame('proposal', $c['status'], json_encode($c));
        $item = $c['proposal']['items'][0];
        $this->assertSame(['form_field', 'removed', false], [$item['type'], $item['change'], $item['selected']]);

        $key = $item['preview']['field']['key'];
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations/'.$c['id'].'/apply', ['selectedItemIds' => [$item['id']]])->assertOk();
        $this->assertArrayNotHasKey($key, $this->fields());
        $event = DefinitionVersionEvent::where('kind', 'ai_applied')->latest('seq')->firstOrFail();
        $this->as('designer')->postJson(self::BASE.'/history/'.$event->id.'/undo')->assertOk();
        $this->assertSame($before, DraftSnapshot::take($this->version()));
        $this->assertArrayHasKey($key, $this->fields());
    }

    public function test_applying_a_stage_removal_reconnects_routes_and_one_undo_restores_stage_routes_and_form(): void
    {
        $this->enable();
        $before = DraftSnapshot::take($this->version());
        $c = $this->ask('#mock:remove_stage Tire uma etapa');
        $this->assertSame('proposal', $c['status'], json_encode($c));
        $item = $c['proposal']['items'][0];
        $this->assertSame(['stage', 'removed'], [$item['type'], $item['change']]);
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations/'.$c['id'].'/apply', ['selectedItemIds' => [$item['id']]])->assertOk()->assertJsonPath('validation.valid', true);
        $this->assertSame(0, S::where('definition_version_id', $this->version()->id)->where('stage_key', $item['preview']['stageKey'])->count());
        $this->assertFalse(FlowValidator::hasErrors((new FlowValidator)->validate(FlowGraph::load($this->version()->fresh()))));

        $event = DefinitionVersionEvent::where('kind', 'ai_applied')->latest('seq')->firstOrFail();
        $this->as('designer')->postJson(self::BASE.'/history/'.$event->id.'/undo')->assertOk();
        $this->assertSame($before, DraftSnapshot::take($this->version()));
    }

    public function test_the_mock_removal_of_a_field_used_only_by_a_display_rule_carries_a_warning(): void
    {
        $this->enable();
        $c = $this->ask('#mock:remove_field');
        $item = $c['proposal']['items'][0];
        $this->assertSame('categoria', $item['preview']['field']['key']);
        $this->assertSame('warning', $item['preview']['references'][0]['severity']);
        $this->assertNotEmpty($item['pending']);
    }

    public function test_the_conversation_is_refused_as_a_whole_when_a_removal_would_break_the_flow(): void
    {
        $this->enable();
        $ctx = $this->context();
        $created = $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => 'Tire o valor total'])->assertStatus(202);
        $conversation = AiConversation::findOrFail($created->json('id'));
        $update = app(AiAgentService::class)->interpret(['text' => 'Removo o valor total.', 'operations' => [['op' => 'remove_form_field', 'stage' => 'solicitacao', 'key' => 'valor_total']]], $ctx, AiContextBuilder::revision($this->version()));
        $update = app(AiAgentService::class)->withImpact($update, $this->version(), $this->dev('designer'));
        $this->assertSame('invalid', $update['status']);
        $this->assertSame('invalid_proposal', $update['error_code']);
        $this->assertArrayNotHasKey('proposal', $update, 'recusa por inteiro: nada para aplicar');
        $this->assertSame('preparing', $conversation->fresh()->status);
    }

    public function test_the_simulation_leaves_nothing_behind(): void
    {
        $before = DraftSnapshot::take($this->version());
        $revision = AiContextBuilder::revision($this->version());
        $this->assess([['op' => 'remove_stage', 'stage' => 'conferencia'], ['op' => 'remove_form_field', 'stage' => 'solicitacao', 'key' => 'obs']]);
        $this->refusal([['op' => 'remove_form_field', 'stage' => 'solicitacao', 'key' => 'valor_total']]);
        $this->assertSame($before, DraftSnapshot::take($this->version()));
        $this->assertSame($revision, AiContextBuilder::revision($this->version()));
        $this->assertArrayHasKey('obs', $this->fields());
    }

    public function test_the_removal_is_atomic_when_a_later_operation_fails(): void
    {
        $this->enable();
        $created = $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => 'Tire campos'])->assertStatus(202);
        $items = (new AiProposalValidator)->validate([['op' => 'remove_form_field', 'stage' => 'solicitacao', 'key' => 'obs']], $this->context());
        // um segundo item que só falha na hora de aplicar: o campo some do formulário depois de a proposta ser montada
        $items[] = ['id' => 'i2', 'selected' => false, 'pending' => [], 'type' => 'form_field', 'change' => 'removed', 'label' => 'Remover o campo "Fantasma"', 'description' => 'x',
            'preview' => ['stageKey' => 'solicitacao', 'stageName' => 'Solicitação', 'field' => ['key' => 'fantasma', 'label' => 'Fantasma', 'type' => 'textfield', 'required' => false], 'references' => []],
            'dependsOn' => [], 'op' => ['op' => 'remove_form_field', 'stage' => 'solicitacao', 'key' => 'fantasma']];
        AiConversation::whereKey($created->json('id'))->update([
            'status' => 'proposal', 'base_revision' => AiContextBuilder::revision($this->version()),
            'proposal' => json_encode(['baseRevision' => AiContextBuilder::revision($this->version()), 'summary' => 'x', 'items' => $items]),
        ]);
        $before = DraftSnapshot::take($this->version());
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations/'.$created->json('id').'/apply', ['selectedItemIds' => ['i1', 'i2']])->assertStatus(422);
        $this->assertSame($before, DraftSnapshot::take($this->version()), 'nada foi aplicado');
        $this->assertArrayHasKey('obs', $this->fields());
    }

    // ------------------------------------------------------------ repetidor

    public function test_the_agent_adds_edits_and_removes_columns_of_a_repeater(): void
    {
        $this->enable();
        $before = DraftSnapshot::take($this->version());

        $add = (new AiProposalValidator)->validate([['op' => 'add_form_field', 'stage' => 'solicitacao', 'parent' => 'itens', 'field' => ['key' => 'preco', 'label' => 'Preço', 'type' => 'currency', 'required' => true]]], $this->context())[0];
        $this->assertSame('itens', $add['preview']['field']['parent']);
        $this->assertSame('Itens', $add['preview']['field']['parentLabel']);
        $this->applyOps([$add['op']]);
        $this->assertSame('itens', collect($this->fields()['itens']['components'])->pluck('key')->first() ? 'itens' : '');
        $this->assertContains('preco', array_column((array) $this->fields()['itens']['components'], 'key'));
        $this->assertSame('currency', $this->fields()['itens.preco']['type']);

        $edit = (new AiProposalValidator)->validate([['op' => 'update_form_field', 'stage' => 'solicitacao', 'key' => 'qtd', 'label' => 'Quantidade de itens', 'required' => true]], $this->context())[0];
        $this->assertSame('itens', $edit['preview']['field']['parent']);
        $this->applyOps([$edit['op']]);
        $this->assertSame(['Quantidade de itens', true], [$this->fields()['itens.qtd']['label'], $this->fields()['itens.qtd']['validate']['required']]);

        $remove = (new AiProposalValidator)->validate([['op' => 'remove_form_field', 'stage' => 'solicitacao', 'key' => 'item']], $this->context())[0];
        $this->assertSame('itens', $remove['preview']['field']['parent']);
        $this->applyOps([$remove['op']]);
        $this->assertArrayNotHasKey('itens.item', $this->fields());
        $this->assertArrayHasKey('itens.qtd', $this->fields(), 'as outras colunas e as outras propriedades do repetidor ficam');
        $this->assertSame('Itens', $this->fields()['itens']['label']);
        $this->assertNotSame($before, DraftSnapshot::take($this->version()));
    }

    public function test_the_repeater_refuses_what_it_cannot_hold(): void
    {
        $in = fn (array $field, string $parent = 'itens') => ['op' => 'add_form_field', 'stage' => 'solicitacao', 'parent' => $parent, 'field' => $field + ['required' => false]];
        $this->assertStringContainsString('tabela informada não existe', $this->rejects($in(['key' => 'x', 'label' => 'X', 'type' => 'textfield'], 'nao_existe')));
        $this->assertStringContainsString('tabela informada não existe', $this->rejects($in(['key' => 'x', 'label' => 'X', 'type' => 'textfield'], 'obs')));
        $this->assertStringContainsString('não pode ficar dentro de uma tabela', $this->rejects($in(['key' => 'x', 'label' => 'X', 'type' => 'consent'])));
        $this->assertStringContainsString('regra de exibição nem fórmula', $this->rejects($in(['key' => 'x', 'label' => 'X', 'type' => 'textfield', 'visible' => ['conditions' => [['field' => 'obs', 'operator' => 'isEmpty']]]])));
        $this->assertStringContainsString('regra de exibição nem fórmula', $this->rejects($in(['key' => 'x', 'label' => 'X', 'type' => 'number', 'calculation' => ['number' => 1]])));
        $this->assertStringContainsString('ainda não cria campo do tipo Tabela', $this->rejects($in(['key' => 'x', 'label' => 'X', 'type' => 'datagrid'])));
        $this->assertStringContainsString('já existe', $this->rejects($in(['key' => 'qtd', 'label' => 'Qtd', 'type' => 'number'])));
        $this->assertStringContainsString('regra de exibição nem fórmula', $this->rejects(['op' => 'update_form_field', 'stage' => 'solicitacao', 'key' => 'qtd', 'visible' => ['conditions' => [['field' => 'obs', 'operator' => 'isEmpty']]]]));
        // visible e calculation de campos de primeiro nível não enxergam as colunas do repetidor
        $this->assertStringContainsString('não existe', $this->rejects(['op' => 'update_form_field', 'stage' => 'solicitacao', 'key' => 'obs', 'visible' => ['conditions' => [['field' => 'qtd', 'operator' => 'isEmpty']]]]));
    }
}
