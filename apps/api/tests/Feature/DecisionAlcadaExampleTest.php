<?php

namespace Tests\Feature;

use App\Decision\DecisionCell;
use App\Decision\DecisionDefinition;
use App\Flow\FlowBlueprint as B;
use App\Flow\FlowGraph;
use App\Flow\FlowValidator;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Models\BpmGroup;
use App\Models\DecisionEvaluation;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskProjection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/**
 * Exemplo de docs/regras-de-decisao/exemplo-alcada-de-aprovacao.md, passo a passo: a alçada do adiantamento por valor,
 * em duas faixas (decisão no fluxo) e em três níveis (grupo em "Quem executa?"), com os valores de fronteira.
 */
class DecisionAlcadaExampleTest extends TestCase
{
    use RefreshDatabase;

    private FakeFlowable $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        foreach (['FINANCEIRO' => 'Financeiro', 'TESOURARIA' => 'Tesouraria', 'GESTOR' => 'Gestor', 'DIRETORIA' => 'Diretoria'] as $key => $name) {
            BpmGroup::firstOrCreate(['key' => $key], ['name' => $name]);
        }
        $this->engine = FakeFlowable::install();
    }

    private function twoLevelRule(?array $rows = null): string
    {
        $id = $this->as('admin')->postJson('/api/v1/admin/decision-tables', [
            'name' => 'Alçada do adiantamento',
            'description' => 'Define se o adiantamento passa pelo Financeiro, conforme o valor.',
            'inputs' => [['key' => 'valor', 'label' => 'Valor', 'type' => 'currency']],
            'output' => ['key' => 'aprovacao', 'label' => 'Aprovação', 'type' => 'string'],
            'rows' => $rows ?? [
                ['id' => 'r1', 'conditions' => ['valor' => '< 5.000,00'], 'result' => 'Direto'],
                ['id' => 'r2', 'conditions' => ['valor' => '>= 5.000,00'], 'result' => 'Financeiro'],
            ],
            'defaultRow' => ['result' => 'Financeiro'],
        ])->assertCreated()->json('id');
        $this->as('admin')->postJson("/api/v1/admin/decision-tables/$id/publish")->assertOk()->assertJsonPath('publishedVersion', 1);

        return $id;
    }

    private function threeLevelRule(): string
    {
        $id = $this->as('admin')->postJson('/api/v1/admin/decision-tables', [
            'name' => 'Alçada de aprovação por valor',
            'inputs' => [['key' => 'valor', 'label' => 'Valor', 'type' => 'currency']],
            'output' => ['key' => 'nivel', 'label' => 'Nível', 'type' => 'string'],
            'rows' => [
                ['id' => 'r1', 'conditions' => ['valor' => '< 5.000,00'], 'result' => 'Gestor'],
                ['id' => 'r2', 'conditions' => ['valor' => '>= 5.000,00 e <= 100.000,00'], 'result' => 'Financeiro'],
            ],
            'defaultRow' => ['result' => 'Diretoria'],
        ])->assertCreated()->json('id');
        $this->as('admin')->postJson("/api/v1/admin/decision-tables/$id/publish")->assertOk();

        return $id;
    }

    private function test(string $id, mixed $valor)
    {
        return $this->as('admin')->postJson("/api/v1/admin/decision-tables/$id/test", ['inputs' => ['valor' => $valor]])->assertOk();
    }

    /** Fluxo "Adiantamento com alçada" do exemplo (Passo 2). */
    private function publishTwoLevelFlow(string $ruleId): void
    {
        $spec = [
            'key' => 'adiantamento_alcada', 'name' => 'Adiantamento com alçada', 'category' => 'Teste', 'prefix' => 'ADA',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'CQ'],
                ['key' => 'pedido', 'name' => 'Pedido de adiantamento', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [
                    F::number('valorAdto', 'Valor do adiantamento', ['required' => true]), F::text('justificativa', 'Justificativa'),
                ]]],
                ['key' => 'precisa_financeiro', 'name' => 'Precisa do Financeiro?', 'type' => S::EXCLUSIVE_GATEWAY, 'config' => ['decision' => [
                    'mode' => 'decision_table', 'decisionTableId' => $ruleId, 'inputs' => ['valor' => 'valorAdto'],
                ]]],
                ['key' => 'aprovacao_financeiro', 'name' => 'Aprovação do Financeiro', 'type' => S::USER_TASK, 'lane' => 'FINANCEIRO', 'form' => ['components' => [
                    F::radio('decisao', 'Decisão', ['aprovar' => 'Aprovar', 'reprovar' => 'Reprovar'], ['required' => true]), F::textarea('parecer', 'Parecer'),
                ]]],
                ['key' => 'aprovado', 'name' => 'Aprovado?', 'type' => S::EXCLUSIVE_GATEWAY],
                ['key' => 'pagamento', 'name' => 'Pagamento do adiantamento', 'type' => S::USER_TASK, 'lane' => 'TESOURARIA', 'form' => ['components' => [F::textarea('obs', 'Observação')]]],
                ['key' => 'fim_pago', 'name' => 'Adiantamento pago', 'type' => S::END],
                ['key' => 'fim_reprovado', 'name' => 'Adiantamento reprovado', 'type' => S::END],
            ],
            'transitions' => [
                ['inicio', 'pedido'], ['pedido', 'precisa_financeiro'],
                ['precisa_financeiro', 'aprovacao_financeiro', ['when' => ['match' => 'all', 'rules' => [['field' => 'decisao_precisa_financeiro', 'operator' => 'eq', 'value' => 'Financeiro']]]]],
                ['precisa_financeiro', 'pagamento', ['default' => true]],
                ['aprovacao_financeiro', 'aprovado'],
                ['aprovado', 'pagamento', ['when' => B::when(['decisao' => 'aprovar'])]],
                ['aprovado', 'fim_reprovado', ['default' => true]],
                ['pagamento', 'fim_pago'],
            ],
        ];
        $version = B::create($spec, $this->dev('designer'))->latestVersion();
        $problems = (new FlowValidator)->validate(FlowGraph::load($version));
        $this->assertSame([], array_column(array_filter($problems, fn ($p) => $p['severity'] === 'error'), 'message'));
        app(PublishService::class)->publish($version, $this->dev('publisher'));
        $this->drainOutbox();
    }

    private function openTwoLevel(float|int $valor): ProcessInstance
    {
        $before = ProcessInstance::pluck('id')->all();
        $this->engine->nextTasksOnStart = ['pedido'];
        $this->engine->nextTasksOnComplete = ['aprovacao_financeiro'];
        $this->as('cq')->withHeader('Idempotency-Key', 'k-'.Str::random(12))
            ->postJson('/api/v1/process-instances', ['flowKey' => 'adiantamento_alcada', 'data' => ['valorAdto' => $valor, 'justificativa' => 'Compra de insumos']])
            ->assertStatus(202);
        $this->drainOutbox();

        return ProcessInstance::whereNotIn('id', $before)->firstOrFail();
    }

    /** O resultado que o motor recebe para decidir o caminho (variável do gateway), na última abertura. */
    private function sentDecision(): mixed
    {
        $sent = collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn ($r) => str_ends_with($r->url(), 'service/runtime/process-instances') && $r->method() === 'POST')->last();

        return collect($sent['variables'])->pluck('value', 'name')['decisao_precisa_financeiro'] ?? null;
    }

    public function test_step_1_the_boundary_values_of_the_table_match_the_old_code(): void
    {
        $id = $this->twoLevelRule();

        foreach ([['100,00', 1, 'Direto'], ['4.999,99', 1, 'Direto'], ['5.000,00', 2, 'Financeiro'], ['120.000,00', 2, 'Financeiro']] as [$valor, $row, $result]) {
            $res = $this->test($id, $valor);
            $this->assertSame([$row, $result], [$res->json('matchedRow'), $res->json('result')], "valor $valor");
        }
        // número puro também vale (o campo Moeda entrega número)
        $this->assertSame('Direto', $this->test($id, 4999.99)->json('result'));
        $this->assertSame('Financeiro', $this->test($id, 5000)->json('result'));
    }

    public function test_a_thousands_dot_without_a_comma_is_refused_instead_of_read_as_a_decimal(): void
    {
        $body = fn (string $condition) => [
            'name' => 'Alçada ambígua '.Str::random(4),
            'inputs' => [['key' => 'valor', 'label' => 'Valor', 'type' => 'currency']],
            'output' => ['key' => 'saida', 'label' => 'Aprovação', 'type' => 'string'],
            'rows' => [['id' => 'r1', 'conditions' => ['valor' => $condition], 'result' => 'Direto']],
            'defaultRow' => ['result' => 'Financeiro'],
        ];

        foreach (['<= 100.000' => '100.000', '> 20.000' => '20.000', '5.000' => '5.000', '>= 1.234 e < 5.000' => '1.234'] as $condition => $shown) {
            $res = $this->as('admin')->postJson('/api/v1/admin/decision-tables', $body($condition))->assertStatus(422);
            $this->assertStringContainsString("Linha 1, Valor: Número ambíguo: \"$shown\". Para o valor inteiro, escreva $shown,00 ou ".str_replace('.', '', $shown).'.', $res->json('errors')['rows.0.conditions.valor'][0], $condition);
        }
        // as formas sem ambiguidade continuam valendo
        foreach (['<= 100.000,00', '> 20000', '>= 1234.5', '< 1.234,5', '= 12.345.678,90', '> 0.5'] as $condition) {
            $this->as('admin')->postJson('/api/v1/admin/decision-tables', $body($condition))->assertCreated();
        }
        // também em "número", e o resultado de texto não é afetado ("Importação 1.000" é texto)
        $text = $body('= Lote 5.000');
        $text['inputs'][0]['type'] = 'string';
        $text['name'] = 'Texto com ponto';
        $this->as('admin')->postJson('/api/v1/admin/decision-tables', $text)->assertCreated();
    }

    public function test_a_rule_already_published_with_an_ambiguous_condition_keeps_being_evaluated_as_before_but_cannot_be_published_again(): void
    {
        $this->assertSame([[['op' => '>', 'value' => 20.0]]], DecisionCell::parse('> 20.000', 'currency'), 'regra já publicada: avaliada como sempre');
        $problems = DecisionDefinition::publishProblems([
            'inputs' => [['key' => 'valor', 'label' => 'Valor', 'type' => 'currency']],
            'rows' => [['id' => 'r1', 'conditions' => ['valor' => '> 20.000'], 'result' => 'X']],
            'defaultRow' => ['result' => 'Y'],
        ]);
        $this->assertSame(['Linha 1, Valor: Número ambíguo: "20.000". Para o valor inteiro, escreva 20.000,00 ou 20000.'], $problems);
    }

    public function test_step_1_an_empty_value_falls_to_the_safe_default_row(): void
    {
        $id = $this->twoLevelRule();

        $res = $this->as('admin')->postJson("/api/v1/admin/decision-tables/$id/test", ['inputs' => ['valor' => '']]);
        $this->assertSame(200, $res->status(), $res->getContent());
        $this->assertSame('default', $res->json('matchedRow'));
        $this->assertSame('Financeiro', $res->json('result'));
    }

    public function test_steps_2_and_3_the_flow_decides_by_the_published_rule(): void
    {
        $id = $this->twoLevelRule();
        $this->publishTwoLevelFlow($id);

        $small = $this->openTwoLevel(800);
        $this->assertSame('Direto', $this->sentDecision());
        $eval = DecisionEvaluation::where('process_instance_id', $small->id)->sole();
        $this->assertSame([1, 1, 'Direto', 'gateway'], [$eval->version, $eval->row_number, $eval->result, $eval->kind]);

        $big = $this->openTwoLevel(12000);
        $this->assertSame('Financeiro', $this->sentDecision());
        $eval = DecisionEvaluation::where('process_instance_id', $big->id)->sole();
        $this->assertSame([1, 2, 'Financeiro', 'gateway'], [$eval->version, $eval->row_number, $eval->result, $eval->kind]);
        $this->assertSame('FINANCEIRO', TaskProjection::where('process_instance_id', $big->id)->where('stage_key', 'aprovacao_financeiro')->sole()->candidate_group);
    }

    public function test_step_4_changing_the_range_does_not_republish_the_flow(): void
    {
        $id = $this->twoLevelRule();
        $this->publishTwoLevelFlow($id);
        $first = $this->openTwoLevel(7000);
        $flowVersions = ProcessInstance::sole()->catalog->versions()->count();

        $this->as('admin')->putJson("/api/v1/admin/decision-tables/$id/draft", [
            'name' => 'Alçada do adiantamento',
            'inputs' => [['key' => 'valor', 'label' => 'Valor', 'type' => 'currency']],
            'output' => ['key' => 'aprovacao', 'label' => 'Aprovação', 'type' => 'string'],
            'rows' => [
                ['id' => 'r1', 'conditions' => ['valor' => '< 10.000,00'], 'result' => 'Direto'],
                ['id' => 'r2', 'conditions' => ['valor' => '>= 10.000,00'], 'result' => 'Financeiro'],
            ],
            'defaultRow' => ['result' => 'Financeiro'],
        ])->assertOk();
        $this->assertSame('Direto', $this->as('admin')->postJson("/api/v1/admin/decision-tables/$id/test", ['inputs' => ['valor' => '9.999,99'], 'useDraft' => true])->json('result'));
        $this->assertSame('Financeiro', $this->as('admin')->postJson("/api/v1/admin/decision-tables/$id/test", ['inputs' => ['valor' => '10.000,00'], 'useDraft' => true])->json('result'));
        $this->as('admin')->postJson("/api/v1/admin/decision-tables/$id/publish")->assertOk()->assertJsonPath('publishedVersion', 2);

        $second = $this->openTwoLevel(7000);
        $this->assertSame('Direto', $this->sentDecision(), 'a v2 vale para quem ainda vai decidir');
        $this->assertSame(2, DecisionEvaluation::where('process_instance_id', $second->id)->sole()->version);
        $this->assertSame(1, DecisionEvaluation::where('process_instance_id', $first->id)->sole()->version, 'quem já decidiu guarda a v1');
        $this->assertSame($flowVersions, $second->catalog->versions()->count(), 'o fluxo não foi publicado de novo');
    }

    public function test_the_three_level_variant_changes_the_group_of_the_same_stage(): void
    {
        $id = $this->threeLevelRule();
        $spec = [
            'key' => 'adiantamento_niveis', 'name' => 'Adiantamento em três níveis', 'category' => 'Teste', 'prefix' => 'ADN',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'CQ'],
                ['key' => 'pedido', 'name' => 'Pedido de adiantamento', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::number('valorAdto', 'Valor do adiantamento', ['required' => true])]]],
                ['key' => 'aprovacao', 'name' => 'Aprovação', 'type' => S::USER_TASK, 'lane' => 'GESTOR', 'config' => ['assignment' => [
                    'mode' => 'decision_table', 'decisionTableId' => $id, 'fallbackGroup' => 'GESTOR', 'inputs' => ['valor' => 'valorAdto'],
                    'resultGroupMap' => ['Gestor' => 'GESTOR', 'Financeiro' => 'FINANCEIRO', 'Diretoria' => 'DIRETORIA'],
                ]], 'form' => ['components' => [F::textarea('parecer', 'Parecer')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'pedido'], ['pedido', 'aprovacao'], ['aprovacao', 'fim']],
        ];
        app(PublishService::class)->publish(B::create($spec, $this->dev('designer'))->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();

        // fronteiras do exemplo: acima de 100.000,00 e qualquer valor fora das faixas caem na linha padrão (Diretoria)
        foreach ([[100.0, 'GESTOR'], [4999.99, 'GESTOR'], [5000, 'FINANCEIRO'], [100000, 'FINANCEIRO'], [100000.01, 'DIRETORIA'], [250000, 'DIRETORIA']] as [$valor, $group]) {
            $before = ProcessInstance::pluck('id')->all();
            $this->engine->nextTasksOnStart = ['pedido'];
            $this->engine->nextTasksOnComplete = ['aprovacao'];
            $this->as('cq')->withHeader('Idempotency-Key', 'k-'.Str::random(12))
                ->postJson('/api/v1/process-instances', ['flowKey' => 'adiantamento_niveis', 'data' => ['valorAdto' => $valor]])->assertStatus(202);
            $this->drainOutbox();
            $instance = ProcessInstance::whereNotIn('id', $before)->firstOrFail();
            $this->assertSame($group, TaskProjection::where('process_instance_id', $instance->id)->where('stage_key', 'aprovacao')->sole()->candidate_group, "valor $valor");
        }
    }
}
