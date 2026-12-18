<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Flow\StageService;
use App\Forms\FormioBuilder as F;
use App\Models\AuditEvent;
use App\Models\EngineCommand;
use App\Models\FormSubmission;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskProjection;
use App\Models\User;
use App\Models\UserNotification;
use App\Support\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FakeFlowable;
use Tests\Support\FakeMail;
use Tests\TestCase;

/** M09: devolver a solicitação a uma etapa humana já concluída (MOVE no outbox, changeState no Flowable). */
class TaskReturnTest extends TestCase
{
    use RefreshDatabase;

    private FakeFlowable $engine;

    private string $instanceId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('attachments_local');
        $this->seedIdentity();
        $this->engine = FakeFlowable::install();
        FakeMail::install();
        $back = ['allowReturn' => true];
        $catalog = B::create([
            'key' => 'racf', 'name' => 'RACF', 'category' => 'Qualidade', 'prefix' => 'RAC',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abertura', 'name' => '01 — Item reprovado', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('item', 'Item')]]],
                ['key' => 'avaliacao', 'name' => '09 — Avaliação de urgência', 'type' => S::USER_TASK, 'lane' => 'COMITE', 'form' => ['components' => [F::textarea('justificativa', 'Justificativa')]]],
                ['key' => 'integracao', 'name' => 'Bloquear no AX', 'type' => S::SERVICE_TASK, 'config' => ['operation' => 'ax.transferAndBlock']],
                ['key' => 'gerar', 'name' => '11 — Gerar RACF', 'type' => S::USER_TASK, 'lane' => 'GEF', 'config' => $back, 'form' => ['components' => [F::textarea('obs', 'Obs')]]],
                ['key' => 'p_fork', 'name' => 'Abrir trilhas', 'type' => S::PARALLEL_GATEWAY, 'lane' => 'GEF'],
                ['key' => 'fiscal', 'name' => 'Fiscal', 'type' => S::USER_TASK, 'lane' => 'FISCAL', 'config' => $back, 'form' => ['components' => [F::textarea('f', 'F')]]],
                ['key' => 'sup', 'name' => 'Suprimentos', 'type' => S::USER_TASK, 'lane' => 'SUP', 'form' => ['components' => [F::textarea('s', 'S')]]],
                ['key' => 'p_join', 'name' => 'Sincronizar', 'type' => S::PARALLEL_GATEWAY, 'lane' => 'GEF'],
                ['key' => 'final', 'name' => 'Encerramento', 'type' => S::USER_TASK, 'lane' => 'QUALIDADE', 'config' => $back, 'form' => ['components' => [F::textarea('q', 'Q')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [
                ['inicio', 'abertura'], ['abertura', 'avaliacao'], ['avaliacao', 'integracao'], ['integracao', 'gerar'], ['gerar', 'p_fork'],
                ['p_fork', 'fiscal'], ['p_fork', 'sup'], ['fiscal', 'p_join'], ['sup', 'p_join'], ['p_join', 'final'], ['final', 'fim'],
            ],
        ], $this->dev('designer'));
        app(PublishService::class)->publish($catalog->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
        $this->as('admin')->putJson('/api/v1/admin/settings/email', ['provider' => 'mailpit', 'fromAddress' => 'bpm@tmsa.example'])->assertOk();

        $this->engine->nextTasksOnStart = ['abertura'];
        $this->engine->nextTasksOnComplete = ['avaliacao'];
        $this->instanceId = $this->as('cq')->withHeader('Idempotency-Key', 'k-'.Str::random(12))
            ->postJson('/api/v1/process-instances', ['flowKey' => 'racf', 'data' => ['item' => 'Parafuso']])->assertStatus(202)->json('instance.id');
        $this->drainOutbox();
        // a integração não roda no fake: o engine segue direto para "Gerar RACF"
        $this->complete('comite', 'avaliacao', ['justificativa' => 'Linha parada'], ['gerar']);
    }

    private function task(string $stageKey): TaskProjection
    {
        return TaskProjection::where('process_instance_id', $this->instanceId)->where('stage_key', $stageKey)->latest('created_at')->firstOrFail();
    }

    private function complete(string $user, string $stageKey, array $data, array $next): void
    {
        $task = $this->task($stageKey);
        if ($task->status === TaskProjection::OPEN) {
            $this->as($user)->postJson("/api/v1/tasks/{$task->id}/claim")->assertOk();
        }
        $this->engine->nextTasksOnComplete = $next;
        $this->as($user)->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => $data])->assertStatus(202);
        $this->drainOutbox();
    }

    public function test_return_reopens_the_stage_for_who_completed_it_with_previous_answers(): void
    {
        $origin = $this->task('gerar');
        $this->as('gef')->getJson("/api/v1/tasks/{$origin->id}")->assertOk()->assertJsonPath('canReturn', true);
        $targets = $this->as('gef')->getJson("/api/v1/tasks/{$origin->id}/return-targets")->assertOk()->json('data');
        $this->assertSame(['avaliacao', 'abertura'], array_column($targets, 'stageKey'), 'mais recente primeiro; a própria etapa fica fora');
        $this->assertSame(['id' => $this->dev('comite')->id, 'name' => 'Clara — Comitê'], $targets[0]['reopensTo']);
        $this->assertSame('Clara — Comitê', $targets[0]['completedByName']);
        $this->assertTrue($targets[0]['available']);
        $this->assertNull($targets[0]['unavailableReason']);

        $this->as('gef')->postJson("/api/v1/tasks/{$origin->id}/return", ['targetStageKey' => 'avaliacao', 'reason' => 'Faltou a justificativa de urgência.'])
            ->assertStatus(202)->assertJsonPath('task.status', TaskProjection::COMPLETING)->assertJsonPath('task.canWork', false);
        $this->as('gef')->postJson("/api/v1/tasks/{$origin->id}/complete", ['data' => ['obs' => 'x']])->assertStatus(409);
        $returned = AuditEvent::where('action', 'task.returned')->sole();
        $this->assertSame(['gerar', 'avaliacao', 'Faltou a justificativa de urgência.'], [$returned->data['fromStageKey'], $returned->data['toStageKey'], $returned->data['reason']]);

        $this->drainOutbox();
        $this->assertSame(1, $this->engine->changeStateCalls);
        $this->assertSame(TaskProjection::RETURNED, $origin->fresh()->status);
        $reopened = $this->task('avaliacao');
        $this->assertSame(TaskProjection::CLAIMED, $reopened->status);
        $this->assertSame($this->dev('comite')->id, $reopened->assignee_id, 'volta para quem a concluiu antes');
        $this->assertSame(1, AuditEvent::where('action', 'task.reopened')->where('entity_id', $reopened->id)->count());
        $this->assertSame(['task_returned'], UserNotification::where('user_id', $this->dev('comite')->id)->where('task_projection_id', $reopened->id)->pluck('type')->all());
        $this->assertSame('Tarefa devolvida: 09 — Avaliação de urgência', UserNotification::where('type', 'task_returned')->value('title'));

        $detail = $this->as('comite')->getJson("/api/v1/tasks/{$reopened->id}")->assertOk();
        $detail->assertJsonPath('canWork', true)->assertJsonPath('data.justificativa', 'Linha parada')
            ->assertJsonPath('returnedFrom.fromStageName', '11 — Gerar RACF')->assertJsonPath('returnedFrom.byName', 'Gabriel — GEF')
            ->assertJsonPath('returnedFrom.reason', 'Faltou a justificativa de urgência.');
        $timeline = collect($detail->json('timeline'));
        $this->assertSame('Gabriel — GEF · de "11 — Gerar RACF" para "09 — Avaliação de urgência" · Motivo: "Faltou a justificativa de urgência."', $timeline->firstWhere('type', 'task.returned')['detail']);
        $reopenEvent = $timeline->firstWhere('type', 'task.reopened');
        $this->assertSame('Etapa "09 — Avaliação de urgência" reaberta', $reopenEvent['title']);
        $this->assertSame('Clara — Comitê, que a concluiu antes', $reopenEvent['detail']);
        $this->assertSame(0, $timeline->where('type', 'task_created')->where('taskId', $reopened->id)->count(), 'a reaberta não aparece como "disponível"');

        // a nova resposta é uma revisão; a anterior não muda
        $first = FormSubmission::where('process_instance_id', $this->instanceId)->where('stage_version_id', $reopened->stage_version_id)->sole();
        $this->complete('comite', 'avaliacao', ['justificativa' => 'Linha parada desde segunda'], ['gerar']);
        $revisions = FormSubmission::where('process_instance_id', $this->instanceId)->where('stage_version_id', $reopened->stage_version_id)->orderBy('revision')->get();
        $this->assertSame([1, 2], $revisions->pluck('revision')->all());
        $this->assertSame('Linha parada', $revisions[0]->payload['justificativa']);
        $this->assertSame($first->id, $revisions[0]->id);
        $this->assertSame(TaskProjection::OPEN, $this->task('gerar')->status, 'segue o fluxo normal depois da revisão');
    }

    public function test_inactive_previous_executor_sends_the_stage_to_the_group(): void
    {
        User::create(['username' => 'comite2', 'name' => 'Cícero — Comitê', 'email' => 'comite2@bpm.btech.local', 'roles' => ['Bpm.TaskWorker'], 'groups' => ['COMITE'], 'is_active' => true]);
        User::where('username', 'comite')->update(['is_active' => false]);
        $origin = $this->task('gerar');
        $targets = $this->as('gef')->getJson("/api/v1/tasks/{$origin->id}/return-targets")->json('data');
        $this->assertNull($targets[0]['reopensTo']);
        $this->assertNotNull($targets[0]['groupName']);

        $this->as('gef')->postJson("/api/v1/tasks/{$origin->id}/return", ['targetStageKey' => 'avaliacao', 'reason' => 'Faltou a justificativa de urgência.'])->assertStatus(202);
        $this->drainOutbox();
        $reopened = $this->task('avaliacao');
        $this->assertSame(TaskProjection::OPEN, $reopened->status);
        $this->assertNull($reopened->assignee_id);
        $this->assertSame(['task_returned'], UserNotification::where('user_id', User::where('username', 'comite2')->value('id'))->pluck('type')->all(), 'o grupo é avisado');
        $event = collect($this->as('comite2')->getJson("/api/v1/tasks/{$reopened->id}")->json('timeline'))->firstWhere('type', 'task.reopened');
        $this->assertStringStartsWith('Grupo: ', $event['detail']);
    }

    public function test_previous_executor_who_left_the_group_sends_the_stage_to_the_group(): void
    {
        User::where('username', 'comite')->update(['groups' => ['QUALIDADE']]);
        $origin = $this->task('gerar');
        $targets = collect($this->as('gef')->getJson("/api/v1/tasks/{$origin->id}/return-targets")->json('data'))->keyBy('stageKey');
        $this->assertNull($targets['avaliacao']['reopensTo']);
        $this->assertSame($this->dev('cq')->id, $targets['abertura']['reopensTo']['id'], 'a abertura volta ao solicitante');
        $this->assertArrayNotHasKey('isOpening', $targets['abertura']);
        $this->as('gef')->postJson("/api/v1/tasks/{$origin->id}/return", ['targetStageKey' => 'avaliacao', 'reason' => 'Faltou a justificativa de urgência.'])->assertStatus(202);
        $this->drainOutbox();
        $this->assertNull($this->task('avaliacao')->assignee_id);
    }

    public function test_integration_already_run_between_blocks_the_return(): void
    {
        $integration = S::where('definition_version_id', ProcessInstance::find($this->instanceId)->definition_version_id)->where('stage_key', 'integracao')->value('id');
        AuditLogger::record('integration.completed', 'process_stage_version', $integration, ['operation' => 'ax.transferAndBlock'], $this->instanceId);
        $origin = $this->task('gerar');
        $targets = $this->as('gef')->getJson("/api/v1/tasks/{$origin->id}/return-targets")->json('data');
        $this->assertSame(['integration', 'integration'], array_column($targets, 'unavailableReason'));
        $this->assertSame('Não disponível: depois dela já houve uma integração com outro sistema, e repeti-la repetiria o efeito.', $targets[0]['unavailableText']);
        $this->as('gef')->postJson("/api/v1/tasks/{$origin->id}/return", ['targetStageKey' => 'avaliacao', 'reason' => 'Faltou a justificativa de urgência.'])
            ->assertStatus(409)->assertJsonPath('code', 'task_return_unavailable')->assertJsonPath('unavailableReason', 'integration');
        $this->assertSame(0, EngineCommand::where('command', EngineCommand::MOVE)->count());
    }

    public function test_parallel_paths_block_returns_until_they_join(): void
    {
        $this->complete('gef', 'gerar', ['obs' => 'ok'], ['fiscal', 'sup']);
        $fiscal = $this->task('fiscal');
        $targets = $this->as('fiscal')->getJson("/api/v1/tasks/{$fiscal->id}/return-targets")->json('data');
        $this->assertSame(['parallel_open'], array_values(array_unique(array_column($targets, 'unavailableReason'))));

        $this->complete('fiscal', 'fiscal', ['f' => 'ok'], []);
        $this->complete('sup', 'sup', ['s' => 'ok'], ['final']);
        $final = $this->task('final');
        $targets = collect($this->as('qualidade')->getJson("/api/v1/tasks/{$final->id}/return-targets")->json('data'))->keyBy('stageKey');
        $this->assertSame('parallel_branch', $targets['fiscal']['unavailableReason']);
        $this->assertSame('parallel_branch', $targets['sup']['unavailableReason']);
        $this->assertTrue($targets['gerar']['available'], 'antes da abertura das trilhas pode');
        $this->as('qualidade')->postJson("/api/v1/tasks/{$final->id}/return", ['targetStageKey' => 'gerar', 'reason' => 'Plano de ação incompleto.'])->assertStatus(202);
        $this->drainOutbox();
        $this->assertSame($this->dev('gef')->id, $this->task('gerar')->assignee_id);
    }

    public function test_lost_engine_response_is_reconciled_without_moving_twice(): void
    {
        $this->engine->loseResponseOnce = ['change-state'];
        $origin = $this->task('gerar');
        $this->as('gef')->postJson("/api/v1/tasks/{$origin->id}/return", ['targetStageKey' => 'avaliacao', 'reason' => 'Faltou a justificativa de urgência.'])->assertStatus(202);
        $this->drainOutbox();
        $this->travel(10)->minutes();
        $this->drainOutbox();
        $command = EngineCommand::where('command', EngineCommand::MOVE)->sole();
        $this->assertSame(EngineCommand::CONFIRMED, $command->state);
        $this->assertTrue($command->response['reconciled']);
        $this->assertSame(1, $this->engine->changeStateCalls);
        $this->assertSame(1, TaskProjection::where('stage_key', 'avaliacao')->where('status', TaskProjection::CLAIMED)->count());
    }

    public function test_return_is_refused_when_disabled_forbidden_or_invalid(): void
    {
        $origin = $this->task('gerar');
        $this->as('sup')->getJson("/api/v1/tasks/{$origin->id}/return-targets")->assertNotFound();
        $this->as('comite')->postJson("/api/v1/tasks/{$origin->id}/return", ['targetStageKey' => 'avaliacao', 'reason' => 'Faltou a justificativa de urgência.'])->assertForbidden();
        $this->as('gef')->postJson("/api/v1/tasks/{$origin->id}/return", ['targetStageKey' => 'avaliacao', 'reason' => 'curto'])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->as('gef')->postJson("/api/v1/tasks/{$origin->id}/return", ['targetStageKey' => 'final', 'reason' => 'Faltou a justificativa.'])->assertStatus(422)->assertJsonValidationErrors('targetStageKey');
        $this->as('gef')->postJson("/api/v1/tasks/{$origin->id}/return", ['targetStageKey' => 'gerar', 'reason' => 'Faltou a justificativa.'])->assertStatus(422)->assertJsonValidationErrors('targetStageKey');

        $origin->stage->update(['config' => []]);
        $this->as('gef')->getJson("/api/v1/tasks/{$origin->id}")->assertJsonPath('canReturn', false);
        $this->as('gef')->postJson("/api/v1/tasks/{$origin->id}/return", ['targetStageKey' => 'avaliacao', 'reason' => 'Faltou a justificativa de urgência.'])
            ->assertStatus(409)->assertJsonPath('code', 'task_return_disabled');
        $this->assertSame(0, EngineCommand::where('command', EngineCommand::MOVE)->count());

        $stages = app(StageService::class);
        $this->assertTrue($stages->sanitizeConfig(S::USER_TASK, ['allowReturn' => true])['allowReturn']);
        $this->assertArrayNotHasKey('allowReturn', $stages->sanitizeConfig(S::USER_TASK, ['allowReturn' => false]));
        $this->assertSame(ProcessInstance::RUNNING, ProcessInstance::find($this->instanceId)->status);
    }
}
