<?php

namespace Tests\Feature;

use App\Engine\ProjectionSync;
use App\Flow\FlowBlueprint;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Models\AuditEvent;
use App\Models\DraftTest;
use App\Models\DraftTestScenario;
use App\Models\FormSchemaVersion;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Models\ProcessTransitionVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** M04: guardar um teste de rascunho como cenário e reexecutá-lo sem interação (passou, falhou, desatualizado). */
class TestScenarioTest extends TestCase
{
    use RefreshDatabase;

    private FakeFlowable $engine;

    private const DRAFT = '/api/v1/definitions/compra/versions/2';

    private const SCEN = '/api/v1/definitions/compra/test-scenarios';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $this->engine = FakeFlowable::install();
        $catalog = FlowBlueprint::create([
            'key' => 'compra', 'name' => 'Compra', 'category' => 'Compras', 'prefix' => 'CMP',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abertura', 'name' => 'Abertura', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('item', 'Item', ['required' => true]), F::file('foto', 'Foto')]]],
                ['key' => 'analise', 'name' => 'Análise', 'type' => S::USER_TASK, 'lane' => 'GEF', 'form' => ['components' => [F::yesNo('ok', 'OK?', ['required' => true])]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abertura'], ['abertura', 'analise'], ['analise', 'fim']],
        ], $this->dev('designer'));
        app(PublishService::class)->publish($catalog->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
        $this->as('designer')->postJson('/api/v1/definitions/compra/versions', ['sessionId' => self::EDIT_SESSION])->assertCreated();
    }

    /** Um teste manual de ponta a ponta: abre, conclui a análise e o motor encerra. Devolve o id do teste. */
    private function manualTest(): string
    {
        $id = $this->as('designer')->postJson(self::DRAFT.'/tests')->assertCreated()->json('id');
        $this->drainOutbox();
        $this->engine->nextTasksOnStart = ['analise'];
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/start', ['data' => ['item' => 'Parafuso']])->assertOk();
        $this->drainOutbox();
        $task = $this->as('designer')->getJson('/api/v1/draft-tests/'.$id)->json('currentTasks.0');
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/tasks/'.$task['id'].'/complete', ['data' => ['ok' => 'sim'], 'rowVersion' => $task['rowVersion']])->assertOk();
        $this->drainOutbox();
        $this->finishLatestInstance('fim');

        return $id;
    }

    private function finishLatestInstance(string $end): void
    {
        $instance = ProcessInstance::where('is_test', true)->where('status', ProcessInstance::RUNNING)->latest('created_at')->firstOrFail();
        $this->engine->endProcess($instance->engine_process_instance_id, $end);
        app(ProjectionSync::class)->syncInstance($instance->fresh());
    }

    private function save(string $testId, string $name = 'Caminho feliz')
    {
        return $this->as('designer')->postJson(self::SCEN, ['testId' => $testId, 'name' => $name]);
    }

    /** Uma consulta da tela: avança a reexecução um passo e devolve a lista. */
    private function poll()
    {
        $this->drainOutbox();

        return $this->as('designer')->getJson(self::SCEN)->assertOk();
    }

    public function test_a_finished_test_is_saved_as_a_scenario_with_its_path_and_result(): void
    {
        $id = $this->manualTest();
        $res = $this->save($id)->assertCreated();
        $res->assertJsonPath('name', 'Caminho feliz')->assertJsonPath('steps', 1)->assertJsonPath('situation', 'never')
            ->assertJsonPath('expected.summary', '3 etapas · resultado: concluído')->assertJsonPath('expected.finalStatus', 'completed');
        $this->assertSame(['abertura', 'analise', 'fim'], array_column($res->json('expected.path'), 'stageKey'));
        $this->assertSame(['task', 'task', 'end'], array_column($res->json('expected.path'), 'kind'));

        $scenario = DraftTestScenario::firstOrFail();
        $this->assertSame(['item' => 'Parafuso'], $scenario->start['data']);
        $this->assertEquals(['kind' => 'task', 'stageKey' => 'analise', 'stageName' => 'Análise', 'data' => ['ok' => 'sim']], $scenario->steps[0]);
        $this->assertSame(1, AuditEvent::where('action', 'scenario.saved')->count());
        $this->as('auditor')->getJson(self::SCEN)->assertOk()->assertJsonPath('summary.total', 1)->assertJsonPath('limit', 30);
    }

    public function test_save_rules_name_limit_state_and_permission(): void
    {
        $id = $this->manualTest();
        $this->save($id)->assertCreated();
        $this->save($id)->assertStatus(422)->assertJsonPath('errors.name.0', 'Já existe um cenário com este nome neste fluxo.');
        $this->save($id, 'ab')->assertStatus(422);
        config(['bpm.drafts.scenario_max' => 1]);
        $this->save($id, 'Outro nome')->assertStatus(409)->assertJsonPath('code', 'scenario_limit');
        config(['bpm.drafts.scenario_max' => 30]);

        $fresh = $this->as('designer')->postJson(self::DRAFT.'/tests')->assertCreated()->json('id');
        $this->save($fresh, 'Teste sem abrir')->assertStatus(409)->assertJsonPath('code', 'scenario_not_ready');
        $this->as('cq')->postJson(self::SCEN, ['testId' => $id, 'name' => 'Qualquer'])->assertForbidden();
        $this->as('cq')->getJson(self::SCEN)->assertForbidden();
        $this->assertSame(1, DraftTestScenario::count());
        // guardar de novo no mesmo cenário (atualizar) mantém um só
        $this->as('designer')->postJson(self::SCEN, ['testId' => $id, 'name' => 'Caminho feliz 2', 'replaceId' => DraftTestScenario::value('id')])->assertCreated();
        $this->assertSame(['Caminho feliz 2'], DraftTestScenario::pluck('name')->all());
    }

    public function test_rerun_passes_without_interaction_and_leaves_no_trace_in_real_data(): void
    {
        $this->save($this->manualTest())->assertCreated();
        $tests = DraftTest::count();

        $this->as('designer')->postJson(self::SCEN.'/run')->assertStatus(202)->assertJsonPath('running', true);
        $this->engine->nextTasksOnStart = ['analise'];
        $list = $this->poll(); // abre o teste com as respostas do cenário
        $list->assertJsonPath('running', true);
        $this->poll(); // a análise aparece e é concluída
        $this->poll();
        $this->finishLatestInstance('fim');
        $list = $this->poll();

        $list->assertJsonPath('running', false)->assertJsonPath('summary.passed', 1)->assertJsonPath('data.0.situation', 'passed')
            ->assertJsonPath('data.0.run.progress', ['done' => 1, 'total' => 1])->assertJsonPath('data.0.run.divergesAt', null);
        $this->assertSame(['abertura', 'analise', 'fim'], array_column($list->json('data.0.run.actualPath'), 'stageKey'));
        $this->assertSame($tests, DraftTest::count(), 'o teste da reexecução é apagado');
        $this->assertSame(1, ProcessInstance::where('is_test', true)->count(), 'só sobra a do teste manual');
        $this->assertSame(0, ProcessInstance::where('is_test', false)->count(), 'nenhuma solicitação real');
        $this->assertSame(1, AuditEvent::where('action', 'scenario.run')->count());
    }

    public function test_rerun_fails_when_the_path_changed_and_the_new_path_can_be_adopted(): void
    {
        $this->save($this->manualTest())->assertCreated();
        $this->as('designer')->postJson(self::SCEN.'/run')->assertStatus(202);
        $this->engine->nextTasksOnStart = []; // o rascunho agora vai direto ao fim, sem passar pela análise
        $this->poll();
        $this->finishLatestInstance('fim');
        $list = $this->poll();

        $list->assertJsonPath('summary.failed', 1)->assertJsonPath('data.0.situation', 'failed')->assertJsonPath('data.0.run.divergesAt', 1);
        $this->assertSame('O caminho muda depois de “Abertura”: era esperado “Análise” e o teste foi para “Fim”.', $list->json('data.0.run.message'));
        $this->assertSame([false, true, true], array_column($list->json('data.0.run.expectedPath'), 'differs'));
        $this->assertSame(['abertura', 'fim'], array_column($list->json('data.0.run.actualPath'), 'stageKey'));

        $id = $list->json('data.0.id');
        $this->as('designer')->postJson(self::SCEN.'/'.$id.'/accept')->assertOk()->assertJsonPath('situation', 'passed')
            ->assertJsonPath('expected.stages', 2);
        $this->as('designer')->postJson(self::SCEN.'/'.$id.'/accept')->assertStatus(409)->assertJsonPath('code', 'nothing_to_accept');
    }

    public function test_a_scenario_whose_stage_no_longer_exists_is_outdated_not_failed(): void
    {
        $this->save($this->manualTest())->assertCreated();
        $draft = ProcessDefinitionVersion::where('version', 2)->firstOrFail();
        $analise = S::where('definition_version_id', $draft->id)->where('stage_key', 'analise')->firstOrFail();
        $fim = S::where('definition_version_id', $draft->id)->where('stage_key', 'fim')->firstOrFail();
        ProcessTransitionVersion::where('definition_version_id', $draft->id)->where('source_stage_id', $analise->id)->delete();
        ProcessTransitionVersion::where('definition_version_id', $draft->id)->where('target_stage_id', $analise->id)->update(['target_stage_id' => $fim->id]);
        FormSchemaVersion::where('stage_version_id', $analise->id)->delete();
        $analise->delete();

        $tests = DraftTest::count();
        $list = $this->as('designer')->postJson(self::SCEN.'/run')->assertStatus(202);
        $list->assertJsonPath('summary.outdated', 1)->assertJsonPath('summary.failed', 0)->assertJsonPath('data.0.situation', 'outdated')->assertJsonPath('running', false);
        $this->assertStringContainsString('“Análise” deixou de existir', $list->json('data.0.run.message'));
        $this->assertSame($tests, DraftTest::count(), 'desatualizado nem chega a executar');
    }

    public function test_the_failing_scenario_blocks_publishing_only_when_the_flow_asks_for_it(): void
    {
        $this->save($this->manualTest())->assertCreated();
        $this->as('designer')->postJson(self::SCEN.'/run')->assertStatus(202);
        $this->engine->nextTasksOnStart = [];
        $this->poll();
        $this->finishLatestInstance('fim');
        $this->poll();
        $this->takeEdit('compra', 2, 'publisher', handOver: true);

        // opção desligada (padrão): publica
        $this->as('designer')->patchJson('/api/v1/flows/compra', ['blockPublishOnFailingScenarios' => true])->assertOk()->assertJsonPath('flow.blockPublishOnFailingScenarios', true);
        $this->as('publisher')->postJson(self::DRAFT.'/publish')->assertStatus(409)->assertJsonPath('code', 'scenarios_failing')->assertJsonPath('scenarios', ['Caminho feliz'])
            ->assertJsonPath('detail', 'Há cenários de teste falhando neste rascunho: Caminho feliz. Corrija o fluxo e reexecute os cenários, ou desligue o bloqueio nas configurações do fluxo para publicar assim mesmo.');
        $this->as('designer')->patchJson('/api/v1/flows/compra', ['blockPublishOnFailingScenarios' => false])->assertOk();
        $this->as('publisher')->postJson(self::DRAFT.'/publish')->assertStatus(202);
    }

    public function test_scenarios_replay_integrations_and_time_advances_and_travel_in_the_package(): void
    {
        FlowBlueprint::create([
            'key' => 'bloqueio', 'name' => 'Bloqueio', 'category' => 'Compras', 'prefix' => 'BLQ',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abertura', 'name' => 'Abertura', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [
                    F::text('numeroOcdev', 'OCDev', ['required' => true]), F::text('codigoItem', 'Item', ['required' => true]), F::text('ordemCompra', 'OC', ['required' => true]),
                ]]],
                ['key' => 'integracao', 'name' => 'Bloquear no AX', 'type' => S::SERVICE_TASK, 'config' => ['operation' => 'ax.transferAndBlock']],
                ['key' => 'espera', 'name' => 'Aguardar 1 dia', 'type' => S::TIMER, 'config' => ['mode' => 'duration', 'duration' => 'P1D']],
                ['key' => 'analise', 'name' => 'Análise', 'type' => S::USER_TASK, 'lane' => 'GEF', 'form' => ['components' => [F::yesNo('ok', 'OK?', ['required' => true])]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abertura'], ['abertura', 'integracao'], ['integracao', 'espera'], ['espera', 'analise'], ['analise', 'fim']],
        ], $this->dev('designer'));
        $base = '/api/v1/definitions/bloqueio/versions/1';
        $this->takeEdit('bloqueio', 1);
        $id = $this->as('designer')->postJson($base.'/tests')->assertCreated()->json('id');
        $this->drainOutbox();
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/start', ['data' => ['numeroOcdev' => 'OCD-9', 'codigoItem' => 'IT-1', 'ordemCompra' => 'OC-7']])->assertOk();
        $this->drainOutbox();
        $pi = ProcessInstance::where('is_test', true)->where('status', ProcessInstance::RUNNING)->latest('created_at')->value('engine_process_instance_id');
        $job = $this->engine->createExternalJob($pi, 'integracao', 'tmsa-integration-test');
        $this->as('designer')->getJson('/api/v1/draft-tests/'.$id)->assertJsonPath('status', 'paused_ax');
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/ax/'.$job.'/fail', ['type' => 'timeout'])->assertOk();
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/ax/'.$job.'/resolve', ['outputs' => ['numeroDiarioTransferencia' => 'DT-TESTE']])->assertOk();
        $this->engine->createTimer($pi, 'espera');
        $this->as('designer')->getJson('/api/v1/draft-tests/'.$id)->assertJsonPath('status', 'waiting_timer');
        $this->engine->nextTasksOnContinue = ['analise'];
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/advance-timer')->assertOk()->assertJsonPath('status', 'running');
        $task = $this->as('designer')->getJson('/api/v1/draft-tests/'.$id)->json('currentTasks.0');
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/tasks/'.$task['id'].'/complete', ['data' => ['ok' => 'sim'], 'rowVersion' => $task['rowVersion']])->assertOk();
        $this->drainOutbox();
        $this->finishLatestInstance('fim');

        $saved = $this->as('designer')->postJson('/api/v1/definitions/bloqueio/test-scenarios', ['testId' => $id, 'name' => 'Com AX e espera'])->assertCreated();
        $this->assertSame(['task', 'integration', 'timer', 'task', 'end'], array_column($saved->json('expected.path'), 'kind'), 'falha e resposta da mesma integração contam uma etapa');
        $scenario = DraftTestScenario::where('name', 'Com AX e espera')->firstOrFail();
        $this->assertSame(['ax_failed', 'ax_resolved', 'timer_advanced', 'task'], array_column($scenario->steps, 'kind'));
        $this->assertSame('DT-TESTE', $scenario->steps[1]['outputs']['numeroDiarioTransferencia']);

        // a reexecução refaz tudo: abertura, falha, resposta simulada, tempo avançado e análise
        $this->as('designer')->postJson('/api/v1/definitions/bloqueio/test-scenarios/run')->assertStatus(202);
        $get = fn () => $this->as('designer')->getJson('/api/v1/definitions/bloqueio/test-scenarios')->assertOk();
        $this->drainOutbox();
        $get();
        $this->drainOutbox();
        $get();
        $pi2 = ProcessInstance::where('is_test', true)->where('status', ProcessInstance::RUNNING)->latest('created_at')->value('engine_process_instance_id');
        $this->engine->createExternalJob($pi2, 'integracao', 'tmsa-integration-test');
        $get(); // falha simulada e resposta simulada
        $this->engine->createTimer($pi2, 'espera');
        $this->engine->nextTasksOnContinue = ['analise'];
        $get(); // avança o tempo
        $this->drainOutbox();
        $get(); // conclui a análise
        $this->drainOutbox();
        $this->finishLatestInstance('fim');
        $list = $get();
        $list->assertJsonPath('data.0.situation', 'passed')->assertJsonPath('data.0.run.progress', ['done' => 4, 'total' => 4]);
        $this->assertSame(0, DB::table('integration_execution')->count(), 'o AX nunca é chamado numa reexecução');

        // o cenário viaja no pacote do fluxo
        $package = $this->as('designer')->get('/api/v1/definitions/bloqueio/versions/1/package')->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'pk');
        file_put_contents($path, $package->getContent());
        $zip = new \ZipArchive;
        $zip->open($path);
        $scenarios = json_decode((string) $zip->getFromName('scenarios.json'), true);
        $zip->close();
        $this->assertSame(['Com AX e espera'], array_column($scenarios, 'name'));
    }
}
