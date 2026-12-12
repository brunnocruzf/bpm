<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Models\AuditEvent;
use App\Models\EngineCommand;
use App\Models\NotificationMessage;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskDraft;
use App\Models\TaskProjection;
use App\Support\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** N01: cancelar solicitação pela API, pelo outbox e pela projeção. */
class InstanceCancelTest extends TestCase
{
    use RefreshDatabase;

    private const FLOW = 'cancelavel';

    private FakeFlowable $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $catalog = B::create([
            'key' => self::FLOW, 'name' => 'Cancelável', 'category' => 'Teste', 'prefix' => 'CAN',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'CQ'],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::textarea('pedido', 'Pedido')]]],
                ['key' => 'avaliar', 'name' => 'Avaliar', 'type' => S::USER_TASK, 'lane' => 'SUP', 'form' => ['components' => [F::textarea('parecer', 'Parecer')]]],
                ['key' => 'conferir', 'name' => 'Conferir', 'type' => S::USER_TASK, 'lane' => 'SUP', 'form' => ['components' => [F::textarea('nota', 'Nota')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'avaliar'], ['avaliar', 'conferir'], ['conferir', 'fim']],
        ], $this->dev('designer'));
        $this->engine = FakeFlowable::install();
        app(PublishService::class)->publish($catalog->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
    }

    /** Solicitação aberta por "cq"; a etapa "Avaliar" (grupo SUP) fica aberta. */
    private function open(): ProcessInstance
    {
        $this->engine->nextTasksOnStart = ['abrir'];
        $this->engine->nextTasksOnComplete = ['avaliar'];
        $this->as('cq')->withHeader('Idempotency-Key', 'k-'.Str::random(12))
            ->postJson('/api/v1/process-instances', ['flowKey' => self::FLOW, 'data' => ['pedido' => 'Comprar parafusos']])->assertStatus(202);
        $this->drainOutbox();

        return ProcessInstance::sole();
    }

    private function cancel(string $as, ProcessInstance $instance, array $body = ['reason' => 'Pedido aberto em duplicidade.'], ?string $key = null)
    {
        return $this->as($as)->withHeader('Idempotency-Key', $key ?? 'c-'.Str::random(12))->postJson("/api/v1/process-instances/{$instance->id}/cancel", $body);
    }

    public function test_requester_cancels_before_any_stage_and_everything_ends_cancelled(): void
    {
        $instance = $this->open();
        $task = TaskProjection::where('stage_key', 'avaliar')->sole();
        TaskDraft::create(['task_projection_id' => $task->id, 'user_id' => $this->dev('sup')->id, 'payload' => ['parecer' => 'rascunho']]);
        $this->as('cq')->getJson("/api/v1/process-instances/{$instance->id}")->assertOk()
            ->assertJsonPath('cancel', ['allowed' => true, 'blockedReason' => null, 'completedIntegrations' => []])->assertJsonPath('cancellation', null);

        $first = $this->cancel('cq', $instance, key: 'cancelar-1')->assertStatus(202)
            ->assertJsonPath('cancellation.status', 'requested')->assertJsonPath('cancellation.reason', 'Pedido aberto em duplicidade.');
        // mesma chave e mesmo corpo: a mesma resposta, sem novo comando
        $this->cancel('cq', $instance, key: 'cancelar-1')->assertStatus(202)->assertJsonPath('cancellation.requestedAt', $first->json('cancellation.requestedAt'));
        $this->assertSame(1, EngineCommand::where('command', EngineCommand::CANCEL)->count());
        $this->assertSame(0, TaskDraft::count(), 'rascunho da etapa aberta descartado');
        // pedido feito: ninguém conclui a etapa enquanto o engine não confirma
        $this->as('sup')->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => ['parecer' => 'ok']])->assertStatus(409)->assertJsonPath('code', 'instance_cancelling');
        $this->cancel('gestor', $instance)->assertStatus(409)->assertJsonPath('code', 'cancel_pending');

        $this->drainOutbox();
        $instance->refresh();
        $this->assertSame(ProcessInstance::CANCELLED, $instance->status);
        $this->assertSame('cancelado', $instance->result);
        $this->assertNotNull($instance->cancelled_at);
        $this->assertSame(TaskProjection::CANCELLED, $task->fresh()->status);
        $this->as('sup')->getJson('/api/v1/tasks?scope=groups')->assertOk()->assertJsonCount(0, 'data');
        $this->assertTrue(AuditEvent::where('action', 'instance.cancel_requested')->exists());
        $this->assertTrue(AuditEvent::where('action', 'instance.cancelled')->exists());

        // e-mail para quem tinha a etapa aberta; quem cancelou não recebe, nem o "encerrada" genérico
        $mail = NotificationMessage::where('event', 'instance.cancelled')->get();
        $this->assertSame(['user:'.$this->dev('sup')->id], $mail->pluck('recipient')->all());
        $this->assertStringContainsString('Motivo: Pedido aberto em duplicidade.', $mail->first()->body);
        $this->assertSame(0, NotificationMessage::where('event', 'instance.ended')->where('recipient', 'user:'.$this->dev('cq')->id)->count());

        $detail = $this->as('cq')->getJson("/api/v1/process-instances/{$instance->id}")->assertOk();
        $detail->assertJsonPath('cancellation.status', 'done')->assertJsonPath('cancellation.byName', $this->dev('cq')->name)
            ->assertJsonPath('cancel.allowed', false)->assertJsonPath('cancel.blockedReason', 'closed');
        $this->assertContains('instance.cancelled', array_column($this->as('cq')->getJson("/api/v1/process-instances/{$instance->id}/timeline")->json('data'), 'type'));
        $this->cancel('cq', $instance)->assertStatus(409)->assertJsonPath('code', 'instance_closed');
    }

    public function test_after_a_completed_stage_only_who_manages_processes_cancels(): void
    {
        $instance = $this->open();
        $this->engine->nextTasksOnComplete = ['conferir'];
        $task = TaskProjection::where('stage_key', 'avaliar')->sole();
        $this->as('sup')->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => ['parecer' => 'ok']])->assertStatus(202);
        $this->drainOutbox();

        $this->cancel('cq', $instance)->assertForbidden()->assertJsonPath('code', 'cancel_forbidden')->assertJsonPath('blockedReason', 'stage_completed');
        $this->cancel('sup', $instance)->assertForbidden()->assertJsonPath('blockedReason', 'forbidden');
        $this->cancel('ppcpm', $instance)->assertNotFound();

        $this->cancel('gestor', $instance)->assertStatus(202);
        $this->drainOutbox();
        $this->assertSame(ProcessInstance::CANCELLED, $instance->fresh()->status);
        $this->assertSame(['user:'.$this->dev('cq')->id, 'user:'.$this->dev('sup')->id], NotificationMessage::where('event', 'instance.cancelled')->orderBy('recipient')->pluck('recipient')->sort()->values()->all());
    }

    public function test_flow_can_forbid_the_requester_and_the_request_is_validated(): void
    {
        $instance = $this->open();
        $this->as('designer')->patchJson('/api/v1/flows/'.self::FLOW, ['requesterCanCancel' => false])->assertOk()->assertJsonPath('flow.requesterCanCancel', false);

        $this->cancel('cq', $instance)->assertForbidden()->assertJsonPath('blockedReason', 'requester_disabled');
        $this->as('gestor')->postJson("/api/v1/process-instances/{$instance->id}/cancel", ['reason' => 'Pedido aberto em duplicidade.'])->assertStatus(400)->assertJsonPath('code', 'idempotency_key_required');
        $this->cancel('gestor', $instance, ['reason' => 'curto'])->assertStatus(422);
    }

    public function test_completed_write_integrations_need_confirmation_and_are_not_undone(): void
    {
        $instance = $this->open();
        $stage = S::where('definition_version_id', $instance->definition_version_id)->where('stage_key', 'avaliar')->sole();
        AuditLogger::record('integration.completed', 'process_stage_version', $stage->id, ['operation' => 'ax.transferAndBlock', 'outputs' => []], $instance->id);

        $this->as('cq')->getJson("/api/v1/process-instances/{$instance->id}")->assertJsonCount(1, 'cancel.completedIntegrations')
            ->assertJsonPath('cancel.completedIntegrations.0.stageName', 'Avaliar');
        $this->cancel('cq', $instance)->assertStatus(409)->assertJsonPath('code', 'integrations_confirmation_required')->assertJsonCount(1, 'completedIntegrations');
        $this->cancel('cq', $instance, ['reason' => 'Pedido aberto em duplicidade.', 'confirmIntegrations' => true])->assertStatus(202);
    }

    public function test_lost_engine_response_is_reconciled_from_history(): void
    {
        $instance = $this->open();
        $this->engine->loseResponseOnce = ['delete'];

        $this->cancel('cq', $instance)->assertStatus(202);
        $this->drainOutbox();

        $command = EngineCommand::where('command', EngineCommand::CANCEL)->sole();
        $this->assertSame(EngineCommand::CONFIRMED, $command->state);
        $this->assertTrue($command->response['reconciled']);
        $this->assertSame(ProcessInstance::CANCELLED, $instance->fresh()->status);
    }

    public function test_cancel_waits_for_a_pending_completion_of_the_same_instance(): void
    {
        $instance = $this->open();
        $this->engine->nextTasksOnComplete = ['conferir'];
        $task = TaskProjection::where('stage_key', 'avaliar')->sole();
        $this->as('sup')->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => ['parecer' => 'ok']])->assertStatus(202);
        // o COMPLETE ainda não foi enviado: quem gerencia cancela; o CANCEL espera a vez
        $this->cancel('gestor', $instance)->assertStatus(202);
        $this->drainOutbox();

        $this->assertSame(TaskProjection::COMPLETED, $task->fresh()->status);
        $this->assertSame(TaskProjection::CANCELLED, TaskProjection::where('stage_key', 'conferir')->sole()->status);
        $this->assertSame(ProcessInstance::CANCELLED, $instance->fresh()->status);
    }
}
