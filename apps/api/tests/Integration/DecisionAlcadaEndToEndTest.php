<?php

namespace Tests\Integration;

use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Models\BpmGroup;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskProjection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Exemplo "alçada do adiantamento" (docs/regras-de-decisao) contra um Flowable REST REAL: o resultado da regra viaja como
 * variável do gateway e o motor escolhe o caminho; em "Quem executa?" o grupo da tarefa vem da regra.
 * Executar com: FLOWABLE_IT_URL=... FLOWABLE_IT_USER=... FLOWABLE_IT_PASSWORD=... php artisan test --testsuite=Integration
 */
#[Group('flowable')]
class DecisionAlcadaEndToEndTest extends TestCase
{
    use RefreshDatabase;

    private string $instanceId;

    protected function setUp(): void
    {
        parent::setUp();
        if (! getenv('FLOWABLE_IT_URL')) {
            $this->markTestSkipped('Defina FLOWABLE_IT_URL para rodar contra um Flowable REST real.');
        }
        config([
            'bpm.engine.base_url' => rtrim((string) getenv('FLOWABLE_IT_URL'), '/'),
            'bpm.engine.username' => getenv('FLOWABLE_IT_USER'),
            'bpm.engine.password' => getenv('FLOWABLE_IT_PASSWORD'),
        ]);
        $this->seedIdentity();
        foreach (['FINANCEIRO', 'TESOURARIA', 'GESTOR', 'DIRETORIA'] as $key) {
            BpmGroup::firstOrCreate(['key' => $key], ['name' => Str::title($key)]);
            User::create([
                'username' => 'alc_'.Str::lower($key), 'name' => Str::title($key), 'email' => Str::lower($key).'@bpm.btech.local',
                'roles' => ['Bpm.Initiator', 'Bpm.TaskWorker'], 'groups' => [$key], 'is_active' => true, 'auth_source' => User::SOURCE_DEMO,
            ]);
        }
    }

    private function rule(string $name, array $rows, string $default, string $output): string
    {
        $id = $this->as('admin')->postJson('/api/v1/admin/decision-tables', [
            'name' => $name,
            'inputs' => [['key' => 'valor', 'label' => 'Valor', 'type' => 'currency']],
            'output' => ['key' => 'saida', 'label' => $output, 'type' => 'string'],
            'rows' => $rows,
            'defaultRow' => ['result' => $default],
        ])->assertCreated()->json('id');
        $this->as('admin')->postJson("/api/v1/admin/decision-tables/$id/publish")->assertOk();

        return $id;
    }

    private function publish(array $spec): void
    {
        $version = B::create($spec, $this->dev('designer'))->latestVersion();
        app(PublishService::class)->publish($version, $this->dev('publisher'));
        $this->drainOutbox();
        $this->assertNotNull($version->fresh()->engine_definition_id, 'Deploy não confirmado');
    }

    private function open(string $flowKey, float|int $valor): void
    {
        $response = $this->as('cq')->withHeader('Idempotency-Key', 'it-'.Str::random(10))
            ->postJson('/api/v1/process-instances', ['flowKey' => $flowKey, 'data' => ['valorAdto' => $valor]]);
        $this->assertSame(202, $response->status(), $response->getContent());
        $this->instanceId = $response->json('instance.id');
        $this->drainOutbox();
    }

    private function task(string $stageKey): TaskProjection
    {
        $task = TaskProjection::where('process_instance_id', $this->instanceId)->where('stage_key', $stageKey)
            ->whereIn('status', [TaskProjection::OPEN, TaskProjection::CLAIMED])->latest('created_at')->first();
        $this->assertNotNull($task, "Tarefa $stageKey não está aberta. Abertas: ".TaskProjection::where('process_instance_id', $this->instanceId)->whereIn('status', TaskProjection::ACTIVE)->pluck('stage_key')->implode(', '));

        return $task;
    }

