<?php

namespace Tests\Integration;

use App\Engine\FlowableRestClient;
use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Models\EngineCommand;
use App\Models\FormSubmission;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskProjection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * M09 contra um Flowable REST REAL: o MOVE usa o change-state do engine, a etapa de destino reabre para quem a
 * concluiu antes e o fluxo segue normalmente até o fim.
 * Executar com: FLOWABLE_IT_URL=http://127.0.0.1:18090/flowable-rest FLOWABLE_IT_USER=... FLOWABLE_IT_PASSWORD=... php artisan test --testsuite=Integration
 */
#[Group('flowable')]
class TaskReturnEndToEndTest extends TestCase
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
        Storage::fake('attachments_local');
        $this->seedIdentity();
        $key = 'devolucao_'.Str::lower(Str::random(6)); // engine compartilhado entre execuções: chave nova a cada uma
        $catalog = B::create([
            'key' => $key, 'name' => 'Devolução IT', 'category' => 'Qualidade', 'prefix' => 'DEV',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abertura', 'name' => 'Abertura', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('item', 'Item')]]],
                ['key' => 'avaliacao', 'name' => 'Avaliação', 'type' => S::USER_TASK, 'lane' => 'COMITE', 'form' => ['components' => [F::textarea('justificativa', 'Justificativa')]]],
                ['key' => 'gerar', 'name' => 'Gerar RACF', 'type' => S::USER_TASK, 'lane' => 'GEF', 'config' => ['allowReturn' => true], 'form' => ['components' => [F::textarea('obs', 'Obs')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abertura'], ['abertura', 'avaliacao'], ['avaliacao', 'gerar'], ['gerar', 'fim']],
        ], $this->dev('designer'));
        app(PublishService::class)->publish($catalog->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
        $this->assertNotNull($catalog->fresh()->publishedVersion->engine_definition_id, 'Deploy não confirmado');

        $this->instanceId = $this->as('cq')->withHeader('Idempotency-Key', 'it-'.Str::random(12))
            ->postJson('/api/v1/process-instances', ['flowKey' => $key, 'data' => ['item' => 'Parafuso']])->assertStatus(202)->json('instance.id');
        $this->drainOutbox();
    }

    private function open(string $stageKey): TaskProjection
    {
        $task = TaskProjection::where('process_instance_id', $this->instanceId)->where('stage_key', $stageKey)
            ->whereIn('status', [TaskProjection::OPEN, TaskProjection::CLAIMED])->latest('created_at')->first();
        $this->assertNotNull($task, "Tarefa $stageKey não está aberta. Ativas: ".TaskProjection::where('process_instance_id', $this->instanceId)->whereIn('status', TaskProjection::ACTIVE)->pluck('stage_key')->implode(', '));

        return $task;
    }

    private function complete(string $user, string $stageKey, array $data): void
    {
        $task = $this->open($stageKey);
        if ($task->status === TaskProjection::OPEN) {
            $this->as($user)->postJson("/api/v1/tasks/{$task->id}/claim")->assertOk();
        }
        $this->as($user)->withHeader('Idempotency-Key', 'it-'.Str::random(12))->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => $data])->assertStatus(202);
        $this->drainOutbox();
    }

    public function test_return_moves_the_real_engine_back_and_the_flow_finishes(): void
    {
        $this->complete('comite', 'avaliacao', ['justificativa' => 'Linha parada']);
        $origin = $this->open('gerar');

        $this->as('gef')->postJson("/api/v1/tasks/{$origin->id}/return", ['targetStageKey' => 'avaliacao', 'reason' => 'Faltou a justificativa de urgência.'])->assertStatus(202);
        $this->drainOutbox();

        $this->assertSame(EngineCommand::CONFIRMED, EngineCommand::where('command', EngineCommand::MOVE)->sole()->state, (string) EngineCommand::where('command', EngineCommand::MOVE)->value('last_error'));
        $this->assertSame(TaskProjection::RETURNED, $origin->fresh()->status);
        $engineId = (string) ProcessInstance::find($this->instanceId)->engine_process_instance_id;
        $this->assertSame(['avaliacao'], array_column(app(FlowableRestClient::class)->activeTasks($engineId), 'taskDefinitionKey'), 'o engine saiu de "Gerar RACF" e reabriu "Avaliação"');
        $reopened = $this->open('avaliacao');
        $this->assertSame($this->dev('comite')->id, $reopened->assignee_id);
        $this->as('comite')->getJson("/api/v1/tasks/{$reopened->id}")->assertOk()->assertJsonPath('data.justificativa', 'Linha parada');

        $this->complete('comite', 'avaliacao', ['justificativa' => 'Linha parada desde segunda']);
        $this->complete('gef', 'gerar', ['obs' => 'ok']);

        $instance = ProcessInstance::find($this->instanceId);
        $this->assertSame(ProcessInstance::COMPLETED, $instance->status);
        $this->assertSame([1, 2], FormSubmission::where('process_instance_id', $this->instanceId)->where('stage_version_id', $reopened->stage_version_id)->orderBy('revision')->pluck('revision')->all());
    }
}
