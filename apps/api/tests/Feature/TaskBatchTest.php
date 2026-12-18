<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint as B;
use App\Flow\FormSchemaService;
use App\Flow\PublishService;
use App\Flow\SimpleApproval;
use App\Flow\VersionService;
use App\Forms\FormioBuilder as F;
use App\Models\AuditEvent;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskProjection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** M12: ações em lote na caixa de tarefas. */
class TaskBatchTest extends TestCase
{
    use RefreshDatabase;

    private FakeFlowable $engine;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('attachments_local');
        $this->seedIdentity();
        $this->engine = FakeFlowable::install();
        $catalog = B::create([
            'key' => 'lote', 'name' => 'Lote', 'category' => 'Qualidade', 'prefix' => 'LOT',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abertura', 'name' => 'Abertura', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('item', 'Item')]]],
                ['key' => 'aprovar', 'name' => 'Aprovar', 'type' => S::USER_TASK, 'lane' => 'GEF', 'config' => ['simpleApproval' => true], 'form' => ['components' => [
                    F::radio('decisao', 'Decisão', ['aprovar' => 'Aprovar', 'reprovar' => 'Reprovar'], ['required' => true]),
                    F::textarea('obs', 'Observação'),
                ]]],
                ['key' => 'conferir', 'name' => 'Conferir', 'type' => S::USER_TASK, 'lane' => 'GEF', 'config' => ['simpleApproval' => true], 'form' => ['components' => [
                    F::radio('ok', 'Conferido', ['sim' => 'Sim', 'nao' => 'Não'], ['required' => true]),
                    F::text('nota', 'Nota', ['required' => true]),
                ]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abertura'], ['abertura', 'aprovar'], ['aprovar', 'conferir'], ['conferir', 'fim']],
        ], $this->dev('designer'));
        $this->catalog = $catalog;
        app(PublishService::class)->publish($catalog->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
    }

    private $catalog;

    /** @var list<string> */
    private array $seen = [];

    private function task(string $stage = 'aprovar'): TaskProjection
    {
        $this->engine->nextTasksOnStart = ['abertura'];
        $this->engine->nextTasksOnComplete = [$stage];
        $this->as('cq')->withHeader('Idempotency-Key', 'k-'.Str::random(12))
            ->postJson('/api/v1/process-instances', ['flowKey' => 'lote', 'data' => ['item' => 'Parafuso']])->assertStatus(202);
        $this->drainOutbox();

        // várias tarefas criadas no mesmo segundo: a nova é a que ainda não foi devolvida
        $task = TaskProjection::where('stage_key', $stage)->whereNotIn('id', $this->seen)->firstOrFail();
        $this->seen[] = $task->id;

        return $task;
    }

    /** @param array<string,mixed> $body */
    private function batch(string $user, array $body, ?string $key = null)
    {
        return $this->as($user)->withHeader('Idempotency-Key', $key ?? 'lote-'.Str::random(12))->postJson('/api/v1/tasks/batch', $body);
    }

    public function test_claim_in_batch_reports_each_item_and_a_failure_does_not_undo_the_others(): void
    {
        $a = $this->task();
        $b = $this->task();
        $this->as('gef')->postJson("/api/v1/tasks/{$b->id}/claim")->assertOk();
        $c = $this->task();
        $other = User::create(['username' => 'gef2', 'name' => 'Helena', 'email' => 'gef2@bpm.btech.local', 'roles' => ['Bpm.TaskWorker'], 'groups' => ['GEF'], 'is_active' => true]);
        $this->as('gef2')->postJson("/api/v1/tasks/{$b->id}/claim")->assertStatus(409);

        $res = $this->batch('gef2', ['action' => 'claim', 'taskIds' => [$a->id, $b->id, (string) Str::uuid(), $c->id]])->assertOk();

        $res->assertJsonPath('total', 4)->assertJsonPath('succeeded', 2)->assertJsonPath('failed', 2);
        $items = $res->json('items');
        $this->assertSame([true, false, false, true], array_column($items, 'ok'));
        $this->assertSame('task_unavailable', $items[1]['code']);
        $this->assertSame('Esta tarefa já foi assumida por outra pessoa ou não está mais disponível.', $items[1]['message']);
        $this->assertSame('not_found', $items[2]['code']);
        $this->assertSame($a->instance->number, $items[0]['number']);
        $this->assertSame($other->id, $a->fresh()->assignee_id);
        $this->assertSame($other->id, $c->fresh()->assignee_id);
        $this->assertSame(2, AuditEvent::where('action', 'task.claimed')->where('actor_id', $other->id)->count());
        $audit = AuditEvent::where('action', 'task.batch')->firstOrFail();
        $this->assertSame(2, $audit->data['succeeded']);
    }

    public function test_idempotency_key_is_required_and_replays_the_same_result(): void
    {
        $a = $this->task();
        $this->as('gef')->postJson('/api/v1/tasks/batch', ['action' => 'claim', 'taskIds' => [$a->id]])->assertStatus(400)->assertJsonPath('code', 'idempotency_key_required');

        $first = $this->batch('gef', ['action' => 'claim', 'taskIds' => [$a->id]], 'chave-do-lote-1')->assertOk();
        $again = $this->batch('gef', ['action' => 'claim', 'taskIds' => [$a->id]], 'chave-do-lote-1')->assertOk();
        $this->assertSame($first->json('batchId'), $again->json('batchId'));
        $again->assertHeader('Idempotency-Replayed', 'true');
        $this->assertSame(1, AuditEvent::where('action', 'task.batch')->count());
    }

    public function test_batch_is_limited_to_fifty_distinct_tasks(): void
    {
        $ids = array_map(fn () => (string) Str::uuid(), range(1, 51));
        $this->batch('gef', ['action' => 'claim', 'taskIds' => $ids])->assertStatus(422)->assertJsonPath('errors.taskIds.0', 'Selecione até 50 tarefas por vez.');
        $one = (string) Str::uuid();
        $this->batch('gef', ['action' => 'claim', 'taskIds' => [$one, $one]])->assertStatus(422);
        $this->batch('gef', ['action' => 'claim', 'taskIds' => []])->assertStatus(422);
    }

    public function test_release_in_batch_follows_the_single_task_rules(): void
    {
        $mine = $this->task();
        $notMine = $this->task();
        $this->as('gef')->postJson("/api/v1/tasks/{$mine->id}/claim")->assertOk();
        User::create(['username' => 'gef2', 'name' => 'Helena', 'email' => 'gef2@bpm.btech.local', 'roles' => ['Bpm.TaskWorker'], 'groups' => ['GEF'], 'is_active' => true]);
        $this->as('gef2')->postJson("/api/v1/tasks/{$notMine->id}/claim")->assertOk();

        $res = $this->batch('gef', ['action' => 'release', 'taskIds' => [$mine->id, $notMine->id]])->assertOk();

        $this->assertSame([true, false], array_column($res->json('items'), 'ok'));
        $this->assertSame('task_not_claimed', $res->json('items.1.code'));
        $this->assertSame(TaskProjection::OPEN, $mine->fresh()->status);
    }

    public function test_reassign_in_batch_needs_manage_permission_a_reason_and_accepts_user_or_group(): void
    {
        $a = $this->task();
        $b = $this->task();
        $target = User::create(['username' => 'gef2', 'name' => 'Helena', 'email' => 'gef2@bpm.btech.local', 'roles' => ['Bpm.TaskWorker'], 'groups' => ['GEF'], 'is_active' => true]);
        $body = ['action' => 'reassign', 'taskIds' => [$a->id, $b->id], 'target' => ['type' => 'user', 'id' => $target->id], 'justification' => 'Equipe reorganizada nesta semana.'];

        $denied = $this->batch('gef', $body)->assertOk();
        $this->assertSame([false, false], array_column($denied->json('items'), 'ok'));
        $this->assertSame('forbidden', $denied->json('items.0.code'));

        $this->batch('admin', ['justification' => 'curto'] + $body)->assertStatus(422);
        $ok = $this->batch('admin', $body)->assertOk()->assertJsonPath('succeeded', 2);
        $this->assertSame($target->id, $a->fresh()->assignee_id);
        $this->assertSame('manager', AuditEvent::where('action', 'task.reassigned')->latest('occurred_at')->first()->data['by']);
        $this->assertNotEmpty($ok->json('batchId'));

        $toGroup = ['target' => ['type' => 'group', 'id' => 'FISCAL']] + $body;
        $this->batch('admin', $toGroup)->assertOk()->assertJsonPath('succeeded', 2);
        $moved = $a->fresh();
        $this->assertSame('FISCAL', $moved->candidate_group);
        $this->assertNull($moved->assignee_id);
        $this->assertSame(TaskProjection::OPEN, $moved->status);

        $missing = $this->batch('admin', ['target' => ['type' => 'group', 'id' => 'NAO_EXISTE']] + $body)->assertOk();
        $this->assertSame('O grupo de destino não existe.', $missing->json('items.0.message'));
    }

    public function test_complete_in_batch_only_runs_simple_approval_stages(): void
    {
        $a = $this->task('aprovar');
        $b = $this->task('aprovar');
        $notSimple = $this->task('conferir');
        foreach ([$a, $b, $notSimple] as $t) {
            $this->as('gef')->postJson("/api/v1/tasks/{$t->id}/claim")->assertOk();
        }
        $this->engine->nextTasksOnComplete = [];

        $list = $this->as('gef')->getJson('/api/v1/tasks?scope=mine')->assertOk()->json('data');
        $byId = array_column($list, null, 'id');
        $this->assertTrue($byId[$a->id]['simpleApproval']);
        $this->assertTrue($byId[$a->id]['canCompleteInBatch']);
        $this->assertFalse($byId[$notSimple->id]['simpleApproval'], 'a marca não vale com outro obrigatório no formulário');

        $res = $this->batch('gef', ['action' => 'complete', 'taskIds' => [$a->id, $notSimple->id, $b->id], 'decision' => 'reject', 'note' => 'Fora da política.'])->assertOk();

        $this->assertSame([true, false, true], array_column($res->json('items'), 'ok'));
        $this->assertSame('not_simple_approval', $res->json('items.1.code'));
        $this->assertSame(TaskProjection::COMPLETING, $a->fresh()->status);
        $this->assertSame(TaskProjection::CLAIMED, $notSimple->fresh()->status);
        $submission = $a->instance->submissions()->where('task_projection_id', $a->id)->firstOrFail();
        $this->assertSame('reprovar', $submission->payload['decisao']);
        $event = AuditEvent::where('action', 'task.completed')->where('entity_id', $a->id)->firstOrFail();
        $this->assertSame('Fora da política.', $event->data['batchNote']);
        $this->assertSame('reject', $event->data['batchDecision']);

        $this->batch('gef', ['action' => 'complete', 'taskIds' => [$b->id]])->assertStatus(422);
    }

    public function test_complete_in_batch_checks_access_to_each_task(): void
    {
        $a = $this->task('aprovar');

        $res = $this->batch('fiscal', ['action' => 'complete', 'taskIds' => [$a->id], 'decision' => 'approve'])->assertOk();

        $this->assertFalse($res->json('items.0.ok'));
        $this->assertSame(TaskProjection::OPEN, $a->fresh()->status);
    }

    public function test_simple_approval_is_dropped_with_a_warning_when_the_form_gains_a_required_field(): void
    {
        $stage = S::where('stage_key', 'aprovar')->firstOrFail();
        $this->assertTrue(SimpleApproval::forStage($stage)['ok']);
        // a versão publicada é imutável: o teste usa o serviço sobre um rascunho novo
        $draft = app(VersionService::class)->createDraft($this->catalog->fresh(), $this->dev('designer'));
        $draftStage = S::where('definition_version_id', $draft->id)->where('stage_key', 'aprovar')->firstOrFail();
        $this->assertTrue($draftStage->configValue('simpleApproval'));

        $service = app(FormSchemaService::class);
        $schema = ['components' => [
            F::radio('decisao', 'Decisão', ['aprovar' => 'Aprovar', 'reprovar' => 'Reprovar'], ['required' => true]),
            F::text('extra', 'Extra', ['required' => true]),
        ]];
        $service->save($draftStage->form, $schema, null, $this->dev('designer'));

        $this->assertNull($draftStage->fresh()->configValue('simpleApproval'));
        $this->assertSame([[
            'code' => 'simple_approval_off', 'stageKey' => 'aprovar',
            'message' => 'Esta etapa deixou de ser aprovação simples: o formulário tem mais de um campo obrigatório.',
        ]], $service->warnings());
    }

    public function test_marking_a_stage_that_does_not_qualify_is_refused(): void
    {
        $this->assertSame('multiple_required', SimpleApproval::evaluate(['components' => [
            F::radio('ok', 'Ok', ['sim' => 'Sim', 'nao' => 'Não'], ['required' => true]), F::text('nota', 'Nota', ['required' => true]),
        ]])['reason']);
        $this->assertSame('no_decision', SimpleApproval::evaluate(['components' => [F::text('nota', 'Nota')]])['reason']);
        $this->assertSame('not_a_choice', SimpleApproval::evaluate(['components' => [F::text('nota', 'Nota', ['required' => true])]])['reason']);
        $this->assertSame('options_unclear', SimpleApproval::evaluate(['components' => [F::radio('x', 'X', ['a' => 'Alpha', 'b' => 'Beta'], ['required' => true])]])['reason']);
        $ok = SimpleApproval::evaluate(['components' => [F::select('x', 'X', ['1' => 'Sim', '2' => 'Não'], ['required' => true])]]);
        $this->assertSame(['ok' => true, 'reason' => null, 'field' => 'x', 'approve' => '1', 'reject' => '2'], $ok);
    }
}
