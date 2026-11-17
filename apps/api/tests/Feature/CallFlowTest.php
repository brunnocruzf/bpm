<?php

namespace Tests\Feature;

use App\CallFlow\CallFlowConfig;
use App\Engine\ExternalJobWorker;
use App\Engine\ProjectionSync;
use App\Flow\FlowBlueprint as B;
use App\Flow\FlowGraph;
use App\Flow\FlowValidator;
use App\Flow\PublishService;
use App\Flow\VersionService;
use App\Forms\FormioBuilder as F;
use App\Models\AuditEvent;
use App\Models\InstanceLink;
use App\Models\ProcessCatalog;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskProjection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** N12: etapa "Chamar fluxo" (solicitação filha, mapeamento, espera, ciclo e cancelamento em cascata). */
class CallFlowTest extends TestCase
{
    use RefreshDatabase;

    private FakeFlowable $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $this->engine = FakeFlowable::install();
    }

    private function publishChild(string $key = 'filha', string $lane = 'FISCAL'): void
    {
        $catalog = B::create([
            'key' => $key, 'name' => 'Homologação de fornecedor', 'category' => 'Teste', 'prefix' => 'HOM',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('motivo', 'Motivo da reabertura', ['required' => true]), F::text('extra', 'Extra')]]],
                ['key' => 'tratar', 'name' => 'Tratar', 'type' => S::USER_TASK, 'lane' => $lane, 'form' => ['components' => [F::text('resposta', 'Resposta')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'tratar'], ['tratar', 'fim']],
        ], $this->dev('designer'));
        app(PublishService::class)->publish($catalog->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
    }

    /** @param array<string,mixed> $call */
    private function parentSpec(array $call, string $key = 'mae'): array
    {
        return [
            'key' => $key, 'name' => 'Compras', 'category' => 'Teste', 'prefix' => 'CMP',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('motivo_mae', 'Motivo'), F::text('retorno', 'Retorno')]]],
                ['key' => 'chamar', 'name' => 'Chamar homologação', 'type' => S::SERVICE_TASK, 'config' => ['callFlow' => $call + ['flowKey' => 'filha', 'wait' => true, 'inputs' => [['from' => 'motivo_mae', 'to' => 'motivo']], 'outputs' => [['from' => 'resposta', 'to' => 'retorno']]]]],
                ['key' => 'revisar', 'name' => 'Revisar', 'type' => S::USER_TASK, 'lane' => 'GEF', 'form' => ['components' => [F::text('obs', 'Obs')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'chamar'], ['chamar', 'revisar'], ['revisar', 'fim']],
        ];
    }

    private function problems(array $call): string
    {
        ProcessCatalog::where('key', 'mae')->delete();
        try {
            B::create($this->parentSpec($call), $this->dev('designer'));

            return '';
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
    }

    private function publishParentAndStart(array $call = []): ProcessInstance
    {
        $this->publishChild();
        $catalog = B::create($this->parentSpec($call), $this->dev('designer'));
        app(PublishService::class)->publish($catalog->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
        $this->engine->nextTasksOnStart = ['abrir'];
        $this->as('cq')->withHeader('Idempotency-Key', 'k-'.Str::random(12))->postJson('/api/v1/process-instances', ['flowKey' => 'mae', 'data' => ['motivo_mae' => 'Falha no lote 7']])->assertStatus(202);
        $this->drainOutbox();
        $parent = ProcessInstance::whereHas('catalog', fn ($q) => $q->where('key', 'mae'))->firstOrFail();
        $this->engine->createExternalJob((string) $parent->engine_process_instance_id, 'chamar', 'tmsa-integration');

        return $parent;
    }

    private function runWorker(): void
    {
        app(ExternalJobWorker::class)->run();
        $this->drainOutbox();
    }

    public function test_archived_child_can_still_be_called_with_validation_warning(): void
    {
        $parent = $this->publishParentAndStart();
        $this->as('admin')->postJson('/api/v1/flows/filha/archive')->assertOk();
        $result = app(FlowValidator::class)->validate(FlowGraph::load($parent->definitionVersion));
        $this->assertStringContainsString('call_flow_archived', json_encode($result));
        $this->engine->nextTasksOnStart = ['abrir'];
        $this->engine->nextTasksOnComplete = ['tratar'];
        $this->runWorker();
        $child = ProcessInstance::findOrFail(InstanceLink::sole()->child_instance_id);
        $this->as('admin')->getJson('/api/v1/catalog/instance-flows')->assertOk()->assertJsonFragment(['key' => 'filha']);
        $task = TaskProjection::where('process_instance_id', $child->id)->where('stage_key', 'tratar')->firstOrFail();
        $this->as('fiscal')->postJson("/api/v1/tasks/{$task->id}/claim")->assertOk();
        $this->as('fiscal')->withHeader('Idempotency-Key', 'archived-child-complete')->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => ['resposta' => 'OK']])->assertStatus(202);
    }

    public function test_the_child_is_opened_once_with_the_mapped_inputs_and_the_parent_waits(): void
    {
        $parent = $this->publishParentAndStart();
        $this->engine->nextTasksOnStart = ['abrir'];
        $this->engine->nextTasksOnComplete = ['tratar'];

        $this->runWorker();
        $this->runWorker(); // o job volta ao motor sem abrir outra filha

        $link = InstanceLink::sole();
        $child = ProcessInstance::findOrFail($link->child_instance_id);
        $this->assertSame([$parent->id, 'running', 'filha'], [$link->parent_instance_id, $link->status, $link->child_flow_key]);
        $this->assertSame('Falha no lote 7', $child->data['motivo']);
        $this->assertSame($parent->requester_id, $child->requester_id);
        $this->assertStringStartsWith('HOM-', $child->number);
        $this->assertSame(1, ProcessInstance::whereHas('catalog', fn ($q) => $q->where('key', 'filha'))->count());

        $detail = $this->as('admin')->getJson("/api/v1/process-instances/{$parent->id}")->assertOk();
        $detail->assertJsonPath('waiting.label', 'Esperando outro fluxo')->assertJsonPath('calls.0.child.number', $child->number)->assertJsonPath('calls.0.child.canOpen', true);
        $this->assertSame([['key' => 'motivo', 'label' => 'Motivo da reabertura', 'value' => 'Falha no lote 7']], $detail->json('calls.0.child.sentData'));
        $this->as('admin')->getJson("/api/v1/process-instances/{$child->id}")->assertOk()->assertJsonPath('calledBy.number', $parent->number)->assertJsonPath('calledBy.text', 'Aberta por outro fluxo');
        $this->assertSame('Solicitação aberta por chamada de fluxo', collect($this->as('admin')->getJson("/api/v1/process-instances/{$child->id}/timeline")->json('data'))->firstWhere('type', 'call_flow.parent')['title']);
    }

    public function test_when_the_child_finishes_the_outputs_come_back_and_the_parent_moves_on(): void
    {
        $parent = $this->publishParentAndStart();
        $this->engine->nextTasksOnStart = ['abrir'];
        $this->engine->nextTasksOnComplete = ['tratar'];
        $this->runWorker();
        $child = ProcessInstance::findOrFail(InstanceLink::sole()->child_instance_id);

        $task = TaskProjection::where('process_instance_id', $child->id)->where('stage_key', 'tratar')->firstOrFail();
        $this->as('fiscal')->postJson("/api/v1/tasks/{$task->id}/claim")->assertOk();
        $this->as('fiscal')->withHeader('Idempotency-Key', 'k-'.Str::random(12))->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => ['resposta' => 'Homologado']])->assertStatus(202);
        $this->engine->nextTasksOnComplete = [];
        $this->drainOutbox();
        $this->engine->endProcess((string) $child->fresh()->engine_process_instance_id, 'fim');
        app(ProjectionSync::class)->syncInstance($child->fresh());
        $this->assertSame(ProcessInstance::COMPLETED, $child->fresh()->status);

        $this->engine->nextTasksOnContinue = ['revisar'];
        $this->runWorker();
        app(ProjectionSync::class)->syncInstance($parent->fresh());

        $this->assertSame('Homologado', $parent->fresh()->data['retorno']);
        $this->assertSame([InstanceLink::FINISHED, true], [InstanceLink::sole()->status, InstanceLink::sole()->outputs_applied]);
        $this->assertNotNull(TaskProjection::where('process_instance_id', $parent->id)->where('stage_key', 'revisar')->first());
        $titles = collect($this->as('admin')->getJson("/api/v1/process-instances/{$parent->id}/timeline")->json('data'))->pluck('title')->all();
        $this->assertContains('Chamou o fluxo «Homologação de fornecedor»', $titles);
        $this->assertContains('Solicitação filha '.$child->number.' concluída', $titles);
        $this->assertSame(1, AuditEvent::where('action', 'call_flow.finished')->count());
    }

    public function test_someone_who_sees_the_parent_but_not_the_child_sees_only_the_status(): void
    {
        $parent = $this->publishParentAndStart();
        $this->engine->nextTasksOnStart = ['abrir'];
        $this->engine->nextTasksOnComplete = ['tratar'];
        $this->runWorker();
        $child = ProcessInstance::findOrFail(InstanceLink::sole()->child_instance_id);
        $this->engine->createTask((string) $parent->engine_process_instance_id, 'revisar');
        app(ProjectionSync::class)->syncInstance($parent->fresh());

        $res = $this->as('gef')->getJson("/api/v1/process-instances/{$parent->id}")->assertOk();
        $res->assertJsonPath('calls.0.child.number', $child->number)->assertJsonPath('calls.0.child.canOpen', false)->assertJsonPath('calls.0.child.id', null)->assertJsonPath('calls.0.child.sentData', null);
        $this->assertSame('Você vê só a situação. Para abrir esta solicitação é preciso ter acesso ao fluxo «Homologação de fornecedor».', $res->json('calls.0.lockedText'));
        $this->as('gef')->getJson("/api/v1/process-instances/{$child->id}")->assertStatus(404);
    }

    public function test_cancelling_the_parent_cancels_the_running_child(): void
    {
        $parent = $this->publishParentAndStart();
        $this->engine->nextTasksOnStart = ['abrir'];
        $this->engine->nextTasksOnComplete = ['tratar'];
        $this->runWorker();
        $child = ProcessInstance::findOrFail(InstanceLink::sole()->child_instance_id);

        $this->as('admin')->withHeader('Idempotency-Key', 'k-'.Str::random(12))->postJson("/api/v1/process-instances/{$parent->id}/cancel", ['reason' => 'Pedido duplicado, cancelar tudo.'])->assertStatus(202);
        $this->drainOutbox();

        $this->assertNotNull($child->fresh()->cancel_requested_at);
        $this->assertSame('A solicitação mãe '.$parent->number.' foi cancelada.', $child->fresh()->cancel_reason);
        $this->assertSame(ProcessInstance::CANCELLED, $child->fresh()->status);
    }

    public function test_flow_validation_for_the_call(): void
    {
        $this->publishChild();

        $this->assertStringContainsString('escolha o fluxo que será chamado', $this->problems(['flowKey' => '']));
        $this->assertStringContainsString('não existe ou ainda não tem versão publicada', $this->problems(['flowKey' => 'inexistente']));
        $this->assertStringContainsString('«Motivo da reabertura» é obrigatório no fluxo chamado e ainda não tem origem.', $this->problems(['inputs' => []]));
        $this->assertStringContainsString('não existe no formulário de abertura', $this->problems(['inputs' => [['from' => 'motivo_mae', 'to' => 'fantasma'], ['from' => 'motivo_mae', 'to' => 'motivo']]]));
        $this->assertStringContainsString('não existe nos formulários do fluxo', $this->problems(['outputs' => [['from' => 'fantasma', 'to' => 'retorno']]]));
        $this->assertStringContainsString('versão 9 do fluxo', $this->problems(['version' => 9]));
        $this->assertSame('', $this->problems([]));
    }

    public function test_cycle_between_flows_is_refused_with_the_chain(): void
    {
        $this->publishChild('filha');
        // mae (chama filha) e fluxo_b (chama mae) publicados; depois a mae passa a chamar fluxo_b: A → B → A
        $mae = B::create($this->parentSpecCalling('mae', 'filha'), $this->dev('designer'));
        app(PublishService::class)->publish($mae->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
        $b = B::create($this->parentSpecCalling('fluxo_b', 'mae'), $this->dev('designer'));
        app(PublishService::class)->publish($b->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();

        $draft = app(VersionService::class)->createDraft($mae->fresh(), $this->dev('designer'));
        $stage = $draft->stages()->where('stage_key', 'chamar')->firstOrFail();
        $stage->update(['config' => ['operation' => null, 'callFlow' => CallFlowConfig::normalize(['flowKey' => 'fluxo_b', 'wait' => true])]]);
        $messages = array_column((new FlowValidator)->validate(FlowGraph::load($draft->fresh())), 'message');

        $this->assertContains('"Chamar homologação": ciclo entre fluxos. Um fluxo não pode chamar a si mesmo, direta ou indiretamente. Cadeia: Compras → Compras B → Compras.', $messages);
    }

    /** @return array<string,mixed> */
    private function parentSpecCalling(string $key, string $target): array
    {
        $spec = $this->parentSpec(['flowKey' => $target, 'inputs' => [], 'outputs' => []], $key);
        $spec['name'] = $key === 'mae' ? 'Compras' : 'Compras B';
        $spec['prefix'] = $key === 'mae' ? 'CMP' : 'CPB';
        if ($target === 'filha') {
            $spec['stages'][2]['config']['callFlow']['inputs'] = [['from' => 'motivo_mae', 'to' => 'motivo']];
        }

        return $spec;
    }

    public function test_config_is_normalized(): void
    {
        $cfg = CallFlowConfig::normalize(['flowKey' => 'Fluxo X', 'version' => '3', 'inputs' => [['from' => 'a', 'to' => 'b'], ['from' => '1x', 'to' => 'c']]]);

        $this->assertSame([null, 3, true], [$cfg['flowKey'], $cfg['version'], $cfg['wait']]);
        $this->assertSame([['from' => 'a', 'to' => 'b']], $cfg['inputs']);
    }
}
