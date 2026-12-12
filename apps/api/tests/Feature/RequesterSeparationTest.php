<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Models\AuditEvent;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskProjection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** Segregação de funções por etapa (config.separation): desligada por padrão, ligada em qualquer fluxo. */
class RequesterSeparationTest extends TestCase
{
    use RefreshDatabase;

    private function spec(?array $separation, string $key = 'sep_flow'): array
    {
        $approval = ['key' => 'aprovar', 'name' => 'Aprovar', 'type' => S::USER_TASK, 'lane' => 'GEF', 'form' => ['components' => [F::textarea('parecer', 'Parecer')]]];
        if ($separation !== null) {
            $approval['config'] = ['separation' => $separation];
        }

        return [
            'key' => $key, 'name' => 'Segregação', 'category' => 'Teste', 'prefix' => 'SEG',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'CQ'],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('item', 'Item')]]],
                $approval,
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'aprovar'], ['aprovar', 'fim']],
        ];
    }

    private function problems(array $spec): string
    {
        try {
            B::create($spec, $this->dev('designer'));

            return '';
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
    }

    public function test_the_option_needs_an_existing_contingency_group(): void
    {
        $this->seedIdentity();

        $this->assertStringContainsString('escolha um grupo de contingência existente para quando quem abriu a solicitação', $this->problems($this->spec(['blockRequester' => true])));
        $this->assertStringContainsString('escolha um grupo de contingência existente para quando quem abriu a solicitação', $this->problems($this->spec(['blockRequester' => true, 'fallbackGroup' => 'NAO_EXISTE'])));
        $this->assertSame('', $this->problems($this->spec(['blockRequester' => true, 'fallbackGroup' => 'SUP'], 'ok_flow')));
    }

    public function test_the_option_is_off_by_default_and_changes_nothing_for_existing_flows(): void
    {
        $this->seedIdentity();
        $engine = FakeFlowable::install();
        app(PublishService::class)->publish(B::create($this->spec(null), $this->dev('designer'))->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
        $this->dev('cq')->update(['groups' => ['CQ', 'GEF']]); // quem abre também é do grupo que aprova

        $engine->nextTasksOnStart = ['abrir'];
        $engine->nextTasksOnComplete = ['aprovar'];
        $this->as('cq')->withHeader('Idempotency-Key', 'k-'.Str::random(12))->postJson('/api/v1/process-instances', ['flowKey' => 'sep_flow', 'data' => ['item' => 'X']])->assertStatus(202);
        $this->drainOutbox();

        $task = TaskProjection::where('stage_key', 'aprovar')->sole();
        $this->assertSame('GEF', $task->candidate_group);
        $this->as('cq')->postJson("/api/v1/tasks/{$task->id}/claim")->assertOk();
        $this->assertSame(0, AuditEvent::where('action', 'task.requester_blocked')->count());
    }

    public function test_when_on_the_requester_is_blocked_while_others_in_the_group_keep_working(): void
    {
        $this->seedIdentity();
        $engine = FakeFlowable::install();
        app(PublishService::class)->publish(B::create($this->spec(['blockRequester' => true, 'fallbackGroup' => 'SUP']), $this->dev('designer'))->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
        $this->dev('cq')->update(['groups' => ['CQ', 'GEF']]);

        $engine->nextTasksOnStart = ['abrir'];
        $engine->nextTasksOnComplete = ['aprovar'];
        $this->as('cq')->withHeader('Idempotency-Key', 'k-'.Str::random(12))->postJson('/api/v1/process-instances', ['flowKey' => 'sep_flow', 'data' => ['item' => 'X']])->assertStatus(202);
        $this->drainOutbox();

        $task = TaskProjection::where('stage_key', 'aprovar')->sole();
        $this->assertSame('GEF', $task->candidate_group, 'o grupo tem outro membro (gef): a tarefa não sai dele');
        $this->as('cq')->postJson("/api/v1/tasks/{$task->id}/claim")->assertForbidden()->assertJsonPath('code', 'requester_blocked');
        $this->as('gef')->postJson("/api/v1/tasks/{$task->id}/claim")->assertOk();
        $this->assertSame(ProcessInstance::sole()->requester_id, $this->dev('cq')->id);
    }
}
