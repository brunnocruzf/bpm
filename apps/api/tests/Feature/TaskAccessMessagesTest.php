<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Models\BpmGroup;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskProjection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** Quem não pode assumir ou responder recebe o motivo certo: falta de papel, outro grupo ou tarefa com outra pessoa. */
class TaskAccessMessagesTest extends TestCase
{
    use RefreshDatabase;

    private TaskProjection $task;

    private string $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $engine = FakeFlowable::install();
        $catalog = B::create([
            'key' => 'papel', 'name' => 'Papel', 'category' => 'Teste', 'prefix' => 'PAP',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('item', 'Item')]]],
                ['key' => 'analisar', 'name' => 'Análise da Qualidade', 'type' => S::USER_TASK, 'lane' => 'GEF', 'form' => ['components' => [F::text('parecer', 'Parecer')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'analisar'], ['analisar', 'fim']],
        ], $this->dev('designer'));
        app(PublishService::class)->publish($catalog->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
        $engine->nextTasksOnStart = ['abrir'];
        $engine->nextTasksOnComplete = ['analisar'];
        $this->as('cq')->withHeader('Idempotency-Key', 'k-'.Str::random(12))->postJson('/api/v1/process-instances', ['flowKey' => 'papel', 'data' => ['item' => 'x']])->assertStatus(202);
        $this->drainOutbox();
        $this->task = TaskProjection::where('stage_key', 'analisar')->sole();
        $this->group = (string) BpmGroup::where('key', 'GEF')->value('name');
        // do grupo GEF, sem o papel de executor de tarefas
        User::create(['username' => 'semfuncao', 'name' => 'Brunno Sem Papel', 'email' => 'semfuncao@bpm.btech.local', 'roles' => ['Bpm.Initiator', 'Bpm.Designer'], 'groups' => ['GEF'], 'is_active' => true]);
        // com o papel, mas de outro grupo
        User::create(['username' => 'forag', 'name' => 'Fora do Grupo', 'email' => 'forag@bpm.btech.local', 'roles' => ['Bpm.TaskWorker'], 'groups' => ['SUP'], 'is_active' => true]);
    }

    public function test_missing_role_is_told_apart_from_being_outside_the_group(): void
    {
        $noRole = $this->as('semfuncao')->postJson("/api/v1/tasks/{$this->task->id}/claim")->assertForbidden();
        $noRole->assertJsonPath('code', 'missing_role');
        $this->assertSame("Sua conta está no grupo {$this->group}, mas não tem o papel de executor de tarefas (Bpm.TaskWorker). Peça a um administrador.", $noRole->json('detail'));

        // quem vê a solicitação mas é de outro grupo (aqui, um administrador): fora do grupo, nunca "falta de papel"
        $outside = $this->as('admin')->postJson("/api/v1/tasks/{$this->task->id}/claim")->assertForbidden();
        $outside->assertJsonPath('code', 'not_in_group');
        $this->assertSame("Esta tarefa é do grupo {$this->group}, e a sua conta não pertence a ele.", $outside->json('detail'));
    }

    public function test_completing_without_the_role_gives_the_same_reason(): void
    {
        $res = $this->as('semfuncao')->withHeader('Idempotency-Key', 'k-'.Str::random(12))->postJson("/api/v1/tasks/{$this->task->id}/complete", ['data' => ['parecer' => 'x']])->assertForbidden();

        $res->assertJsonPath('code', 'missing_role');
        $this->assertStringContainsString('Bpm.TaskWorker', $res->json('detail'));
    }

    public function test_a_task_with_someone_else_says_so_and_the_claim_stays_a_conflict(): void
    {
        $this->as('gef')->postJson("/api/v1/tasks/{$this->task->id}/claim")->assertOk();

        $this->as('semfuncao')->postJson("/api/v1/tasks/{$this->task->id}/claim")->assertStatus(409)->assertJsonPath('code', 'task_unavailable');
        $view = $this->as('semfuncao')->getJson("/api/v1/tasks/{$this->task->id}")->assertOk();
        $this->assertSame(['assigned_to_other', 'Esta tarefa está com Gabriel — GEF.'], [$view->json('workBlock.code'), $view->json('workBlock.message')]);
        $this->assertSame('assigned_to_other', $view->json('claimBlock.code'));
    }

    public function test_the_task_exposes_the_reason_and_nothing_when_the_person_can_work(): void
    {
        $blocked = $this->as('semfuncao')->getJson("/api/v1/tasks/{$this->task->id}")->assertOk();
        $this->assertFalse($blocked->json('canWork'));
        $this->assertSame('missing_role', $blocked->json('workBlock.code'));
        $this->assertSame('missing_role', $blocked->json('claimBlock.code'));
        $this->assertSame('reassign_forbidden', $blocked->json('reassignBlock.code'));
        $this->assertSame(['code', 'message'], array_keys($blocked->json('workBlock')));

        $ok = $this->as('gef')->getJson("/api/v1/tasks/{$this->task->id}")->assertOk();
        $this->assertTrue($ok->json('canWork'));
        $this->assertNull($ok->json('workBlock'));
        $this->assertNull($ok->json('claimBlock'));

        $list = $this->as('semfuncao')->getJson('/api/v1/tasks?scope=group')->json('data');
        foreach ($list ?? [] as $item) {
            $this->assertArrayHasKey('workBlock', $item);
        }
    }

    public function test_reassigning_to_someone_without_the_role_or_outside_the_group_says_why(): void
    {
        $noRole = $this->as('admin')->postJson("/api/v1/tasks/{$this->task->id}/reassign", ['userId' => $this->dev('semfuncao')->id, 'justification' => 'Cobrir a ausência.'])->assertStatus(422);
        $this->assertSame("Brunno Sem Papel está no grupo {$this->group}, mas não tem o papel de executor de tarefas (Bpm.TaskWorker). Peça a um administrador.", $noRole->json('errors.userId.0'));

        $outside = $this->as('admin')->postJson("/api/v1/tasks/{$this->task->id}/reassign", ['userId' => $this->dev('forag')->id, 'justification' => 'Cobrir a ausência.'])->assertStatus(422);
        $this->assertSame("Fora do Grupo não pertence ao grupo {$this->group}, que é o responsável por esta tarefa.", $outside->json('errors.userId.0'));
    }

    public function test_passing_to_a_colleague_without_the_role_says_why(): void
    {
        $this->as('gef')->postJson("/api/v1/tasks/{$this->task->id}/claim")->assertOk();
        $this->task->stage->update(['config' => ['allowPass' => true]]);

        $res = $this->as('gef')->postJson("/api/v1/tasks/{$this->task->id}/pass", ['userId' => $this->dev('semfuncao')->id, 'justification' => 'Preciso me ausentar hoje.'])->assertStatus(422);
        $this->assertStringContainsString('Bpm.TaskWorker', $res->json('errors.userId.0'));
        $self = $this->as('gef')->postJson("/api/v1/tasks/{$this->task->id}/pass", ['userId' => $this->dev('gef')->id, 'justification' => 'Preciso me ausentar hoje.'])->assertStatus(422);
        $this->assertSame('Escolha um colega: não dá para passar a tarefa a você mesmo.', $self->json('errors.userId.0'));
    }
}
