<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint as B;
use App\Flow\FlowGraph;
use App\Flow\FlowValidator;
use App\Flow\PublishService;
use App\Flow\StageService;
use App\Forms\FormioBuilder as F;
use App\Models\AuditEvent;
use App\Models\DecisionEvaluation;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskProjection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** N13: regras de decisão editáveis, versões publicadas e uso em "Quem executa?" e em gateways. */
class DecisionTableTest extends TestCase
{
    use RefreshDatabase;

    private FakeFlowable $engine;

    /** @return array<string,mixed> */
    private function body(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Nível de aprovação',
            'description' => 'Quem aprova conforme o valor',
            'inputs' => [['key' => 'valor', 'label' => 'Valor', 'type' => 'number'], ['key' => 'categoria', 'label' => 'Categoria', 'type' => 'string']],
            'output' => ['key' => 'nivel', 'label' => 'Nível de aprovação', 'type' => 'string'],
            'rows' => [
                ['id' => 'r1', 'conditions' => ['valor' => '<= 5000', 'categoria' => null], 'result' => 'Gestor'],
                ['id' => 'r2', 'conditions' => ['valor' => '> 20000', 'categoria' => '= Importação'], 'result' => 'Diretoria'],
                ['id' => 'r3', 'conditions' => ['valor' => '> 20000', 'categoria' => null], 'result' => 'Gerência'],
            ],
            'defaultRow' => ['result' => 'Gerência'],
        ];
    }

    private function ensureIdentity(): void
    {
        if (! User::where('username', 'admin')->exists()) {
            $this->seedIdentity();
        }
    }

    private function createTable(array $overrides = [], bool $publish = true): string
    {
        $this->ensureIdentity();
        $id = $this->as('admin')->postJson('/api/v1/admin/decision-tables', $this->body($overrides))->assertCreated()->json('id');
        if ($publish) {
            $this->as('admin')->postJson("/api/v1/admin/decision-tables/$id/publish")->assertOk();
        }

        return $id;
    }

    public function test_only_process_managers_reach_the_routes(): void
    {
        $this->seedIdentity();
        $this->as('cq')->getJson('/api/v1/admin/decision-tables')->assertForbidden();
        $this->as('designer')->getJson('/api/v1/admin/decision-tables')->assertForbidden();
        $this->as('gestor')->getJson('/api/v1/admin/decision-tables')->assertOk();
    }

    public function test_create_draft_publish_and_versions(): void
    {
        $id = $this->createTable([], false);

        $detail = $this->as('admin')->getJson("/api/v1/admin/decision-tables/$id")->assertOk();
        $detail->assertJsonPath('hasDraft', true)->assertJsonPath('draftVersion', 1)->assertJsonPath('publishedVersion', null);
        $this->assertSame(['Gestor', 'Diretoria', 'Gerência'], $detail->json('results'));

        $diff = $this->as('admin')->getJson("/api/v1/admin/decision-tables/$id/publish-diff")->assertOk();
        $diff->assertJsonPath('fromVersion', null)->assertJsonPath('toVersion', 1)->assertJsonPath('isValid', true);
        $this->assertCount(3, $diff->json('changes'));

        $this->as('admin')->postJson("/api/v1/admin/decision-tables/$id/publish")->assertOk()
            ->assertJsonPath('publishedVersion', 1)->assertJsonPath('hasDraft', false)->assertJsonPath('published.version', 1);

        // segunda versão: edita o rascunho a partir da publicada
        $edited = $this->body(['rows' => [
            ['id' => 'r1', 'conditions' => ['valor' => '<= 8000', 'categoria' => null], 'result' => 'Gestor'],
            ['id' => 'r2', 'conditions' => ['valor' => '> 20000', 'categoria' => '= Importação'], 'result' => 'Diretoria'],
        ]]);
        $this->as('admin')->putJson("/api/v1/admin/decision-tables/$id/draft", $edited)->assertOk()->assertJsonPath('draftVersion', 2)->assertJsonPath('publishedVersion', 1);
        $diff = $this->as('admin')->getJson("/api/v1/admin/decision-tables/$id/publish-diff")->assertOk();
        $changes = collect($diff->json('changes'));
        $this->assertSame('modified', $changes->firstWhere('row', 1)['type']);
        $this->assertSame('Valor: <= 5000 → <= 8000', $changes->firstWhere('row', 1)['description']);
        $this->assertSame('removed', $changes->firstWhere('type', 'removed')['type']);

        // o rascunho não muda a versão publicada
        $this->as('admin')->postJson("/api/v1/admin/decision-tables/$id/test", ['inputs' => ['valor' => 7000], 'useDraft' => false])->assertOk()->assertJsonPath('result', 'Gerência');
        $this->as('admin')->postJson("/api/v1/admin/decision-tables/$id/test", ['inputs' => ['valor' => 7000], 'useDraft' => true])->assertOk()->assertJsonPath('result', 'Gestor');

        $this->as('admin')->postJson("/api/v1/admin/decision-tables/$id/publish")->assertOk()->assertJsonPath('publishedVersion', 2);
        $this->as('admin')->getJson("/api/v1/admin/decision-tables/$id/versions")->assertOk()->assertJsonPath('data.0.version', 2)->assertJsonPath('data.1.version', 1);
        $old = $this->as('admin')->getJson("/api/v1/admin/decision-tables/$id/versions/1")->assertOk();
        $this->assertCount(3, $old->json('rows'));
    }

    public function test_publishing_requires_a_default_result_and_valid_conditions(): void
    {
        $this->seedIdentity();
        $id = $this->as('admin')->postJson('/api/v1/admin/decision-tables', $this->body(['defaultRow' => ['result' => '']]))->assertCreated()->json('id');

        $this->as('admin')->getJson("/api/v1/admin/decision-tables/$id/publish-diff")->assertOk()->assertJsonPath('isValid', false);
        $this->as('admin')->postJson("/api/v1/admin/decision-tables/$id/publish")->assertStatus(422);

        $bad = $this->body(['rows' => [['id' => 'x', 'conditions' => ['valor' => '> abc'], 'result' => 'A']]]);
        $res = $this->as('admin')->putJson("/api/v1/admin/decision-tables/$id/draft", $bad)->assertStatus(422);
        $this->assertSame(['Linha 1, Valor: "abc" não é um número válido.'], $res->json('errors')['rows.0.conditions.valor']);
        $unknown = $this->body(['rows' => [['id' => 'x', 'conditions' => ['fantasma' => '= 1'], 'result' => 'A']]]);
        $this->as('admin')->putJson("/api/v1/admin/decision-tables/$id/draft", $unknown)->assertStatus(422);
    }

    public function test_test_endpoint_returns_the_matched_row_and_the_ones_that_would_also_match(): void
    {
        $id = $this->createTable();

        $r = $this->as('admin')->postJson("/api/v1/admin/decision-tables/$id/test", ['inputs' => ['valor' => 25000, 'categoria' => 'Importação']])->assertOk();
        $r->assertJsonPath('matchedRow', 2)->assertJsonPath('matchedRowId', 'r2')->assertJsonPath('result', 'Diretoria')->assertJsonPath('alsoMatchedRows', [3]);
        $this->assertSame('A linha 2 casou: Valor > 20.000 e Categoria = Importação. A linha 3 também casaria, mas vale a de cima.', $r->json('message'));

        $d = $this->as('admin')->postJson("/api/v1/admin/decision-tables/$id/test", ['inputs' => ['valor' => 10000, 'categoria' => 'Nacional']])->assertOk();
        $d->assertJsonPath('matchedRow', 'default')->assertJsonPath('result', 'Gerência');

        $this->as('admin')->postJson("/api/v1/admin/decision-tables/$id/test", ['inputs' => ['valor' => 'abc']])->assertStatus(422);
    }

    public function test_table_names_are_unique(): void
    {
        $this->createTable();
        $this->as('admin')->postJson('/api/v1/admin/decision-tables', $this->body(['name' => 'nível de aprovação']))->assertStatus(422)
            ->assertJsonPath('errors.name.0', 'Já existe uma regra com este nome.');
    }

    /** Fluxo: abertura (valor, categoria) → aprovar (grupo vindo da regra) → fim. */
    private function publishAssignmentFlow(string $tableId): void
    {
        $spec = [
            'key' => 'compras', 'name' => 'Compras', 'category' => 'Teste', 'prefix' => 'CMP',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'CQ'],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::number('valor_total', 'Valor total'), F::text('categoria_compra', 'Categoria')]]],
                ['key' => 'aprovar', 'name' => 'Aprovar', 'type' => S::USER_TASK, 'lane' => 'SUP', 'config' => ['assignment' => [
                    'mode' => 'decision_table', 'decisionTableId' => $tableId, 'fallbackGroup' => 'SUP',
                    'inputs' => ['valor' => 'valor_total', 'categoria' => 'categoria_compra'],
                    'resultGroupMap' => ['Gestor' => 'CQ', 'Diretoria' => 'COMITE', 'Gerência' => 'GEF'],
                ]], 'form' => ['components' => [F::textarea('parecer', 'Parecer')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'aprovar'], ['aprovar', 'fim']],
        ];
        $version = B::create($spec, $this->dev('designer'))->latestVersion();
        $this->engine = FakeFlowable::install();
        app(PublishService::class)->publish($version, $this->dev('publisher'));
        $this->drainOutbox();
        $this->engine->nextTasksOnStart = ['abrir'];
        $this->engine->nextTasksOnComplete = ['aprovar'];
    }

    private function open(array $data): ProcessInstance
    {
        $before = ProcessInstance::pluck('id')->all();
        $this->as('cq')->withHeader('Idempotency-Key', 'k-'.Str::random(12))->postJson('/api/v1/process-instances', ['flowKey' => 'compras', 'data' => $data])->assertStatus(202);
        $this->drainOutbox();

        return ProcessInstance::whereNotIn('id', $before)->firstOrFail();
    }

    public function test_assignment_uses_the_published_version_and_records_it_on_the_request(): void
    {
        $id = $this->createTable();
        $this->publishAssignmentFlow($id);

        $instance = $this->open(['valor_total' => 25000, 'categoria_compra' => 'Importação']);

        $task = TaskProjection::where('stage_key', 'aprovar')->sole();
        $this->assertSame('COMITE', $task->candidate_group);
        $eval = DecisionEvaluation::where('process_instance_id', $instance->id)->sole();
        $this->assertSame([1, 2, 'Diretoria', 'assignment'], [$eval->version, $eval->row_number, $eval->result, $eval->kind]);

        $event = collect($this->as('admin')->getJson("/api/v1/process-instances/{$instance->id}/timeline")->assertOk()->json('data'))->firstWhere('type', 'decision_table.evaluated');
        $this->assertSame('Regra de decisão aplicada: Diretoria', $event['title']);
        $this->assertSame('Nível de aprovação · v1, linha 2', $event['detail']);
        $this->assertSame('Entradas: Valor = 25.000 · Categoria = Importação → Nível de aprovação = Diretoria', $event['data']['summary']);

        // mudar a tabela não exige republicar o fluxo: a v2 vale para quem ainda vai decidir, a v1 fica no que já decidiu
        $this->as('admin')->putJson("/api/v1/admin/decision-tables/$id/draft", $this->body(['rows' => [], 'defaultRow' => ['result' => 'Gestor']]))->assertOk();
        $this->as('admin')->postJson("/api/v1/admin/decision-tables/$id/publish")->assertOk();
        $this->engine->nextTasksOnStart = ['abrir'];
        $this->engine->nextTasksOnComplete = ['aprovar'];
        $second = $this->open(['valor_total' => 25000, 'categoria_compra' => 'Importação']);
        $this->assertSame('CQ', TaskProjection::where('process_instance_id', $second->id)->where('stage_key', 'aprovar')->sole()->candidate_group);
        $this->assertSame(2, DecisionEvaluation::where('process_instance_id', $second->id)->sole()->version);
        $this->assertSame(1, DecisionEvaluation::where('process_instance_id', $instance->id)->sole()->version);
        $this->assertSame(2, AuditEvent::where('action', 'decision_table.evaluated')->count());
    }

    public function test_unmapped_result_falls_to_the_contingency_group(): void
    {
        $id = $this->createTable();
        $this->publishAssignmentFlow($id);
        $this->as('admin')->putJson("/api/v1/admin/decision-tables/$id/draft", $this->body(['defaultRow' => ['result' => 'Presidência']]))->assertOk();
        $this->as('admin')->postJson("/api/v1/admin/decision-tables/$id/publish")->assertOk();

        $instance = $this->open(['valor_total' => 10000, 'categoria_compra' => 'Nacional']);

        $this->assertSame('SUP', TaskProjection::where('process_instance_id', $instance->id)->where('stage_key', 'aprovar')->sole()->candidate_group);
        $this->assertSame(1, AuditEvent::where('action', 'task.assignment_fallback')->where('data->reason', 'decision_result_unmapped')->count());
    }

    public function test_flow_validation_requires_a_published_table_inputs_and_a_group_per_result(): void
    {
        $id = $this->createTable([], false); // só rascunho
        $this->ensureIdentity();
        $spec = fn (array $assignment) => [
            'key' => 'val', 'name' => 'Val', 'category' => 'Teste', 'prefix' => 'VAL',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::number('valor_total', 'Valor total'), F::text('cpf', 'CPF')]]],
                ['key' => 'aprovar', 'name' => 'Aprovar', 'type' => S::USER_TASK, 'lane' => 'SUP', 'config' => ['assignment' => $assignment], 'form' => ['components' => [F::textarea('parecer', 'Parecer')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'aprovar'], ['aprovar', 'fim']],
        ];
        // B::create recusa o fluxo inválido com os problemas na mensagem
        $problems = function (array $assignment) use ($spec): string {
            ProcessCatalog::query()->delete();
            try {
                B::create($spec($assignment), $this->dev('designer'));

                return '';
            } catch (\RuntimeException $e) {
                return $e->getMessage();
            }
        };
        $base = ['mode' => 'decision_table', 'decisionTableId' => $id, 'fallbackGroup' => 'SUP'];

        $this->assertStringContainsString('ainda não tem versão publicada', $problems($base));
        $this->as('admin')->postJson("/api/v1/admin/decision-tables/$id/publish")->assertOk();
        $this->assertStringContainsString('escolha de qual campo vem "Categoria"', $problems($base + ['inputs' => ['valor' => 'valor_total']]));
        $inputs = ['valor' => 'valor_total', 'categoria' => 'valor_total'];
        $this->assertStringContainsString('escolha o grupo do resultado "Diretoria"', $problems($base + ['inputs' => $inputs, 'resultGroupMap' => ['Gestor' => 'CQ']]));
        $this->assertSame('', $problems($base + ['inputs' => $inputs, 'resultGroupMap' => ['Gestor' => 'CQ', 'Diretoria' => 'COMITE', 'Gerência' => 'GEF']]));
    }

    private function gatewayDraft(): ProcessDefinitionVersion
    {
        $id = $this->createTable();
        $this->ensureIdentity();
        $virtual = 'decisao_decidir';
        $spec = [
            'key' => 'compras', 'name' => 'Compras', 'category' => 'Teste', 'prefix' => 'CMP',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::number('valor_total', 'Valor total'), F::text('categoria_compra', 'Categoria')]]],
                ['key' => 'decidir', 'name' => 'Decidir nível', 'type' => S::EXCLUSIVE_GATEWAY, 'config' => ['decision' => ['mode' => 'decision_table', 'decisionTableId' => $id, 'inputs' => ['valor' => 'valor_total', 'categoria' => 'categoria_compra']]]],
                ['key' => 'diretoria', 'name' => 'Diretoria', 'type' => S::USER_TASK, 'lane' => 'COMITE', 'form' => ['components' => [F::textarea('p1', 'Parecer')]]],
                ['key' => 'gerencia', 'name' => 'Gerência', 'type' => S::USER_TASK, 'lane' => 'GEF', 'form' => ['components' => [F::textarea('p2', 'Parecer')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [
                ['inicio', 'abrir'], ['abrir', 'decidir'],
                ['decidir', 'diretoria', ['when' => ['match' => 'all', 'rules' => [['field' => $virtual, 'operator' => 'eq', 'value' => 'Diretoria']]]]],
                ['decidir', 'gerencia', ['default' => true]],
                ['diretoria', 'fim'], ['gerencia', 'fim'],
            ],
        ];

        return B::create($spec, $this->dev('designer'))->latestVersion();
    }

    public function test_gateway_without_a_selected_rule_opens_but_fails_publication_validation(): void
    {
        $version = $this->gatewayDraft();
        $stage = S::where('definition_version_id', $version->id)->where('stage_key', 'decidir')->sole();
        $stage->update(['config' => ['decision' => ['mode' => 'decision_table']]]);

        // SQLite aceita a string vazia que o PostgreSQL recusa em uma coluna UUID.
        DB::listen(function ($query) {
            if (str_contains($query->sql, 'decision_table')) {
                $this->assertNotContains('', $query->bindings);
            }
        });
        $this->as('designer')->getJson('/api/v1/definitions/compras/versions/1')
            ->assertOk()->assertJsonPath('virtualFields.0.values', []);

        $problems = (new FlowValidator)->validate(FlowGraph::load($version));
        $this->assertContains('decision_table', array_column($problems, 'code'));
    }

    public function test_gateway_sends_the_result_as_a_variable_and_the_timeline_shows_the_rule_when_the_path_is_taken(): void
    {
        $version = $this->gatewayDraft();
        $virtual = 'decisao_decidir';
        $problems = (new FlowValidator)->validate(FlowGraph::load($version));
        $this->assertSame([], array_column(array_filter($problems, fn ($p) => $p['severity'] === 'error'), 'message'));
        $this->engine = FakeFlowable::install();
        app(PublishService::class)->publish($version, $this->dev('publisher'));
        $this->drainOutbox();
        $this->engine->nextTasksOnStart = ['abrir'];
        $this->engine->nextTasksOnComplete = ['diretoria'];

        $instance = $this->open(['valor_total' => 25000, 'categoria_compra' => 'Importação']);

        $sent = collect(Http::recorded())->map(fn ($pair) => $pair[0])->first(fn ($r) => str_ends_with($r->url(), 'service/runtime/process-instances') && $r->method() === 'POST');
        $variables = collect($sent['variables'])->pluck('value', 'name');
        $this->assertSame('Diretoria', $variables[$virtual]);
        $this->assertSame(25000, $variables['valor_total']);

        $this->assertSame(1, DecisionEvaluation::where('process_instance_id', $instance->id)->count());
        $this->assertNotNull(DecisionEvaluation::where('process_instance_id', $instance->id)->sole()->applied_at);
        $event = collect($this->as('admin')->getJson("/api/v1/process-instances/{$instance->id}/timeline")->json('data'))->firstWhere('type', 'decision_table.evaluated');
        $this->assertSame('Regra de decisão aplicada: Diretoria', $event['title']);
        $this->assertSame('gateway', AuditEvent::where('action', 'decision_table.evaluated')->sole()->data['kind']);
    }

    public function test_usages_list_flow_and_stage_names(): void
    {
        $id = $this->createTable();
        $this->publishAssignmentFlow($id);

        $usedIn = $this->as('admin')->getJson("/api/v1/admin/decision-tables/$id")->assertOk()->json('usedIn');
        $this->assertSame([['flowKey' => 'compras', 'flowName' => 'Compras', 'stageKey' => 'aprovar', 'stageName' => 'Aprovar', 'stageType' => 'user_task']], $usedIn);
        $this->as('admin')->getJson('/api/v1/admin/decision-tables')->assertOk()->assertJsonPath('data.0.usedInFlowsCount', 1)->assertJsonPath('data.0.columnsSummary', 'Valor, Categoria → Nível de aprovação');
        $this->as('admin')->getJson("/api/v1/admin/decision-tables/$id/usages")->assertOk()->assertJsonPath('data.0.stageName', 'Aprovar');
    }

    public function test_delete_removes_a_never_published_unused_rule_and_audits_the_name(): void
    {
        $this->ensureIdentity();
        $id = $this->createTable([], false);

        $this->as('designer')->deleteJson("/api/v1/admin/decision-tables/$id")->assertForbidden();
        $this->as('admin')->deleteJson("/api/v1/admin/decision-tables/$id")->assertNoContent();

        $this->as('admin')->getJson("/api/v1/admin/decision-tables/$id")->assertNotFound();
        $event = AuditEvent::where('action', 'decision_table.deleted')->sole();
        $this->assertSame('Nível de aprovação', $event->data['name'] ?? null);
        $this->assertArrayNotHasKey('rows', $event->data ?? [], 'a auditoria não guarda o conteúdo das linhas');
    }

    public function test_delete_published_rule_is_refused(): void
    {
        $id = $this->createTable();

        $this->as('admin')->deleteJson("/api/v1/admin/decision-tables/$id")
            ->assertStatus(409)
            ->assertJsonPath('code', 'decision_table_not_deletable')
            ->assertJsonPath('detail', 'Esta regra já foi publicada ou está em uso e não pode ser apagada.');
        $this->as('admin')->getJson("/api/v1/admin/decision-tables/$id")->assertOk();
    }

    public function test_delete_rule_used_by_a_draft_stage_is_refused(): void
    {
        $this->ensureIdentity();
        $id = $this->createTable([], false);
        // o blueprint valida o rascunho e barra a regra não publicada: o vínculo nasce depois, pela edição
        $version = B::create([
            'key' => 'compras_rascunho', 'name' => 'Compras rascunho', 'category' => 'Teste', 'prefix' => 'CMR',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'CQ'],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::number('valor_total', 'Valor total'), F::text('categoria_compra', 'Categoria')]]],
                ['key' => 'aprovar', 'name' => 'Aprovar', 'type' => S::USER_TASK, 'lane' => 'SUP', 'form' => ['components' => [F::textarea('parecer', 'Parecer')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'aprovar'], ['aprovar', 'fim']],
        ], $this->dev('designer'))->latestVersion();
        $stage = S::where('definition_version_id', $version->id)->where('stage_key', 'aprovar')->firstOrFail();
        app(StageService::class)->update($stage, ['config' => [...(array) $stage->config, 'assignment' => [
            'mode' => 'decision_table', 'decisionTableId' => $id, 'fallbackGroup' => 'SUP',
            'inputs' => ['valor' => 'valor_total', 'categoria' => 'categoria_compra'],
        ]]], $this->dev('designer'));

        $this->as('admin')->deleteJson("/api/v1/admin/decision-tables/$id")
            ->assertStatus(409)
            ->assertJsonPath('code', 'decision_table_not_deletable');
    }
}