    private function complete(string $user, string $stageKey, array $data = []): void
    {
        $task = $this->task($stageKey);
        $response = $this->as($user)->withHeader('Idempotency-Key', 'it-'.Str::random(12))->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => $data, 'rowVersion' => $task->row_version]);
        $this->assertSame(202, $response->status(), "Falha ao concluir $stageKey: ".$response->getContent());
        $this->drainOutbox();
    }

    private function twoLevelFlow(string $ruleId): void
    {
        $this->publish([
            'key' => 'adto_alcada', 'name' => 'Adiantamento com alçada', 'category' => 'Teste', 'prefix' => 'ADA',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'CQ'],
                ['key' => 'pedido', 'name' => 'Pedido de adiantamento', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::number('valorAdto', 'Valor do adiantamento', ['required' => true])]]],
                ['key' => 'precisa_financeiro', 'name' => 'Precisa do Financeiro?', 'type' => S::EXCLUSIVE_GATEWAY, 'config' => ['decision' => ['mode' => 'decision_table', 'decisionTableId' => $ruleId, 'inputs' => ['valor' => 'valorAdto']]]],
                ['key' => 'aprovacao_financeiro', 'name' => 'Aprovação do Financeiro', 'type' => S::USER_TASK, 'lane' => 'FINANCEIRO', 'form' => ['components' => [F::radio('decisao', 'Decisão', ['aprovar' => 'Aprovar', 'reprovar' => 'Reprovar'], ['required' => true])]]],
                ['key' => 'aprovado', 'name' => 'Aprovado?', 'type' => S::EXCLUSIVE_GATEWAY],
                ['key' => 'pagamento', 'name' => 'Pagamento do adiantamento', 'type' => S::USER_TASK, 'lane' => 'TESOURARIA', 'form' => ['components' => [F::textarea('obs', 'Observação')]]],
                ['key' => 'fim_pago', 'name' => 'Adiantamento pago', 'type' => S::END, 'config' => ['result' => 'concluido']],
                ['key' => 'fim_reprovado', 'name' => 'Adiantamento reprovado', 'type' => S::END, 'config' => ['result' => 'reprovado']],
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
        ]);
    }

    public function test_the_engine_follows_the_rule_result_through_the_gateway(): void
    {
        $this->twoLevelFlow($this->rule('Alçada do adiantamento', [
            ['id' => 'r1', 'conditions' => ['valor' => '< 5.000,00'], 'result' => 'Direto'],
            ['id' => 'r2', 'conditions' => ['valor' => '>= 5.000,00'], 'result' => 'Financeiro'],
        ], 'Financeiro', 'Aprovação'));

        // R$ 800,00 e R$ 4.999,99: direto ao pagamento, sem passar pelo Financeiro
        foreach ([800, 4999.99] as $valor) {
            $this->open('adto_alcada', $valor);
            $this->assertSame('TESOURARIA', $this->task('pagamento')->candidate_group, "valor $valor");
            $this->assertFalse(TaskProjection::where('process_instance_id', $this->instanceId)->where('stage_key', 'aprovacao_financeiro')->exists());
            $this->complete('alc_tesouraria', 'pagamento');
            $this->assertSame('fim_pago', ProcessInstance::find($this->instanceId)->end_stage_key);
        }

        // R$ 5.000,00 e R$ 12.000,00: Financeiro; aprovado vai ao pagamento, reprovado encerra
        $this->open('adto_alcada', 5000);
        $this->assertSame('FINANCEIRO', $this->task('aprovacao_financeiro')->candidate_group);
        $this->complete('alc_financeiro', 'aprovacao_financeiro', ['decisao' => 'aprovar']);
        $this->assertSame('TESOURARIA', $this->task('pagamento')->candidate_group);

        $this->open('adto_alcada', 12000);
        $this->complete('alc_financeiro', 'aprovacao_financeiro', ['decisao' => 'reprovar']);
        $this->assertSame('fim_reprovado', ProcessInstance::find($this->instanceId)->end_stage_key);
    }

    public function test_the_three_level_rule_sets_the_group_of_the_same_stage_in_the_engine(): void
    {
        $ruleId = $this->rule('Alçada de aprovação por valor', [
            ['id' => 'r1', 'conditions' => ['valor' => '< 5.000,00'], 'result' => 'Gestor'],
            ['id' => 'r2', 'conditions' => ['valor' => '>= 5.000,00 e <= 100.000,00'], 'result' => 'Financeiro'],
        ], 'Diretoria', 'Nível');
        $this->publish([
            'key' => 'adto_niveis', 'name' => 'Adiantamento em três níveis', 'category' => 'Teste', 'prefix' => 'ADN',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'CQ'],
                ['key' => 'pedido', 'name' => 'Pedido de adiantamento', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::number('valorAdto', 'Valor do adiantamento', ['required' => true])]]],
                ['key' => 'aprovacao', 'name' => 'Aprovação', 'type' => S::USER_TASK, 'lane' => 'GESTOR', 'config' => ['assignment' => [
                    'mode' => 'decision_table', 'decisionTableId' => $ruleId, 'fallbackGroup' => 'GESTOR', 'inputs' => ['valor' => 'valorAdto'],
                    'resultGroupMap' => ['Gestor' => 'GESTOR', 'Financeiro' => 'FINANCEIRO', 'Diretoria' => 'DIRETORIA'],
                ]], 'form' => ['components' => [F::textarea('parecer', 'Parecer')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'pedido'], ['pedido', 'aprovacao'], ['aprovacao', 'fim']],
        ]);

        foreach ([[4999.99, 'GESTOR'], [5000, 'FINANCEIRO'], [100000, 'FINANCEIRO'], [100000.01, 'DIRETORIA']] as [$valor, $group]) {
            $this->open('adto_niveis', $valor);
            $this->assertSame($group, $this->task('aprovacao')->candidate_group, "valor $valor");
            $this->complete('alc_'.Str::lower($group), 'aprovacao');
            $this->assertSame('fim', ProcessInstance::find($this->instanceId)->end_stage_key);
        }
    }
}
