<?php

namespace Tests\Feature;

use App\Approval\MultiApproval;
use App\Flow\BpmnGenerator;
use App\Flow\FlowBlueprint as B;
use App\Flow\FlowGraph;
use App\Flow\FlowPresenter;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Models\ApprovalRound;
use App\Models\AuditEvent;
use App\Models\EngineCommand;
use App\Models\NotificationMessage;
use App\Models\ProcessCatalog;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskProjection;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** N11: aprovação por várias pessoas (rodada, regra de conclusão, voto oculto até a decisão). */
class MultiApprovalTest extends TestCase
{
    use RefreshDatabase;

    private FakeFlowable $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $this->engine = FakeFlowable::install();
        foreach (['comite2' => 'Marta — Comitê', 'comite3' => 'Gisele — Comitê'] as $username => $name) {
            User::create(['username' => $username, 'name' => $name, 'email' => "$username@bpm.btech.local", 'roles' => ['Bpm.TaskWorker'], 'groups' => ['COMITE'], 'is_active' => true]);
        }
    }

    /** @param array<string,mixed> $approval */
    private function publish(array $approval = []): void
    {
        $spec = [
            'key' => 'urgencia', 'name' => 'Urgência', 'category' => 'Teste', 'prefix' => 'URG',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('item', 'Item')]]],
                ['key' => 'aprovar', 'name' => 'Avaliação de urgência', 'type' => S::USER_TASK, 'lane' => 'COMITE',
                    'config' => ['multiApproval' => $approval + ['approvers' => ['source' => 'group', 'group' => 'COMITE'], 'mode' => 'parallel', 'rule' => ['type' => 'majority'], 'showWho' => true]],
                    'form' => ['components' => [
                        F::radio('decisao', 'Decisão', ['aprovar' => 'Aprovar', 'reprovar' => 'Reprovar'], ['required' => true]),
                        F::text('justificativa', 'Justificativa', ['required' => true]),
                    ]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'aprovar'], ['aprovar', 'fim']],
        ];
        $version = B::create($spec, $this->dev('designer'))->latestVersion();
        app(PublishService::class)->publish($version, $this->dev('publisher'));
        $this->drainOutbox();
    }

    /** Abre a solicitação e leva até as tarefas dos aprovadores. @return list<TaskProjection> */
    private function startRound(int $voters = 3): array
    {
        $this->engine->nextTasksOnStart = ['abrir'];
        $this->engine->nextTasksOnComplete = array_fill(0, $voters, 'aprovar');
        $this->as('cq')->withHeader('Idempotency-Key', 'k-'.Str::random(12))->postJson('/api/v1/process-instances', ['flowKey' => 'urgencia', 'data' => ['item' => 'Parafuso']])->assertStatus(202);
        $this->drainOutbox();

        return TaskProjection::where('stage_key', 'aprovar')->orderBy('approval_position')->get()->all();
    }

    private function vote(TaskProjection $task, string $vote, string $why = 'Motivo.')
    {
        $user = User::findOrFail($task->assignee_id);

        return $this->as($user->username)->withHeader('Idempotency-Key', 'v-'.Str::random(12))
            ->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => ['decisao' => $vote, 'justificativa' => $why]]);
    }

    public function test_each_approver_gets_a_task_with_position_and_the_round_opens(): void
    {
        $this->publish();
        $tasks = $this->startRound();

        $this->assertCount(3, $tasks);
        $this->assertSame([1, 2, 3], array_map(fn ($t) => $t->approval_position, $tasks));
        $this->assertCount(3, array_unique(array_map(fn ($t) => $t->assignee_id, $tasks)));
        $this->assertSame([TaskProjection::CLAIMED], array_values(array_unique(array_map(fn ($t) => $t->status, $tasks))));
        $round = ApprovalRound::sole();
        $this->assertSame([ApprovalRound::OPEN, 3, 'parallel'], [$round->status, $round->total, $round->mode]);

        $user = User::findOrFail($tasks[1]->assignee_id);
        $detail = $this->as($user->username)->getJson("/api/v1/tasks/{$tasks[1]->id}")->assertOk();
        $detail->assertJsonPath('approval.label', 'Aprovação 2 de 3')->assertJsonPath('approval.total', 3)->assertJsonPath('approval.decided', false);
        $this->assertStringContainsString('Vale a maioria', $detail->json('approval.ruleText'));
        $this->assertCount(3, $detail->json('approval.roster'));
        $this->assertSame('Aprovação 2 de 3', $detail->json('approval.label'));
        $this->assertTrue(collect($detail->json('approval.roster'))->firstWhere('isYou', true) !== null);
    }

    public function test_majority_decides_cancels_the_rest_and_sends_the_result_to_the_engine(): void
    {
        $this->publish();
        [$a, $b, $c] = $this->startRound();

        $this->vote($a, 'aprovar')->assertStatus(202);
        $round = ApprovalRound::sole();
        $this->assertSame([null, 1], [$round->result, $round->approvals]);
        $first = EngineCommand::where('task_projection_id', $a->id)->firstOrFail();
        $this->assertFalse($first->payload['variables']['aprovacao_aprovar_decidida']);

        $this->vote($b, 'aprovar')->assertStatus(202);

        $round = $round->fresh();
        $this->assertSame([ApprovalRound::DECIDED, 'aprovado', 2, 0], [$round->status, $round->result, $round->approvals, $round->rejections]);
        $this->assertSame(TaskProjection::CANCELLED, $c->fresh()->status);
        $decisive = EngineCommand::where('task_projection_id', $b->id)->firstOrFail()->payload['variables'];
        $this->assertTrue($decisive['aprovacao_aprovar_decidida']);
        $this->assertSame('aprovado', $decisive['aprovacao_aprovar_resultado']);
        $this->assertSame([2, 0], [$decisive['aprovacao_aprovar_aprovacoes'], $decisive['aprovacao_aprovar_reprovacoes']]);
        $cancel = AuditEvent::where('action', 'approval.vote_cancelled')->sole();
        $this->assertSame('decisão já tomada', $cancel->data['reason']);

        // avisos: o solicitante recebe e-mail e sino com o resultado agregado; quem não respondeu recebe só o sino, e ninguém vê voto
        $titleDecided = 'Aprovação concluída: Avaliação de urgência (aprovada)';
        $bell = UserNotification::where('type', 'approval_decided')->get();
        $this->assertSame([$this->dev('cq')->id, $titleDecided], [$bell->sole()->user_id, $bell->sole()->title]);
        $mail = NotificationMessage::where('event', 'approval.decided')->sole();
        $this->assertSame($this->dev('cq')->id, $mail->recipient_user_id);
        $this->assertStringContainsString('Aprovada por 2 de 3', $mail->body);
        $this->assertStringNotContainsString('Motivo.', $mail->body);
        $cancelled = UserNotification::where('type', 'approval_cancelled')->get();
        $this->assertSame([$c->assignee_id, 'Decisão já tomada: Avaliação de urgência — sua resposta não é mais necessária'], [$cancelled->sole()->user_id, $cancelled->sole()->title]);
        $this->assertSame(0, NotificationMessage::where('recipient_user_id', $c->assignee_id)->where('event', 'approval.decided')->count());

        // a tarefa que sobrou não aceita mais resposta
        $this->vote($c, 'aprovar')->assertStatus(409);
    }

    public function test_votes_stay_hidden_until_the_decision(): void
    {
        $this->publish();
        [$a, $b] = $this->startRound();
        $voterA = User::findOrFail($a->assignee_id);
        $voterB = User::findOrFail($b->assignee_id);
        $instance = ProcessInstance::sole();

        $this->vote($a, 'aprovar', 'Item já está parado na linha.')->assertStatus(202);

        // quem só vê a solicitação: sabe quem respondeu, não o voto
        $panel = $this->as('admin')->getJson("/api/v1/process-instances/{$instance->id}/approvals")->assertOk()->json('data.0');
        $this->assertSame([1, false, null], [$panel['answered'], $panel['decided'], $panel['approvals']]);
        $mine = collect($panel['voters'])->firstWhere('userId', $voterA->id);
        $this->assertSame(['responded', null, null], [$mine['status'], $mine['vote'], $mine['justification']]);
        $timeline = collect($this->as('admin')->getJson("/api/v1/process-instances/{$instance->id}/timeline")->json('data'))->firstWhere('type', 'approval.voted');
        $this->assertSame($voterA->name.' respondeu', $timeline['title']);
        $this->assertSame('', $timeline['detail']);
        $this->assertStringNotContainsString('parado na linha', json_encode($this->as('admin')->getJson("/api/v1/process-instances/{$instance->id}")->json('history')));

        // o próprio autor vê o seu voto
        $own = collect($this->as($voterA->username)->getJson("/api/v1/process-instances/{$instance->id}/approvals")->json('data.0.voters'))->firstWhere('userId', $voterA->id);
        $this->assertSame('approve', $own['vote']);
        // e o segundo aprovador não vê o do primeiro na tarefa
        $this->assertStringNotContainsString('parado na linha', json_encode($this->as($voterB->username)->getJson("/api/v1/tasks/{$b->id}")->json('history')));

        $this->vote($b, 'aprovar')->assertStatus(202);

        $panel = $this->as('admin')->getJson("/api/v1/process-instances/{$instance->id}/approvals")->json('data.0');
        $this->assertSame(['Aprovado por 2 de 3', true, 'aprovado'], [$panel['summary'], $panel['decided'], $panel['result']]);
        $shown = collect($panel['voters'])->firstWhere('userId', $voterA->id);
        $this->assertSame(['approve', 'Item já está parado na linha.'], [$shown['vote'], $shown['justification']]);
        $this->assertSame('cancelled', collect($panel['voters'])->firstWhere('status', 'cancelled')['status']);
        $events = collect($this->as('admin')->getJson("/api/v1/process-instances/{$instance->id}/timeline")->json('data'));
        $this->assertSame($voterA->name.' aprovou', $events->firstWhere('type', 'approval.voted')['title']);
        $this->assertStringStartsWith('Etapa "Avaliação de urgência" concluída: aprovado (2 de 3)', $events->firstWhere('type', 'approval.decided')['title']);
        $this->assertNotNull($events->firstWhere('type', 'approval.vote_cancelled'));
    }

    public function test_rejection_rules(): void
    {
        $rule = fn (string $type, bool $now = false, int $min = 0) => MultiApproval::outcome(['type' => $type, 'min' => $min, 'rejectEndsNow' => $now], 3, ...[0, 0]);
        $this->assertNull($rule('all'));

        $o = fn (array $r, int $a, int $x, int $total = 3) => MultiApproval::outcome($r, $total, $a, $x);
        // todos aprovam
        $this->assertNull($o(['type' => 'all'], 2, 0));
        $this->assertSame('aprovado', $o(['type' => 'all'], 3, 0));
        $this->assertNull($o(['type' => 'all'], 1, 1)); // espera os demais
        $this->assertSame('reprovado', $o(['type' => 'all', 'rejectEndsNow' => true], 0, 1)); // encerra na hora
        $this->assertSame('reprovado', $o(['type' => 'all'], 2, 1));
        // maioria
        $this->assertNull($o(['type' => 'majority'], 1, 1));
        $this->assertSame('reprovado', $o(['type' => 'majority'], 1, 2));
        $this->assertSame('reprovado', $o(['type' => 'majority'], 2, 2, 4)); // empate com todos respondidos
        // primeiro que responder
        $this->assertSame('reprovado', $o(['type' => 'first'], 0, 1));
        $this->assertSame('aprovado', $o(['type' => 'first'], 1, 0));
        // pelo menos N
        $this->assertSame('aprovado', $o(['type' => 'min', 'min' => 2], 2, 0));
        $this->assertNull($o(['type' => 'min', 'min' => 2], 1, 1));
        $this->assertSame('reprovado', $o(['type' => 'min', 'min' => 2], 1, 2)); // não dá mais para chegar a 2
    }

    public function test_reject_ends_now_decides_with_the_first_rejection(): void
    {
        $this->publish(['rule' => ['type' => 'all'], 'rejectEndsNow' => true]);
        [$a, $b, $c] = $this->startRound();

        $this->vote($a, 'reprovar', 'Falta evidência.')->assertStatus(202);

        $round = ApprovalRound::where('status', ApprovalRound::DECIDED)->sole();
        $this->assertSame([ApprovalRound::DECIDED, 'reprovado', 1], [$round->status, $round->result, $round->rejections]);
        $this->assertSame([TaskProjection::CANCELLED, TaskProjection::CANCELLED], [$b->fresh()->status, $c->fresh()->status]);
        $this->assertSame('reprovado', EngineCommand::where('task_projection_id', $a->id)->firstOrFail()->payload['variables']['aprovacao_aprovar_resultado']);
    }

    public function test_sequential_mode_creates_one_task_at_a_time_in_order(): void
    {
        $this->publish(['mode' => 'sequential', 'rule' => ['type' => 'all']]);
        $this->engine->nextTasksOnStart = ['abrir'];
        $this->engine->nextTasksOnComplete = ['aprovar'];
        $this->as('cq')->withHeader('Idempotency-Key', 'k-'.Str::random(12))->postJson('/api/v1/process-instances', ['flowKey' => 'urgencia', 'data' => ['item' => 'X']])->assertStatus(202);
        $this->drainOutbox();

        $first = TaskProjection::where('stage_key', 'aprovar')->sole();
        $this->assertSame(1, $first->approval_position);
        $panel = $this->as('admin')->getJson('/api/v1/process-instances/'.ProcessInstance::sole()->id.'/approvals')->json('data.0');
        $this->assertSame(['responded' => 0, 'pending' => 3], ['responded' => $panel['answered'], 'pending' => collect($panel['voters'])->where('status', 'pending')->count()]);

        $this->engine->nextTasksOnComplete = ['aprovar'];
        $this->vote($first, 'aprovar')->assertStatus(202);
        $this->drainOutbox();

        $second = TaskProjection::where('stage_key', 'aprovar')->where('approval_position', 2)->sole();
        $this->assertNotSame($first->assignee_id, $second->assignee_id);
    }

    public function test_flow_validation_requires_approvers_and_the_decision_field(): void
    {
        $bad = fn (array $approval, array $form) => (function () use ($approval, $form) {
            ProcessCatalog::query()->delete();
            try {
                B::create(['key' => 'val', 'name' => 'Val', 'category' => 'T', 'prefix' => 'VAL', 'stages' => [
                    ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                    ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('item', 'Item')]]],
                    ['key' => 'aprovar', 'name' => 'Aprovar', 'type' => S::USER_TASK, 'config' => ['multiApproval' => $approval], 'form' => ['components' => $form]],
                    ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
                ], 'transitions' => [['inicio', 'abrir'], ['abrir', 'aprovar'], ['aprovar', 'fim']]], $this->dev('designer'));

                return '';
            } catch (\RuntimeException $e) {
                return $e->getMessage();
            }
        })();
        $decision = [F::radio('decisao', 'Decisão', ['aprovar' => 'Aprovar', 'reprovar' => 'Reprovar'], ['required' => true])];

        $this->assertStringContainsString('escolha um grupo existente', $bad(['approvers' => ['source' => 'group']], $decision));
        $this->assertStringContainsString('escolha ao menos um aprovador', $bad(['approvers' => ['source' => 'list', 'users' => []]], $decision));
        $this->assertStringContainsString('Aprovar e Reprovar', $bad(['approvers' => ['source' => 'group', 'group' => 'COMITE']], [F::text('obs', 'Obs')]));
        $this->assertStringContainsString('pede 5 aprovações', $bad(['approvers' => ['source' => 'list', 'users' => [User::first()->id, User::skip(1)->first()->id]], 'rule' => ['type' => 'min', 'min' => 5]], $decision));
        $this->assertSame('', $bad(['approvers' => ['source' => 'group', 'group' => 'COMITE']], $decision));
    }

    public function test_virtual_fields_let_the_next_decision_use_the_result(): void
    {
        $this->publish();
        $spec = [
            'key' => 'urgencia2', 'name' => 'Urgência 2', 'category' => 'Teste', 'prefix' => 'UR2',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('item', 'Item')]]],
                ['key' => 'aprovar', 'name' => 'Avaliar', 'type' => S::USER_TASK, 'lane' => 'COMITE', 'config' => ['multiApproval' => ['approvers' => ['source' => 'group', 'group' => 'COMITE'], 'rule' => ['type' => 'majority']]],
                    'form' => ['components' => [F::radio('decisao', 'Decisão', ['aprovar' => 'Aprovar', 'reprovar' => 'Reprovar'], ['required' => true])]]],
                ['key' => 'decidir', 'name' => 'Aprovado?', 'type' => S::EXCLUSIVE_GATEWAY],
                ['key' => 'sim', 'name' => 'Sim', 'type' => S::USER_TASK, 'lane' => 'GEF', 'form' => ['components' => [F::text('s', 'S')]]],
                ['key' => 'nao', 'name' => 'Não', 'type' => S::USER_TASK, 'lane' => 'GEF', 'form' => ['components' => [F::text('n', 'N')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [
                ['inicio', 'abrir'], ['abrir', 'aprovar'], ['aprovar', 'decidir'],
                ['decidir', 'sim', ['when' => ['match' => 'all', 'rules' => [['field' => 'aprovacao_aprovar_resultado', 'operator' => 'eq', 'value' => 'aprovado']]]]],
                ['decidir', 'nao', ['default' => true]], ['sim', 'fim'], ['nao', 'fim'],
            ],
        ];
        $version = B::create($spec, $this->dev('designer'))->latestVersion();
        $keys = array_column(FlowPresenter::version($version)['virtualFields'], 'key');
        $this->assertSame(['aprovacao_aprovar_resultado', 'aprovacao_aprovar_aprovacoes', 'aprovacao_aprovar_reprovacoes'], $keys);
        $this->assertStringContainsString('aprovacao_aprovar_resultado', (string) app(BpmnGenerator::class)->generate(FlowGraph::load($version)));
        $xml = app(BpmnGenerator::class)->generate(FlowGraph::load($version));
        $this->assertStringContainsString('multiInstanceLoopCharacteristics isSequential="false"', $xml);
        $this->assertStringContainsString('vars:getOrDefault(aprovacao_aprovar_decidida, false)', $xml);
    }
}
