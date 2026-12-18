<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Flow\StageService;
use App\Forms\FormioBuilder as F;
use App\Models\AuditEvent;
use App\Models\NotificationMessage;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskProjection;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FakeFlowable;
use Tests\Support\FakeMail;
use Tests\TestCase;

/** M13: o responsável passa a tarefa a um colega ativo do mesmo grupo, com justificativa. */
class TaskPassTest extends TestCase
{
    use RefreshDatabase;

    private FakeFlowable $engine;

    private User $helena;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('attachments_local');
        $this->seedIdentity();
        $this->engine = FakeFlowable::install();
        FakeMail::install();
        $notify = ['enabled' => true, 'groupPolicy' => 'members', 'onReassign' => true];
        $catalog = B::create([
            'key' => 'racf', 'name' => 'RACF', 'category' => 'Qualidade', 'prefix' => 'RAC',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abertura', 'name' => 'Abertura', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('item', 'Item')]]],
                ['key' => 'gef', 'name' => '11 — Gerar RACF', 'type' => S::USER_TASK, 'lane' => 'GEF', 'config' => ['allowPass' => true, 'notifyAssignee' => $notify], 'form' => ['components' => [F::textarea('obs', 'Obs')]]],
                ['key' => 'fiscal', 'name' => 'Conferência fiscal', 'type' => S::USER_TASK, 'lane' => 'FISCAL', 'form' => ['components' => [F::textarea('obs2', 'Obs')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abertura'], ['abertura', 'gef'], ['gef', 'fiscal'], ['fiscal', 'fim']],
        ], $this->dev('designer'));
        app(PublishService::class)->publish($catalog->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
        $this->as('admin')->putJson('/api/v1/admin/settings/email', ['provider' => 'mailpit', 'fromAddress' => 'bpm@tmsa.example'])->assertOk();
        $this->helena = User::create(['username' => 'gef2', 'name' => 'Helena — GEF', 'area' => 'Gestão de Fornecedores', 'email' => 'gef2@bpm.btech.local', 'roles' => ['Bpm.TaskWorker'], 'groups' => ['GEF'], 'is_active' => true]);
        User::create(['username' => 'gef3', 'name' => 'Geraldo — GEF (inativo)', 'email' => 'gef3@bpm.btech.local', 'roles' => ['Bpm.TaskWorker'], 'groups' => ['GEF'], 'is_active' => false]);
    }

    private function gefTask(bool $claim = true): TaskProjection
    {
        $this->engine->nextTasksOnStart = ['abertura'];
        $this->engine->nextTasksOnComplete = ['gef'];
        $this->as('cq')->withHeader('Idempotency-Key', 'k-'.Str::random(12))
            ->postJson('/api/v1/process-instances', ['flowKey' => 'racf', 'data' => ['item' => 'Parafuso']])->assertStatus(202);
        $this->drainOutbox();
        $task = TaskProjection::where('stage_key', 'gef')->latest()->firstOrFail();
        if ($claim) {
            $this->as('gef')->postJson("/api/v1/tasks/{$task->id}/claim")->assertOk();
        }

        return $task->fresh();
    }

    public function test_assignee_lists_active_colleagues_of_the_group_and_passes_the_task(): void
    {
        $task = $this->gefTask();
        $this->as('gef')->getJson("/api/v1/tasks/{$task->id}")->assertOk()->assertJsonPath('canPass', true);

        $colleagues = $this->as('gef')->getJson("/api/v1/tasks/{$task->id}/colleagues")->assertOk()->json('data');
        $this->assertSame([['id' => $this->helena->id, 'name' => 'Helena — GEF', 'area' => 'Gestão de Fornecedores', 'openTasks' => 0]], $colleagues, 'só ativos do grupo, sem o próprio');

        $this->as('gef')->postJson("/api/v1/tasks/{$task->id}/pass", ['userId' => $this->helena->id, 'justification' => 'Estou de férias a partir de amanhã.'])
            ->assertOk()->assertJsonPath('assignee.id', $this->helena->id)->assertJsonPath('canWork', false);

        $audit = AuditEvent::where('action', 'task.reassigned')->latest('occurred_at')->firstOrFail();
        $this->assertSame('self', $audit->data['by']);
        $this->assertSame($this->dev('gef')->id, $audit->data['from']);
        $this->assertSame($this->helena->id, $audit->data['to']);
        $this->assertSame('Estou de férias a partir de amanhã.', $audit->data['justification']);

        // quem passou continua vendo, sem executar, e sabe para quem passou
        $detail = $this->as('gef')->getJson("/api/v1/tasks/{$task->id}")->assertOk();
        $detail->assertJsonPath('canWork', false)->assertJsonPath('canPass', false)->assertJsonPath('passedByYou.toName', 'Helena — GEF');
        $this->as('gef')->getJson("/api/v1/process-instances/{$task->process_instance_id}")->assertOk();
        $this->as('gef')->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => ['obs' => 'x']])->assertForbidden();

        // linha do tempo: "Tarefa passada a um colega", de quem para quem e o motivo
        $event = collect($detail->json('timeline'))->firstWhere('type', 'task.reassigned');
        $this->assertSame('Tarefa passada a um colega', $event['title']);
        $this->assertSame('de Gabriel — GEF para Helena — GEF · Motivo: "Estou de férias a partir de amanhã."', $event['detail']);

        // e-mail da etapa ao novo responsável + sino "Tarefa passada a você por…"
        $mail = NotificationMessage::where('idempotency_key', 'like', 'task.passed:%')->get();
        $this->assertSame(['user:'.$this->helena->id], $mail->pluck('recipient')->all());
        $bell = UserNotification::where('user_id', $this->helena->id)->where('type', '!=', 'task_assigned')->get();
        $this->assertSame(['task_passed'], $bell->pluck('type')->all());
        $this->assertSame('Tarefa passada a você por Gabriel — GEF: 11 — Gerar RACF', $bell->first()->title);

        // Helena executa
        $this->as('gef2')->getJson("/api/v1/tasks/{$task->id}")->assertOk()->assertJsonPath('canWork', true)->assertJsonPath('passedByYou', null);
    }

    public function test_passing_back_notifies_again_and_bell_does_not_depend_on_stage_email(): void
    {
        $task = $this->gefTask();
        // etapa sem "Enviar e-mail ao responsável": o sino continua chegando
        $task->stage->update(['config' => ['allowPass' => true]]);
        $this->as('gef')->postJson("/api/v1/tasks/{$task->id}/pass", ['userId' => $this->helena->id, 'justification' => 'Ela conhece este fornecedor.'])->assertOk();
        $this->as('gef2')->postJson("/api/v1/tasks/{$task->id}/pass", ['userId' => $this->dev('gef')->id, 'justification' => 'Voltei a ter tempo para esta.'])->assertOk();

        $this->assertSame(0, NotificationMessage::where('idempotency_key', 'like', 'task.passed:%')->count(), 'e-mail segue a configuração da etapa');
        $this->assertSame(1, UserNotification::where('user_id', $this->helena->id)->where('type', 'task_passed')->count());
        $this->assertSame('Tarefa passada a você por Helena — GEF: 11 — Gerar RACF', UserNotification::where('user_id', $this->dev('gef')->id)->where('type', 'task_passed')->value('title'));
        $this->assertSame($this->dev('gef')->id, $task->fresh()->assignee_id);
    }

    public function test_pass_is_refused_when_stage_disallows_task_unclaimed_or_dynamic(): void
    {
        $task = $this->gefTask(claim: false);
        $body = ['userId' => $this->helena->id, 'justification' => 'Justificativa suficiente.'];
        $this->as('gef')->getJson("/api/v1/tasks/{$task->id}")->assertJsonPath('canPass', false);
        $this->as('gef')->postJson("/api/v1/tasks/{$task->id}/pass", $body)->assertStatus(409)->assertJsonPath('code', 'task_pass_not_claimed');
        $this->as('gef')->getJson("/api/v1/tasks/{$task->id}/colleagues")->assertStatus(409)->assertJsonPath('code', 'task_pass_not_claimed');

        $this->as('gef')->postJson("/api/v1/tasks/{$task->id}/claim")->assertOk();
        // outra pessoa (até administrador de processos) não passa a tarefa de quem a assumiu: usa "Reatribuir"
        $this->as('gestor')->postJson("/api/v1/tasks/{$task->id}/pass", $body)->assertStatus(409)->assertJsonPath('code', 'task_pass_not_claimed');

        $task->stage->update(['config' => []]);
        $this->as('gef')->postJson("/api/v1/tasks/{$task->id}/pass", $body)->assertStatus(409)->assertJsonPath('code', 'task_pass_disabled');

        $task->stage->update(['config' => ['allowPass' => true, 'assignment' => ['mode' => 'requester_manager', 'fallbackGroup' => 'GEF']]]);
        $this->as('gef')->postJson("/api/v1/tasks/{$task->id}/pass", $body)->assertStatus(409)->assertJsonPath('code', 'task_pass_dynamic');

        $task->stage->update(['config' => ['allowPass' => true]]);
        $task->update(['candidate_group' => null]);
        $this->as('gef')->postJson("/api/v1/tasks/{$task->id}/pass", $body)->assertStatus(409)->assertJsonPath('code', 'task_pass_no_group');
        $this->assertSame(0, AuditEvent::where('action', 'task.reassigned')->count());
    }

    public function test_target_and_justification_are_validated(): void
    {
        $task = $this->gefTask();
        $inactive = User::where('username', 'gef3')->first();
        $outsider = $this->dev('sup');
        foreach ([$inactive->id, $outsider->id, $this->dev('gef')->id, (string) Str::uuid()] as $target) {
            $this->as('gef')->postJson("/api/v1/tasks/{$task->id}/pass", ['userId' => $target, 'justification' => 'Justificativa suficiente.'])
                ->assertStatus(422)->assertJsonValidationErrors('userId');
        }
        $this->as('gef')->postJson("/api/v1/tasks/{$task->id}/pass", ['userId' => $this->helena->id, 'justification' => 'curta'])
            ->assertStatus(422)->assertJsonValidationErrors('justification');
        $this->as('gef')->postJson("/api/v1/tasks/{$task->id}/pass", ['userId' => $this->helena->id, 'justification' => str_repeat('a', 501)])
            ->assertStatus(422)->assertJsonValidationErrors('justification');
        $this->assertSame($this->dev('gef')->id, $task->fresh()->assignee_id);
    }

    public function test_editor_keeps_allow_pass_in_the_stage_config(): void
    {
        $stage = S::where('stage_key', 'gef')->first();
        $this->assertTrue($stage->configValue('allowPass'));
        $stages = app(StageService::class);
        $this->assertTrue($stages->sanitizeConfig(S::USER_TASK, ['allowPass' => true])['allowPass']);
        $this->assertArrayNotHasKey('allowPass', $stages->sanitizeConfig(S::USER_TASK, ['allowPass' => false]));
        $this->assertArrayNotHasKey('allowPass', $stages->sanitizeConfig(S::USER_TASK, ['allowPass' => 'sim']));
    }
}
