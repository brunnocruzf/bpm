<?php

namespace Tests\Integration;

use App\Engine\ExternalJobWorker;
use App\Engine\FlowableRestClient;
use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Models\InstanceLink;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskProjection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * N12 contra um Flowable REST REAL: o job da etapa "Chamar fluxo" abre uma filha, volta ao motor enquanto ela não
 * termina (sem gastar tentativas) e, quando a filha conclui, traz o campo de saída e libera a mãe.
 * Executar com: FLOWABLE_IT_URL=http://127.0.0.1:18090/flowable-rest FLOWABLE_IT_USER=... FLOWABLE_IT_PASSWORD=... php artisan test --testsuite=Integration
 */
#[Group('flowable')]
class CallFlowEndToEndTest extends TestCase
{
    use RefreshDatabase;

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
        Storage::fake('attachments_local');
        $this->seedIdentity();
    }

    public function test_the_parent_waits_for_the_child_and_continues_with_its_output(): void
    {
        $child = 'filha_'.Str::lower(Str::random(6));
        $mother = 'mae_'.Str::lower(Str::random(6));
        $c = B::create(['key' => $child, 'name' => 'Filha IT', 'category' => 'T', 'prefix' => 'FIL', 'stages' => [
            ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
            ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('motivo', 'Motivo', ['required' => true])]]],
            ['key' => 'tratar', 'name' => 'Tratar', 'type' => S::USER_TASK, 'lane' => 'FISCAL', 'form' => ['components' => [F::text('resposta', 'Resposta')]]],
            ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
        ], 'transitions' => [['inicio', 'abrir'], ['abrir', 'tratar'], ['tratar', 'fim']]], $this->dev('designer'));
        app(PublishService::class)->publish($c->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
        $m = B::create(['key' => $mother, 'name' => 'Mãe IT', 'category' => 'T', 'prefix' => 'MAE', 'stages' => [
            ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
            ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('motivo_mae', 'Motivo'), F::text('retorno', 'Retorno')]]],
            ['key' => 'chamar', 'name' => 'Chamar', 'type' => S::SERVICE_TASK, 'config' => ['callFlow' => ['flowKey' => $child, 'wait' => true, 'inputs' => [['from' => 'motivo_mae', 'to' => 'motivo']], 'outputs' => [['from' => 'resposta', 'to' => 'retorno']]]]],
            ['key' => 'revisar', 'name' => 'Revisar', 'type' => S::USER_TASK, 'lane' => 'GEF', 'form' => ['components' => [F::text('obs', 'Obs')]]],
            ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
        ], 'transitions' => [['inicio', 'abrir'], ['abrir', 'chamar'], ['chamar', 'revisar'], ['revisar', 'fim']]], $this->dev('designer'));
        app(PublishService::class)->publish($m->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();

        $parentId = $this->as('cq')->withHeader('Idempotency-Key', 'it-'.Str::random(12))
            ->postJson('/api/v1/process-instances', ['flowKey' => $mother, 'data' => ['motivo_mae' => 'Lote 7']])->assertStatus(202)->json('instance.id');
        $this->drainOutbox();
        $worker = app(ExternalJobWorker::class);
        $this->pollUntil(fn () => InstanceLink::count() === 1, $worker, 'a filha não foi aberta');
        $this->drainOutbox();

        $link = InstanceLink::sole();
        $childId = $link->child_instance_id;
        $task = TaskProjection::where('process_instance_id', $childId)->where('stage_key', 'tratar')->firstOrFail();
        $this->as('fiscal')->postJson("/api/v1/tasks/{$task->id}/claim")->assertOk();
        $this->as('fiscal')->withHeader('Idempotency-Key', 'it-'.Str::random(12))->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => ['resposta' => 'Homologado']])->assertStatus(202);
        $this->drainOutbox();
        $this->assertSame(ProcessInstance::COMPLETED, ProcessInstance::find($childId)->status);
        $engineId = (string) ProcessInstance::find($parentId)->engine_process_instance_id;
        $this->assertSame([], array_column(app(FlowableRestClient::class)->activeTasks($engineId), 'taskDefinitionKey'), 'a mãe segue esperando no job');

        // o job volta ao motor com timeout curto (a devolução ao motor leva até cerca de 1 min): a mãe só continua na próxima aquisição
        $this->pollUntil(fn () => ProcessInstance::find($parentId)->data['retorno'] ?? null, $worker, 'a mãe não recebeu a saída da filha', 150);
        $this->assertSame('Homologado', ProcessInstance::find($parentId)->data['retorno']);
        $this->assertSame(InstanceLink::FINISHED, InstanceLink::sole()->status);
        // a continuação depois do job é assíncrona no motor
        $keys = [];
        for ($i = 0; $i < 15 && $keys !== ['revisar']; $i++) {
            $keys = array_column(app(FlowableRestClient::class)->activeTasks($engineId), 'taskDefinitionKey');
            if ($keys !== ['revisar']) {
                sleep(2);
            }
        }
        $this->assertSame(['revisar'], $keys);
    }

    private function pollUntil(callable $done, ExternalJobWorker $worker, string $message, int $seconds = 30): void
    {
        $deadline = time() + $seconds;
        do {
            $worker->run();
            $this->drainOutbox();
            if ($done()) {
                return;
            }
            sleep(3);
        } while (time() < $deadline);
        $this->fail($message);
    }
}
