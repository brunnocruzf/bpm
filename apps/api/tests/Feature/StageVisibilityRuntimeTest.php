<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Models\FormSubmission;
use App\Models\InstanceSearchEntry;
use App\Models\ProcessCatalog;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskProjection;
use App\Notifications\InAppNotifier;
use App\Reports\InstanceReportBuilder;
use App\Runtime\StageVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/**
 * ADR-0029: o que a etapa restrita esconde de quem não a vê, em cada ponto de leitura, e quem sempre a vê.
 * Fluxo: abrir (CQ, solicitante) → analisar (GEF, restrita) → concluir (SUP) → fim.
 */
class StageVisibilityRuntimeTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET_STAGE = 'Análise sigilosa';

    private const SECRET_VALUE = 'conteudo-sigiloso-do-parecer';

    private FakeFlowable $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $this->engine = FakeFlowable::install();
    }

    /** @param array<string,mixed>|null $visibility */
    private function publish(?array $visibility, string $key = 'vis_run'): void
    {
        $analyze = ['key' => 'analisar', 'name' => self::SECRET_STAGE, 'type' => S::USER_TASK, 'lane' => 'GEF', 'form' => ['components' => [
            F::text('parecer', 'Parecer', ['properties' => ['tmsaSearchable' => 'true']]),
        ]]];
        if ($visibility !== null) {
            $analyze['config'] = ['visibility' => $visibility];
        }
        B::create([
            'key' => $key, 'name' => 'Visibilidade em execução', 'category' => 'Teste', 'prefix' => 'VIR',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'CQ'],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('item', 'Item'), F::text('valor', 'Valor')]]],
                $analyze,
                ['key' => 'concluir', 'name' => 'Concluir', 'type' => S::USER_TASK, 'lane' => 'SUP', 'form' => ['components' => [F::text('obs', 'Observação')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'analisar'], ['analisar', 'concluir'], ['concluir', 'fim']],
        ], $this->dev('designer'));
        app(PublishService::class)->publish(ProcessCatalog::where('key', $key)->firstOrFail()->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
    }

    /** Abre a solicitação como `cq`; a tarefa "analisar" fica em aberto. */
    private function open(array $data = ['item' => 'X', 'valor' => 'alto'], string $key = 'vis_run'): ProcessInstance
    {
        $this->engine->nextTasksOnStart = ['abrir'];
        $this->engine->nextTasksOnComplete = ['analisar'];
        $this->as('cq')->withHeader('Idempotency-Key', 'k-'.Str::random(12))->postJson('/api/v1/process-instances', ['flowKey' => $key, 'data' => $data])->assertStatus(202);
        $this->drainOutbox();
        StageVisibility::flush();

        return ProcessInstance::sole();
    }

    /** `gef` conclui "analisar" com o parecer sigiloso e a tarefa "concluir" nasce para a SUP. */
    private function analyze(): TaskProjection
    {
        $task = TaskProjection::where('stage_key', 'analisar')->sole();
        $this->engine->nextTasksOnComplete = ['concluir'];
        $this->as('gef')->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => ['parecer' => self::SECRET_VALUE]])->assertStatus(202);
        $this->drainOutbox();

        return $task->fresh();
    }

    /** O corpo da resposta como texto legível (acentos sem escape), para procurar o que não pode aparecer. */
    private function flat(TestResponse $response): string
    {
        return (string) json_encode($response->json(), JSON_UNESCAPED_UNICODE);
    }

    private function assertHidden(string $user, ProcessInstance $i): void
    {
        $detail = $this->as($user)->getJson("/api/v1/process-instances/{$i->id}")->assertOk();
        $body = $this->flat($detail);
        $this->assertStringNotContainsString(self::SECRET_STAGE, $body, "$user: o nome da etapa vazou no detalhe");
        $this->assertStringNotContainsString(self::SECRET_VALUE, $body, "$user: a resposta vazou no detalhe");
        $this->assertNotContains('analisar', array_column($detail->json('tasks'), 'stageKey'), "$user: a tarefa vazou");
        $this->assertNotContains('analisar', array_column($detail->json('submissions'), 'stageKey'));
        $this->assertNotContains('analisar', array_column($detail->json('history'), 'stageKey'));
        $this->assertNotContains('analisar', $detail->json('diagram.completedElements'));
        $this->assertNotContains('analisar', $detail->json('diagram.activeElements'));
        $this->assertStringContainsString(StageVisibility::MASKED_NAME, $detail->json('diagram.bpmnXml'), "$user: o nó do diagrama fica, mascarado");

        $timeline = $this->flat($this->as($user)->getJson("/api/v1/process-instances/{$i->id}/timeline")->assertOk());
        $this->assertStringNotContainsString(self::SECRET_STAGE, $timeline, "$user: a linha do tempo vazou");
    }

    private function assertVisible(string $user, ProcessInstance $i): void
    {
        $detail = $this->as($user)->getJson("/api/v1/process-instances/{$i->id}")->assertOk();
        $this->assertContains('analisar', array_column($detail->json('tasks'), 'stageKey'), "$user deveria ver a tarefa");
        $this->assertContains('analisar', array_column($detail->json('submissions'), 'stageKey'));
        $this->assertStringContainsString(self::SECRET_STAGE, $detail->json('diagram.bpmnXml'));
        $this->assertStringContainsString(self::SECRET_STAGE, $this->flat($this->as($user)->getJson("/api/v1/process-instances/{$i->id}/timeline")->assertOk()));
    }

    public function test_show_when_group_hides_the_stage_from_the_requester_and_others_but_not_from_who_runs_it_or_admin_and_auditor(): void
    {
        $this->publish(['show' => true, 'by' => 'people', 'groups' => ['GEF']]);
        $i = $this->open();
        $task = $this->analyze();

        $this->assertHidden('cq', $i); // o solicitante não é exceção
        $this->assertHidden('sup', $i); // vê a solicitação (tarefa "concluir"), mas não a etapa restrita
        $this->assertVisible('gef', $i); // quem executa
        $this->assertVisible('admin', $i);
        $this->assertVisible('auditor', $i);

        $this->as('cq')->getJson("/api/v1/tasks/{$task->id}")->assertNotFound();
        $this->as('sup')->getJson("/api/v1/tasks/{$task->id}")->assertNotFound();
        $this->as('gef')->getJson("/api/v1/tasks/{$task->id}")->assertOk();
        $this->as('auditor')->getJson("/api/v1/tasks/{$task->id}")->assertOk();
        $this->assertSame(1, TaskProjection::where('stage_key', 'concluir')->count());
        $this->as('sup')->getJson('/api/v1/process-instances/'.$i->id)->assertOk()->assertJsonPath('currentTasks.0.name', 'Concluir');
    }

    public function test_hide_when_group_is_the_inverse_and_the_executor_still_sees_it(): void
    {
        $this->publish(['show' => false, 'by' => 'people', 'groups' => ['CQ', 'SUP']]);
        $i = $this->open();
        $this->analyze();

        $this->assertHidden('cq', $i);
        $this->assertHidden('sup', $i);
        $this->assertVisible('gef', $i);

        // quem não está na lista de "ocultar" vê: um usuário fora de CQ e SUP que participa da solicitação
        $this->dev('ppcpm')->update(['groups' => ['PPCPM', 'GEF']]); // membro do grupo candidato da etapa
        $this->assertVisible('ppcpm', $i);
    }

    public function test_a_listed_user_sees_the_stage_without_belonging_to_the_group(): void
    {
        $this->publish(['show' => true, 'by' => 'people', 'users' => [$this->dev('cq')->id]]);
        $i = $this->open();
        $this->analyze();

        $this->assertVisible('cq', $i); // o solicitante está na lista de quem vê
        $this->assertHidden('sup', $i);
    }

    public function test_field_rule_follows_the_data_of_the_request(): void
    {
        $this->publish(['show' => true, 'by' => 'field', 'conditions' => [['component' => 'valor', 'operator' => 'isEqual', 'value' => 'alto']]]);
        $i = $this->open(['item' => 'X', 'valor' => 'alto']);
        $this->analyze();

        $this->assertVisible('cq', $i); // condição verdadeira: todos veem
        $this->assertVisible('sup', $i);

        $i->update(['data' => array_merge((array) $i->data, ['valor' => 'baixo'])]);
        StageVisibility::flush();

        $this->assertHidden('cq', $i);
        $this->assertHidden('sup', $i);
        $this->assertVisible('gef', $i); // quem executa continua vendo
    }

    public function test_hide_when_field_hides_while_the_condition_holds(): void
    {
        $this->publish(['show' => false, 'by' => 'field', 'conditions' => [['component' => 'valor', 'operator' => 'isEqual', 'value' => 'alto']]]);
        $i = $this->open(['item' => 'X', 'valor' => 'alto']);
        $this->analyze();

        $this->assertHidden('cq', $i);

        $i->update(['data' => array_merge((array) $i->data, ['valor' => 'baixo'])]);
        StageVisibility::flush();

        $this->assertVisible('cq', $i);
    }

    public function test_the_open_task_is_out_of_the_requesters_box_and_the_executor_keeps_it(): void
    {
        $this->publish(['show' => true, 'by' => 'people', 'groups' => ['GEF']]);
        $this->open();

        $started = $this->as('cq')->getJson('/api/v1/tasks?scope=started')->assertOk();
        $this->assertNotContains('analisar', array_column($started->json('data'), 'stageKey'), 'a tarefa da etapa restrita não entra na caixa "que abri"');
        $groups = $this->as('gef')->getJson('/api/v1/tasks?scope=groups')->assertOk();
        $this->assertContains('analisar', array_column($groups->json('data'), 'stageKey'));
        $list = $this->as('cq')->getJson('/api/v1/process-instances?scope=mine')->assertOk();
        $this->assertSame([], $list->json('data.0.currentTasks'), 'o solicitante não vê onde a solicitação está');
        $this->assertSame('Análise sigilosa', $this->as('gef')->getJson('/api/v1/process-instances')->json('data.0.currentTasks.0.name'));
    }

    public function test_results_and_search_do_not_show_the_stage_answers_to_who_cannot_see_it(): void
    {
        $this->publish(['show' => true, 'by' => 'people', 'groups' => ['GEF']]);
        $i = $this->open();
        $this->analyze();
        $submission = FormSubmission::where('process_instance_id', $i->id)->whereHas('stage', fn ($q) => $q->where('stage_key', 'analisar'))->sole();

        $this->assertSame('analisar', InstanceSearchEntry::where('field_key', 'parecer')->value('stage_key'), 'a busca marca o campo da etapa restrita');

        $cqResults = $this->as('cq')->getJson('/api/v1/flows/vis_run/submissions')->assertOk();
        $this->assertNotContains('analisar', array_column($cqResults->json('data'), 'stageKey'));
        $this->assertNotContains('analisar', array_column($cqResults->json('stages'), 'stage_key'), 'o nome da etapa também não entra no filtro');
        $this->as('cq')->getJson("/api/v1/submissions/{$submission->id}")->assertNotFound();
        $gefResults = $this->as('gef')->getJson('/api/v1/flows/vis_run/submissions')->assertOk();
        $this->assertContains('analisar', array_column($gefResults->json('data'), 'stageKey'));
        $this->as('gef')->getJson("/api/v1/submissions/{$submission->id}")->assertOk();
        $this->as('admin')->getJson("/api/v1/submissions/{$submission->id}")->assertOk();

        $term = urlencode('conteudo-sigiloso');
        $this->assertSame([], $this->as('cq')->getJson("/api/v1/search?q=$term")->assertOk()->json('data'), 'o valor do campo restrito não acha a solicitação');
        $this->assertSame([], $this->as('sup')->getJson("/api/v1/search?q=$term")->assertOk()->json('data'));
        $found = $this->as('gef')->getJson("/api/v1/search?q=$term")->assertOk()->json('data');
        $this->assertCount(1, $found);
        $this->assertSame($i->id, $found[0]['id']);
        $this->assertCount(1, $this->as('admin')->getJson("/api/v1/search?q=$term")->json('data'));
        // o protocolo continua achando a solicitação, sem o "achado em" do campo restrito
        $byNumber = $this->as('cq')->getJson('/api/v1/search?q='.urlencode($i->number))->assertOk()->json('data');
        $this->assertCount(1, $byNumber);
        $this->assertStringNotContainsString(self::SECRET_VALUE, (string) json_encode($byNumber));
    }

    public function test_the_instance_report_and_the_bell_skip_the_restricted_stage(): void
    {
        $this->publish(['show' => true, 'by' => 'people', 'groups' => ['GEF']]);
        $i = $this->open();
        $task = $this->analyze();

        $builder = app(InstanceReportBuilder::class);
        $cq = $builder->build($i, $this->dev('cq'), ['mode' => 'full']);
        $gef = $builder->build($i, $this->dev('gef'), ['mode' => 'full']);
        $this->assertNotContains('analisar', array_column($cq->data['stages'], 'key'));
        $this->assertStringNotContainsString(self::SECRET_VALUE, (string) json_encode($cq->data, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString(self::SECRET_STAGE, (string) json_encode($cq->data, JSON_UNESCAPED_UNICODE));
        $this->assertContains('analisar', array_column($gef->data['stages'], 'key'));

        $notifier = app(InAppNotifier::class);
        $this->assertNull($notifier->direct($this->dev('cq')->id, 'task_reassigned', 'Tarefa: '.self::SECRET_STAGE, $i->id, $task->id, 'vis-1'));
        $this->assertNotNull($notifier->direct($this->dev('gef')->id, 'task_reassigned', 'Tarefa: '.self::SECRET_STAGE, $i->id, $task->id, 'vis-2'));
    }

    public function test_a_flow_without_visibility_shows_everything_to_everyone(): void
    {
        $this->publish(null);
        $i = $this->open();
        $this->analyze();

        $this->assertVisible('cq', $i);
        $this->assertVisible('sup', $i);
        $this->assertSame([], StageVisibility::hiddenKeys($this->dev('cq'), $i));
        $this->assertStringNotContainsString(StageVisibility::MASKED_NAME, $this->as('cq')->getJson("/api/v1/process-instances/{$i->id}")->json('diagram.bpmnXml'));
    }
}
