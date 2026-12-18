<?php

namespace Tests\Feature;

use App\Engine\ExternalJobWorker;
use App\Engine\ProjectionSync;
use App\Flow\FlowBlueprint;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Models\AuditEvent;
use App\Models\DraftTest;
use App\Models\EngineCommand;
use App\Models\NotificationMessage;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** Testar rascunho, fase A: retrato, implantação isolada, abrir, concluir como testador e isolamento das telas reais. */
class DraftTestTest extends TestCase
{
    use RefreshDatabase;

    private FakeFlowable $engine;

    private const DRAFT = '/api/v1/definitions/compra/versions/2';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $this->engine = FakeFlowable::install();
        $catalog = FlowBlueprint::create([
            'key' => 'compra', 'name' => 'Compra', 'category' => 'Compras', 'prefix' => 'CMP',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abertura', 'name' => 'Abertura', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('item', 'Item', ['required' => true])]]],
                ['key' => 'analise', 'name' => 'Análise', 'type' => S::USER_TASK, 'lane' => 'GEF', 'form' => ['components' => [F::yesNo('ok', 'OK?', ['required' => true])]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abertura'], ['abertura', 'analise'], ['analise', 'fim']],
        ], $this->dev('designer'));
        app(PublishService::class)->publish($catalog->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
        $this->as('designer')->postJson('/api/v1/definitions/compra/versions', ['sessionId' => self::EDIT_SESSION])->assertCreated();
        $this->as('designer')->patchJson(self::DRAFT.'/stages/analise', ['name' => 'Análise do GEF'])->assertOk();
    }

    private function published(): ProcessDefinitionVersion
    {
        return ProcessCatalog::where('key', 'compra')->firstOrFail()->publishedVersion;
    }

    private function ready(string $user = 'designer'): string
    {
        $id = $this->as($user)->postJson(self::DRAFT.'/tests')->assertCreated()->json('id');
        $this->drainOutbox();

        return $id;
    }

    public function test_draft_runs_isolated_end_to_end_and_the_published_version_stays_intact(): void
    {
        $published = $this->published();
        $before = [$published->engine_definition_id, $published->engine_deployment_id, $published->bpmn_xml];

        $res = $this->as('designer')->postJson(self::DRAFT.'/tests')->assertCreated()
            ->assertJsonPath('status', 'preparing')->assertJsonPath('reusedDeployment', false)->assertJsonPath('number', null);
        $id = $res->json('id');
        $this->drainOutbox();

        $snapshot = ProcessDefinitionVersion::where('status', 'test')->firstOrFail();
        $deploy = EngineCommand::where('command', 'DEPLOY')->where('definition_version_id', $snapshot->id)->firstOrFail();
        $this->assertStringStartsWith('compra:teste:v2:', $deploy->payload['deploymentName']);
        $this->assertStringContainsString('id="compra__teste"', (string) $snapshot->bpmn_xml);
        $this->assertSame([1, 2], ProcessCatalog::where('key', 'compra')->first()->versions()->pluck('version')->all(), 'a cópia oculta não é versão');

        $this->as('designer')->getJson('/api/v1/draft-tests/'.$id)->assertOk()->assertJsonPath('status', 'ready')
            ->assertJsonPath('startForm.stageKey', 'abertura');

        $this->engine->nextTasksOnStart = ['analise'];
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/start', ['data' => ['item' => 'Parafuso']])->assertOk()
            ->assertJsonPath('number', 'CMP-T0001')->assertJsonPath('displayNumber', 'T-0001')->assertJsonPath('status', 'processing');
        $this->drainOutbox();

        $test = $this->as('designer')->getJson('/api/v1/draft-tests/'.$id)->assertOk()->assertJsonPath('status', 'running');
        $task = $test->json('currentTasks.0');
        $this->assertSame('analise', $task['stageKey']);
        $this->assertSame('Análise do GEF', $task['stageName'], 'roda o rascunho, não a versão publicada');
        $this->assertSame('GEF', $task['wouldAssignTo']['group']['key']);

        // o designer não é do GEF, mas conclui como testador
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/tasks/'.$task['id'].'/complete', ['data' => ['ok' => 'sim'], 'rowVersion' => $task['rowVersion']])->assertOk();
        $this->drainOutbox();
        $instance = ProcessInstance::where('is_test', true)->firstOrFail();
        $this->engine->endProcess($instance->engine_process_instance_id, 'fim');
        app(ProjectionSync::class)->syncInstance($instance->fresh());

        $done = $this->as('designer')->getJson('/api/v1/draft-tests/'.$id)->assertOk()->assertJsonPath('status', 'completed');
        $this->assertTrue($done->json('completedStages.0.actedAsTester'));
        $this->assertContains('task_completed', array_column($done->json('timeline'), 'kind'));
        // histórico de etapas como na tarefa real: abertura e etapa concluída, com o que foi preenchido
        $history = collect($done->json('history'))->where('kind', 'form')->values();
        $this->assertSame(['Parafuso', 'sim'], [$history[0]['payload']['item'] ?? null, $history[1]['payload']['ok'] ?? null]);
        $this->assertTrue((bool) AuditEvent::where('action', 'task.completed')->get()->contains(fn ($e) => ($e->data['actedAsTester'] ?? false) === true));
        $this->assertSame(1, AuditEvent::where('action', 'draft.test.completed')->count());

        $published = $published->fresh();
        $this->assertSame($before, [$published->engine_definition_id, $published->engine_deployment_id, $published->bpmn_xml], 'publicada intacta');
        $this->assertSame(0, ProcessInstance::where('definition_version_id', $published->id)->count());
    }

    public function test_emails_go_only_to_the_tester_with_the_original_recipients_recorded(): void
    {
        $this->as('designer')->patchJson(self::DRAFT.'/stages/analise', ['config' => ['notifyAssignee' => ['enabled' => true, 'groupPolicy' => 'members', 'onReassign' => true]]])->assertOk();
        $id = $this->ready();
        $this->engine->nextTasksOnStart = ['analise'];
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/start', ['data' => ['item' => 'X']])->assertOk();
        $this->drainOutbox();

        $instanceId = ProcessInstance::where('is_test', true)->value('id');
        $mails = NotificationMessage::where('process_instance_id', $instanceId)->get();
        $this->assertNotEmpty($mails);
        foreach ($mails as $mail) {
            $this->assertSame('designer@bpm.btech.local', $mail->recipient_address, 'só o testador');
            $this->assertStringStartsWith('[TESTE] ', $mail->subject);
            $this->assertNotSame('designer@bpm.btech.local', $mail->test_original['address']);
            $this->assertStringContainsString('/flows/compra/tests/'.$id, $mail->body);
            $this->assertStringNotContainsString('/tasks/', $mail->body);
            $this->assertStringNotContainsString('group:', $mail->body, 'nunca o destino técnico');
            $this->assertStringContainsString('Na vida real ele ', $mail->body);
        }
        $this->assertSame(0, NotificationMessage::where('process_instance_id', $instanceId)->where('recipient_address', 'gef@bpm.btech.local')->count());

        $test = $this->as('designer')->getJson('/api/v1/draft-tests/'.$id)->assertOk();
        $entry = collect($test->json('timeline'))->firstWhere('kind', 'email');
        $this->assertStringStartsWith('E-mail "[TESTE] ', $entry['summary']);
        $this->assertSame(count($mails), $test->json('coverage.emails'));
        $this->assertSame(['fim'], array_column($test->json('coverage.notVisited'), 'stageKey'), 'abertura (preenchida ao abrir) e análise já foram percorridas');

        $mail = $this->as('designer')->getJson('/api/v1/draft-tests/'.$id.'/emails/'.$entry['ref'])->assertOk();
        $this->assertSame('designer@bpm.btech.local', $mail->json('sentTo.address'));
        $this->assertNotNull($mail->json('originalRecipients.to.0.recipient'));
        $this->as('admin')->getJson('/api/v1/draft-tests/'.$id.'/emails/'.$mails->first()->id)->assertOk();
        $this->as('publisher')->getJson('/api/v1/draft-tests/'.$id.'/emails/'.$mails->first()->id)->assertNotFound();
    }

    public function test_test_instances_stay_out_of_real_screens(): void
    {
        $id = $this->ready();
        $this->engine->nextTasksOnStart = ['analise'];
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/start', ['data' => ['item' => 'X']])->assertOk();
        $this->drainOutbox();
        $instance = ProcessInstance::where('is_test', true)->firstOrFail();

        $this->assertEmpty($this->as('gef')->getJson('/api/v1/tasks?scope=group')->json('data'));
        $this->as('gef')->getJson('/api/v1/me')->assertOk()->assertJsonPath('counters.openTasks', 0);
        $this->assertEmpty($this->as('admin')->getJson('/api/v1/process-instances')->json('data'));
        $this->as('admin')->getJson('/api/v1/process-instances/'.$instance->id)->assertNotFound();
        $catalog = collect($this->as('admin')->getJson('/api/v1/catalog/processes')->json('data'))->firstWhere('key', 'compra');
        $this->assertSame(0, $catalog['instances']);
        $this->assertSame(0, $catalog['openInstances']);
    }

    public function test_reuses_the_deployment_when_the_draft_did_not_change_and_limits_running_tests(): void
    {
        $this->ready();
        $commands = EngineCommand::where('command', 'DEPLOY')->count();
        $this->as('designer')->postJson(self::DRAFT.'/tests')->assertCreated()->assertJsonPath('reusedDeployment', true)->assertJsonPath('status', 'ready');
        $this->as('designer')->postJson(self::DRAFT.'/tests')->assertCreated();
        $this->assertSame($commands, EngineCommand::where('command', 'DEPLOY')->count());

        $this->as('designer')->postJson(self::DRAFT.'/tests')->assertStatus(409)->assertJsonPath('code', 'test_limit');
        // de outra pessoa não conta
        $this->as('admin')->postJson(self::DRAFT.'/tests')->assertCreated();

        // mudou o rascunho: os testes antigos avisam e o próximo implanta de novo
        $this->as('designer')->patchJson(self::DRAFT.'/stages/analise', ['name' => 'Outra'])->assertOk();
        $list = $this->as('designer')->getJson(self::DRAFT.'/tests')->assertOk()->json('data');
        $this->assertCount(3, $list);
        $this->assertTrue($list[0]['draftChangedSince']);
    }

    public function test_permission_validation_and_ownership(): void
    {
        $this->as('auditor')->postJson(self::DRAFT.'/tests')->assertForbidden()->assertJsonPath('code', 'test_forbidden');
        $id = $this->ready();
        $this->as('publisher')->getJson('/api/v1/draft-tests/'.$id)->assertNotFound();
        $this->as('admin')->getJson('/api/v1/draft-tests/'.$id)->assertOk();

        $this->as('designer')->patchJson(self::DRAFT.'/stages/analise', ['lane' => null])->assertOk();
        $this->as('designer')->postJson(self::DRAFT.'/tests')->assertStatus(422)->assertJsonPath('code', 'draft_invalid')
            ->assertJsonStructure(['problems']);
        $this->as('designer')->postJson('/api/v1/definitions/compra/versions/1/tests')->assertStatus(409)->assertJsonPath('code', 'version_not_draft');
    }

    public function test_stop_ends_it_in_the_engine_and_blocks_further_actions(): void
    {
        $id = $this->ready();
        $this->engine->nextTasksOnStart = ['analise'];
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/start', ['data' => ['item' => 'X']])->assertOk();
        $this->drainOutbox();
        $taskId = $this->as('designer')->getJson('/api/v1/draft-tests/'.$id)->json('currentTasks.0.id');
        $engineId = ProcessInstance::where('is_test', true)->value('engine_process_instance_id');

        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/stop')->assertOk()->assertJsonPath('status', 'stopped');
        $this->assertTrue($this->engine->instances[$engineId]['ended']);
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/tasks/'.$taskId.'/complete', ['data' => ['ok' => 'sim']])->assertStatus(409)->assertJsonPath('code', 'test_stopped');
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/start', ['data' => []])->assertStatus(409)->assertJsonPath('code', 'test_stopped');
    }

    public function test_deleting_tests_and_discarding_the_draft_clean_everything_up(): void
    {
        $id = $this->ready();
        $this->engine->nextTasksOnStart = ['analise'];
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/start', ['data' => ['item' => 'X']])->assertOk();
        $this->drainOutbox();
        $this->ready();

        $this->as('designer')->deleteJson('/api/v1/draft-tests/'.$id)->assertNoContent();
        $this->as('designer')->getJson('/api/v1/draft-tests/'.$id)->assertNotFound()->assertJsonPath('code', 'test_gone');
        $this->assertSame(0, ProcessInstance::where('is_test', true)->count());
        $this->assertSame(1, DraftTest::count());

        $this->as('designer')->deleteJson(self::DRAFT)->assertNoContent();
        $this->assertSame(0, DraftTest::count());
        $this->assertSame(0, ProcessDefinitionVersion::where('status', 'test')->count());
    }

    public function test_integration_is_simulated_without_calling_the_ax_and_the_timer_can_be_advanced(): void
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
        $this->assertStringContainsString('flowable:topic="tmsa-integration-test"', (string) ProcessDefinitionVersion::where('status', 'test')->latest('created_at')->first()->bpmn_xml);

        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/start', ['data' => ['numeroOcdev' => 'OCD-9', 'codigoItem' => 'IT-1', 'ordemCompra' => 'OC-7']])->assertOk();
        $this->drainOutbox();
        $pi = ProcessInstance::where('is_test', true)->value('engine_process_instance_id');
        $jobId = $this->engine->createExternalJob($pi, 'integracao', 'tmsa-integration-test');

        // o worker de produção nunca pega job de teste
        app(ExternalJobWorker::class)->run();
        $this->assertNull($this->engine->externalJobs[$jobId]['lockOwner']);

        $test = $this->as('designer')->getJson('/api/v1/draft-tests/'.$id)->assertOk()->assertJsonPath('status', 'paused_ax');
        $pending = $test->json('pendingIntegrations.0');
        $this->assertSame($jobId, $pending['jobId']);
        $this->assertSame('transferAndBlock', $pending['operation']['axOperation']);
        $this->assertSame('OCD-9', collect($pending['input'])->firstWhere('key', 'numeroOcdev')['value']);
        $this->assertSame('boolean', collect($pending['outputs'])->firstWhere('key', 'itemBloqueado')['type']);
        $this->assertSame(['timeout', 'ax_error', 'unavailable'], array_column($test->json('failureTypes'), 'type'));

        $failed = $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/ax/'.$jobId.'/fail', ['type' => 'timeout'])->assertOk()
            ->assertJsonPath('status', 'paused_ax')->assertJsonPath('pendingIntegrations.0.lastFailure.type', 'timeout')
            ->assertJsonPath('pendingIntegrations.0.lastFailure.message', 'O ERP não respondeu no tempo limite.');
        $this->assertContains('ax_failed', array_column($failed->json('timeline'), 'kind'));

        $resolved = $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/ax/'.$jobId.'/resolve', ['outputs' => ['numeroDiarioTransferencia' => 'DT-TESTE']])->assertOk();
        $this->assertArrayNotHasKey($jobId, $this->engine->externalJobs, 'job concluído no motor');
        $this->assertSame('DT-TESTE', ProcessInstance::where('is_test', true)->first()->data['numeroDiarioTransferencia']);
        $this->assertTrue(ProcessInstance::where('is_test', true)->first()->data['itemBloqueado'], 'o que faltou veio do padrão');
        $this->assertContains('ax_resolved', array_column($resolved->json('timeline'), 'kind'));
        $this->assertSame(0, DB::table('integration_execution')->count(), 'o AX não foi chamado');

        $this->engine->createTimer($pi, 'espera');
        $this->as('designer')->getJson('/api/v1/draft-tests/'.$id)->assertJsonPath('status', 'waiting_timer')->assertJsonPath('waitingTimer.stageKey', 'espera');
        $this->engine->nextTasksOnContinue = ['analise'];
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/advance-timer')->assertOk()->assertJsonPath('status', 'running')
            ->assertJsonPath('currentTasks.0.stageKey', 'analise');
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/advance-timer')->assertStatus(409)->assertJsonPath('code', 'no_timer');
    }

    public function test_publishing_the_draft_stops_its_running_tests(): void
    {
        $id = $this->ready();
        $this->engine->nextTasksOnStart = ['analise'];
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/start', ['data' => ['item' => 'X']])->assertOk();
        $this->drainOutbox();
        $engineId = ProcessInstance::where('is_test', true)->value('engine_process_instance_id');

        $this->takeEdit('compra', 2, 'publisher', handOver: true);
        $this->as('publisher')->postJson(self::DRAFT.'/publish')->assertStatus(202);

        $this->assertTrue($this->engine->instances[$engineId]['ended']);
        $test = $this->as('designer')->getJson('/api/v1/draft-tests/'.$id)->assertOk()->assertJsonPath('status', 'stopped');
        $this->assertSame('Teste encerrado: o rascunho foi publicado.', collect($test->json('timeline'))->firstWhere('kind', 'stopped')['summary']);
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/stop')->assertOk();
        $taskId = $test->json('completedStages.0.taskId') ?? DraftTest::find($id)->instance?->tasks()->value('id');
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/tasks/'.$taskId.'/complete', ['data' => ['ok' => 'sim']])
            ->assertStatus(409)->assertJsonPath('detail', 'Este teste foi encerrado porque o rascunho foi publicado.');
    }

    public function test_retention_expires_then_removes_tests_with_their_engine_deployment(): void
    {
        $id = $this->ready();
        $this->engine->nextTasksOnStart = ['analise'];
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/start', ['data' => ['item' => 'X']])->assertOk();
        $this->drainOutbox();
        $deployment = ProcessDefinitionVersion::where('status', 'test')->value('engine_deployment_id');

        $this->travel(15)->days();
        $this->artisan('bpm:draft-tests-cleanup')->assertSuccessful();
        $this->assertSame(0, ProcessInstance::where('is_test', true)->count(), 'solicitação de teste apagada');
        $this->as('designer')->getJson('/api/v1/draft-tests/'.$id)->assertOk()->assertJsonPath('status', 'stopped');
        $this->as('designer')->postJson('/api/v1/draft-tests/'.$id.'/start', ['data' => []])
            ->assertStatus(409)->assertJsonPath('detail', 'Este teste foi removido por ter passado de 14 dias.');
        $this->assertArrayHasKey($deployment, $this->engine->deployments);

        $this->travel(31)->days();
        $this->artisan('bpm:draft-tests-cleanup')->assertSuccessful();
        $this->assertSame(0, DraftTest::count());
        $this->assertSame(0, ProcessDefinitionVersion::where('status', 'test')->count());
        $this->assertArrayNotHasKey($deployment, $this->engine->deployments, 'implantação de teste removida do motor');
        $this->assertNotNull($this->published()->fresh()->engine_definition_id);
    }

    public function test_a_never_published_flow_with_tests_can_still_be_deleted(): void
    {
        $this->as('designer')->postJson('/api/v1/flows', ['name' => 'Fluxo novo', 'category' => 'Compras'])->assertCreated();
        $this->takeEdit('fluxo_novo', 1);
        $this->as('designer')->patchJson('/api/v1/definitions/fluxo_novo/versions/1/stages/etapa_1', ['lane' => 'SUP'])->assertOk();
        $this->as('designer')->putJson('/api/v1/definitions/fluxo_novo/versions/1/forms/f_etapa_1', ['schema' => ['components' => [F::text('a', 'A', ['required' => true])]]])->assertOk();
        $this->as('designer')->postJson('/api/v1/definitions/fluxo_novo/versions/1/tests')->assertCreated();
        $this->drainOutbox();

        $this->as('designer')->deleteJson('/api/v1/flows/fluxo_novo?confirm=fluxo_novo')->assertNoContent();
        $this->assertNull(ProcessCatalog::where('key', 'fluxo_novo')->first());
    }
}
