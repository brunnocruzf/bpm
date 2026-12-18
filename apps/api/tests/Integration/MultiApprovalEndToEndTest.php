<?php

namespace Tests\Integration;

use App\Engine\FlowableRestClient;
use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Models\ApprovalRound;
use App\Models\AuditEvent;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskProjection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * N11 contra um Flowable REST REAL: a multi-instância cria uma tarefa por aprovador, a regra é decidida pelo Laravel,
 * a variável "decidida" encerra as tarefas que sobraram e o resultado roteia a decisão seguinte.
 * Executar com: FLOWABLE_IT_URL=http://127.0.0.1:18090/flowable-rest FLOWABLE_IT_USER=... FLOWABLE_IT_PASSWORD=... php artisan test --testsuite=Integration
 */
#[Group('flowable')]
class MultiApprovalEndToEndTest extends TestCase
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
        foreach (['comite2' => 'Marta — Comitê', 'comite3' => 'Gisele — Comitê'] as $username => $name) {
            User::create(['username' => $username, 'name' => $name, 'email' => "$username@bpm.btech.local", 'roles' => ['Bpm.TaskWorker'], 'groups' => ['COMITE'], 'is_active' => true]);
        }
    }

    /** @return array{0:string,1:string} chave do fluxo e id da solicitação */
    private function start(array $approval): array
    {
        $key = 'aprovacao_'.Str::lower(Str::random(6)); // engine compartilhado entre execuções: chave nova a cada uma
        $catalog = B::create([
            'key' => $key, 'name' => 'Aprovação IT', 'category' => 'Qualidade', 'prefix' => 'APR',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abertura', 'name' => 'Abertura', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('item', 'Item')]]],
                ['key' => 'avaliar', 'name' => 'Avaliar', 'type' => S::USER_TASK, 'lane' => 'COMITE', 'config' => ['multiApproval' => $approval + ['approvers' => ['source' => 'group', 'group' => 'COMITE']]],
                    'form' => ['components' => [F::radio('decisao', 'Decisão', ['aprovar' => 'Aprovar', 'reprovar' => 'Reprovar'], ['required' => true]), F::text('why', 'Justificativa')]]],
                ['key' => 'decidir', 'name' => 'Aprovado?', 'type' => S::EXCLUSIVE_GATEWAY],
                ['key' => 'sim', 'name' => 'Seguir', 'type' => S::USER_TASK, 'lane' => 'GEF', 'form' => ['components' => [F::text('s', 'S')]]],
                ['key' => 'nao', 'name' => 'Corrigir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('n', 'N')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [
                ['inicio', 'abertura'], ['abertura', 'avaliar'], ['avaliar', 'decidir'],
                ['decidir', 'sim', ['when' => ['match' => 'all', 'rules' => [['field' => 'aprovacao_avaliar_resultado', 'operator' => 'eq', 'value' => 'aprovado']]]]],
                ['decidir', 'nao', ['default' => true]], ['sim', 'fim'], ['nao', 'fim'],
            ],
        ], $this->dev('designer'));
        app(PublishService::class)->publish($catalog->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
        $this->assertNotNull($catalog->fresh()->publishedVersion->engine_definition_id, 'Deploy não confirmado');

        $id = $this->as('cq')->withHeader('Idempotency-Key', 'it-'.Str::random(12))
            ->postJson('/api/v1/process-instances', ['flowKey' => $key, 'data' => ['item' => 'Parafuso']])->assertStatus(202)->json('instance.id');
        $this->drainOutbox();

        return [$key, $id];
    }

    /** @return list<string> */
    private function engineKeys(string $instanceId): array
    {
        $engineId = (string) ProcessInstance::find($instanceId)->engine_process_instance_id;
        $keys = array_column(app(FlowableRestClient::class)->activeTasks($engineId), 'taskDefinitionKey');
        sort($keys);

        return $keys;
    }

    private function vote(string $instanceId, int $position, string $vote): void
    {
        $task = TaskProjection::where('process_instance_id', $instanceId)->where('stage_key', 'avaliar')->where('approval_position', $position)->firstOrFail();
        $user = User::findOrFail($task->assignee_id);
        $this->as($user->username)->withHeader('Idempotency-Key', 'it-'.Str::random(12))->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => ['decisao' => $vote, 'why' => 'ok']])->assertStatus(202);
        $this->drainOutbox();
    }

    private function open(string $instanceId, string $stageKey): TaskProjection
    {
        return TaskProjection::where('process_instance_id', $instanceId)->where('stage_key', $stageKey)->whereIn('status', [TaskProjection::OPEN, TaskProjection::CLAIMED])->firstOrFail();
    }

    private function completeOpen(string $instanceId, string $stageKey, string $user, array $data): void
    {
        $task = $this->open($instanceId, $stageKey);
        if ($task->status === TaskProjection::OPEN) {
            $this->as($user)->postJson("/api/v1/tasks/{$task->id}/claim")->assertOk();
        }
        $this->as($user)->withHeader('Idempotency-Key', 'it-'.Str::random(12))->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => $data])->assertStatus(202);
        $this->drainOutbox();
    }

    public function test_parallel_majority_ends_the_remaining_tasks_and_routes_by_the_result(): void
    {
        [, $id] = $this->start(['mode' => 'parallel', 'rule' => ['type' => 'majority']]);

        $this->assertSame(['avaliar', 'avaliar', 'avaliar'], $this->engineKeys($id), 'a multi-instância cria uma tarefa por aprovador');
        $this->assertSame([1, 2, 3], TaskProjection::where('process_instance_id', $id)->where('stage_key', 'avaliar')->orderBy('approval_position')->pluck('approval_position')->all());

        $this->vote($id, 1, 'aprovar');
        $this->assertSame(['avaliar', 'avaliar'], $this->engineKeys($id), 'um voto não decide');

        $this->vote($id, 2, 'aprovar');
        $this->assertSame(['sim'], $this->engineKeys($id), 'decidido: o engine encerra a tarefa que sobrou e a decisão segue pelo resultado');
        $round = ApprovalRound::where('process_instance_id', $id)->where('status', ApprovalRound::DECIDED)->sole();
        $this->assertSame(['aprovado', 2], [$round->result, $round->approvals]);
        $left = TaskProjection::where('process_instance_id', $id)->where('stage_key', 'avaliar')->where('approval_position', 3)->sole();
        $this->assertSame(TaskProjection::CANCELLED, $left->status);
        $this->assertSame(1, AuditEvent::where('process_instance_id', $id)->where('action', 'approval.vote_cancelled')->count());

        $this->completeOpen($id, 'sim', 'gef', ['s' => 'feito']);
        $this->assertSame(ProcessInstance::COMPLETED, ProcessInstance::find($id)->status);
    }

    public function test_sequential_all_with_a_rejection_ends_right_away_and_takes_the_default_path(): void
    {
        [, $id] = $this->start(['mode' => 'sequential', 'rule' => ['type' => 'all'], 'rejectEndsNow' => true]);

        $this->assertSame(['avaliar'], $this->engineKeys($id), 'sequencial: uma tarefa por vez');
        $this->vote($id, 1, 'aprovar');
        $this->assertSame(['avaliar'], $this->engineKeys($id));
        $this->assertSame(2, TaskProjection::where('process_instance_id', $id)->where('stage_key', 'avaliar')->whereIn('status', TaskProjection::ACTIVE)->sole()->approval_position);

        $this->vote($id, 2, 'reprovar');
        $this->assertSame(['nao'], $this->engineKeys($id), 'reprovação encerra na hora e segue pelo caminho padrão');
        $round = ApprovalRound::where('process_instance_id', $id)->where('status', ApprovalRound::DECIDED)->sole();
        $this->assertSame(['reprovado', 1, 1], [$round->result, $round->approvals, $round->rejections]);

        $this->completeOpen($id, 'nao', 'cq', ['n' => 'corrigido']);
        $this->assertSame(ProcessInstance::COMPLETED, ProcessInstance::find($id)->status);
    }
}
