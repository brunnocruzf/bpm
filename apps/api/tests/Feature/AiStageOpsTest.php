<?php

namespace Tests\Feature;

use App\Ai\AiAgentService;
use App\Ai\AiContextBuilder;
use App\Ai\AiProposalRejected;
use App\Ai\AiProposalValidator;
use App\Flow\History\DraftSnapshot;
use App\Flow\StageService;
use App\Models\DefinitionVersionEvent;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Agente de BPMN (B04): etapas de integração e espera, descrição e prazo. */
class AiStageOpsTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/definitions/solicitacao_de_compra/versions/1';

    private const SETTINGS = '/api/v1/admin/settings/ai-agent';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $res = $this->as('designer')->postJson('/api/v1/flows', ['name' => 'Solicitação de compra', 'category' => 'Compras'])->assertCreated();
        $this->takeEdit($res->json('flow.key'), 1);
    }

    private function version(): ProcessDefinitionVersion
    {
        return ProcessCatalog::where('key', 'solicitacao_de_compra')->firstOrFail()->versions()->where('version', 1)->firstOrFail();
    }

    private function enable(): void
    {
        $body = ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-1'];
        $this->as('admin')->putJson(self::SETTINGS, $body)->assertOk();
        $this->as('admin')->postJson(self::SETTINGS.'/test')->assertOk();
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => true] + $body)->assertOk();
        $this->as('designer')->postJson('/api/v1/me/ai-agent/consent')->assertNoContent();
    }

    /** @return array<string,mixed> */
    private function ask(string $prompt): array
    {
        $created = $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => $prompt])->assertStatus(202);
        app(AiAgentService::class)->process($created->json('id'));

        return $this->as('designer')->getJson(self::BASE.'/ai-agent/conversations/'.$created->json('id'))->assertOk()->json();
    }

    /** Aplica todos os itens da proposta e devolve a resposta. */
    private function applyAll(array $conversation): TestResponse
    {
        return $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations/'.$conversation['id'].'/apply', ['selectedItemIds' => array_column($conversation['proposal']['items'], 'id')])->assertOk();
    }

    private function undoLast(): void
    {
        $event = DefinitionVersionEvent::where('kind', 'ai_applied')->latest('seq')->firstOrFail();
        $this->as('designer')->postJson(self::BASE.'/history/'.$event->id.'/undo')->assertOk();
    }

    private function firstTask(): ProcessStageVersion
    {
        return ProcessStageVersion::where('definition_version_id', $this->version()->id)->where('stage_type', 'user_task')->orderBy('position')->firstOrFail();
    }

    // ------------------------------------------------------------ validador

    /** @return array<string,mixed> */
    private function context(array $override = []): array
    {
        $stage = fn (string $key, string $name, string $type, array $fields = [], array $config = []) => ['key' => $key, 'name' => $name, 'description' => '', 'type' => $type, 'group' => null, 'assignment' => 'group', 'fields' => $fields,
            'config' => $config + ['sla' => null, 'reminders' => null, 'operation' => null, 'timer' => null]];
        $field = fn (string $key, string $label, string $type) => ['key' => $key, 'label' => $label, 'type' => $type, 'required' => false, 'description' => '', 'placeholder' => ''];

        return $override + [
            'flow' => ['name' => 'Fluxo'],
            'stages' => [
                $stage('inicio', 'Início', 'start'),
                $stage('aprovacao', 'Aprovação', 'user_task', [$field('valor', 'Valor', 'number'), $field('data_entrega', 'Data de entrega', 'datetime')]),
                $stage('revisada', 'Revisada', 'user_task', [], ['sla' => ['value' => 2, 'unit' => 'days'], 'reminders' => ['enabled' => true, 'beforePercent' => 80, 'beforeHours' => null]]),
                $stage('fim', 'Fim', 'end'),
            ],
            'routes' => [['from' => 'inicio', 'to' => 'aprovacao', 'label' => null, 'condition' => null, 'default' => false], ['from' => 'aprovacao', 'to' => 'revisada', 'label' => null, 'condition' => null, 'default' => false], ['from' => 'revisada', 'to' => 'fim', 'label' => null, 'condition' => null, 'default' => false]],
            'groups' => [['key' => 'COMPRAS', 'name' => 'Compras']],
            'operations' => [['key' => 'ax.transferAndBlock', 'label' => 'Transferência e bloqueio', 'inputs' => ['codigoItem'], 'outputs' => ['itemBloqueado']]],
            'businessCalendar' => false,
        ];
    }

    /** @param array<string,mixed> $op */
    private function validate(array $op, ?array $context = null): array
    {
        return (new AiProposalValidator)->validate([$op], $context ?? $this->context());
    }

    private function rejects(array $op, ?array $context = null): string
    {
        try {
            $this->validate($op, $context);
        } catch (AiProposalRejected $e) {
            return $e->getMessage();
        }
        $this->fail('a operação devia ser recusada: '.json_encode($op));
    }

    private function stageOp(array $extra): array
    {
        return ['op' => 'add_stage', 'ref' => 'new:1', 'name' => 'Nova', 'after' => 'aprovacao'] + $extra;
    }

    public function test_new_integration_and_timer_stages_become_stage_items_with_config_in_the_preview(): void
    {
        $service = $this->validate($this->stageOp(['type' => 'service_task', 'operation' => 'ax.transferAndBlock', 'description' => '<b>Chamada</b> automática']))[0];
        $this->assertSame(['stage', 'new', 'service_task', []], [$service['type'], $service['change'], $service['preview']['kind'], $service['pending']]);
        $this->assertSame(['key' => 'ax.transferAndBlock', 'label' => 'Transferência e bloqueio'], $service['preview']['config']['operation']);
        $this->assertSame('Chamada automática', $service['preview']['description'], 'a descrição sai sem HTML');
        $this->assertSame(['op' => 'add_stage', 'ref' => 'new:1', 'name' => 'Nova', 'type' => 'service_task', 'after' => 'aprovacao', 'assignment' => null, 'description' => 'Chamada automática', 'operation' => 'ax.transferAndBlock'], $service['op']);

        $pending = $this->validate($this->stageOp(['type' => 'service_task']))[0];
        $this->assertSame(['Selecione a integração executada pela etapa.'], $pending['pending']);
        $this->assertNull($pending['preview']['config']['operation']);

        $cases = ['PT4H' => 'Aguarda 4 horas', 'P2D' => 'Aguarda 2 dias', 'P1D' => 'Aguarda 1 dia', 'P1DT12H' => 'Aguarda 1 dia e 12 horas', 'PT90M' => 'Aguarda 90 minutos', 'P1DT2H30M' => 'Aguarda 1 dia, 2 horas e 30 minutos', 'pt1m' => 'Aguarda 1 minuto'];
        foreach ($cases as $duration => $text) {
            $timer = $this->validate($this->stageOp(['type' => 'timer', 'timer' => ['mode' => 'duration', 'duration' => $duration]]))[0];
            $this->assertSame([$text, 'timer'], [$timer['preview']['config']['timer']['text'], $timer['preview']['kind']], $duration);
        }
        $date = $this->validate($this->stageOp(['type' => 'timer', 'timer' => ['mode' => 'date', 'dateField' => 'data_entrega']]))[0];
        $this->assertSame('Aguarda até a data do campo "Data de entrega"', $date['preview']['config']['timer']['text']);
        $this->assertSame(['mode' => 'date', 'dateField' => 'data_entrega'], $date['op']['timer']);

        // descrição em qualquer tipo
        $this->assertSame('Texto', $this->validate($this->stageOp(['type' => 'user_task', 'description' => ' Texto ']))[0]['preview']['description']);
        $this->assertArrayNotHasKey('description', $this->validate($this->stageOp(['type' => 'user_task']))[0]['preview']);
    }

    public function test_invalid_stage_extras_refuse_the_whole_proposal(): void
    {
        $bad = [
            ['type' => 'service_task', 'operation' => 'pagamento.efetuar'],
            ['type' => 'service_task', 'operation' => 123],
            ['type' => 'user_task', 'operation' => 'ax.transferAndBlock'],
            ['type' => 'timer'],
            ['type' => 'timer', 'timer' => 'P2D'],
            ['type' => 'timer', 'timer' => ['mode' => 'duration']],
            ['type' => 'timer', 'timer' => ['mode' => 'duration', 'duration' => 'PT0M']],
            ['type' => 'timer', 'timer' => ['mode' => 'duration', 'duration' => 'P366D']],
            ['type' => 'timer', 'timer' => ['mode' => 'duration', 'duration' => 'PT']],
            ['type' => 'timer', 'timer' => ['mode' => 'duration', 'duration' => 'P1DT']],
            ['type' => 'timer', 'timer' => ['mode' => 'duration', 'duration' => '4H']],
            ['type' => 'timer', 'timer' => ['mode' => 'duration', 'duration' => 'PT4H30S']],
            ['type' => 'timer', 'timer' => ['mode' => 'duration', 'duration' => 'P1W']],
            ['type' => 'timer', 'timer' => ['mode' => 'duration', 'duration' => 'PT4H', 'dateField' => 'data_entrega']],
            ['type' => 'timer', 'timer' => ['mode' => 'date', 'dateField' => 'nao_existe']],
            ['type' => 'timer', 'timer' => ['mode' => 'date', 'dateField' => 'valor']],
            ['type' => 'timer', 'timer' => ['mode' => 'date', 'dateField' => 'data_entrega', 'duration' => 'PT4H']],
            ['type' => 'timer', 'timer' => ['mode' => 'cron', 'duration' => '* * * * *']],
            ['type' => 'user_task', 'timer' => ['mode' => 'duration', 'duration' => 'PT4H']],
            ['type' => 'user_task', 'description' => str_repeat('x', 2001)],
            ['type' => 'user_task', 'description' => ['a']],
            ['type' => 'user_task', 'slaValue' => 3],
            ['type' => 'service_task', 'assignment' => ['mode' => 'group', 'group' => 'COMPRAS']],
        ];
        foreach ($bad as $extra) {
            $op = $this->stageOp($extra);
            if (($extra['type'] ?? null) === 'timer' && ! isset($extra['timer'])) {
                $op['timer'] = null;
            }
            $this->rejects($op);
        }
        $this->assertSame('Só tarefas têm "Quem executa".', $this->rejects($this->stageOp(['type' => 'timer', 'timer' => ['mode' => 'duration', 'duration' => 'PT4H'], 'assignment' => ['mode' => 'requester']])));
        // operação inativa = ausente da lista do contexto
        $this->rejects($this->stageOp(['type' => 'service_task', 'operation' => 'ax.transferAndBlock']), $this->context(['operations' => []]));
    }

    public function test_set_stage_sla_becomes_a_changed_stage_item_with_before_and_after(): void
    {
        $item = $this->validate(['op' => 'set_stage_sla', 'stage' => 'aprovacao', 'value' => 3, 'unit' => 'days', 'reminders' => ['enabled' => true, 'beforePercent' => 80]])[0];
        $this->assertSame(['stage', 'changed', ['sla'], 'task'], [$item['type'], $item['change'], $item['preview']['changes'], 'task']);
        $this->assertNull($item['preview']['before']['sla']);
        $this->assertSame(['value' => 3, 'unit' => 'days', 'text' => '3 dias', 'reminders' => ['enabled' => true, 'beforePercent' => 80, 'text' => 'Lembrete aos 80% do prazo']], $item['preview']['after']['sla']);
        $this->assertSame([], $item['pending']);
        $this->assertSame(['op' => 'set_stage_sla', 'stage' => 'aprovacao', 'value' => 3, 'unit' => 'days', 'reminders' => ['enabled' => true, 'beforePercent' => 80]], $item['op']);

        // etapa que já tem prazo: o "antes" mostra o atual e os lembretes atuais seguem se não foram pedidos
        $changed = $this->validate(['op' => 'set_stage_sla', 'stage' => 'revisada', 'value' => 1, 'unit' => 'business_days'])[0];
        $this->assertSame(['value' => 2, 'unit' => 'days', 'text' => '2 dias'], $changed['preview']['before']['sla']);
        $this->assertSame('1 dia útil', $changed['preview']['after']['sla']['text']);
        $this->assertSame('Lembrete aos 80% do prazo', $changed['preview']['after']['sla']['reminders']['text']);
        $this->assertArrayNotHasKey('reminders', $changed['op']);

        $off = $this->validate(['op' => 'set_stage_sla', 'stage' => 'revisada', 'value' => 2, 'unit' => 'days', 'reminders' => ['enabled' => false]])[0];
        $this->assertSame('Sem lembrete', $off['preview']['after']['sla']['reminders']['text']);
    }

    public function test_business_units_ask_for_a_calendar_only_when_there_is_none(): void
    {
        $op = ['op' => 'set_stage_sla', 'stage' => 'aprovacao', 'value' => 3, 'unit' => 'business_days'];
        $without = $this->validate($op)[0];
        $this->assertCount(1, $without['pending']);
        $this->assertStringContainsString('calendário', $without['pending'][0]);
        $this->assertSame('3 dias úteis', $without['preview']['after']['sla']['text']);
        $this->assertSame([], $this->validate($op, $this->context(['businessCalendar' => true]))[0]['pending']);
        $this->assertSame([], $this->validate(['op' => 'set_stage_sla', 'stage' => 'aprovacao', 'value' => 3, 'unit' => 'days'])[0]['pending']);
    }

    public function test_set_stage_sla_refuses_what_it_does_not_do(): void
    {
        $ok = ['op' => 'set_stage_sla', 'stage' => 'aprovacao', 'value' => 3, 'unit' => 'days'];
        foreach ([
            ['value' => 0], ['value' => -1], ['value' => 366], ['value' => 8761, 'unit' => 'hours'], ['value' => 8761, 'unit' => 'business_hours'], ['value' => 366, 'unit' => 'business_days'],
            ['value' => '3'], ['value' => 2.5], ['value' => true], ['value' => null], ['unit' => 'weeks'], ['unit' => null], ['unit' => ['days']],
            ['stage' => 'fim'], ['stage' => 'inicio'], ['stage' => 'nao_existe'], ['stage' => null],
            ['reminders' => 'sim'], ['reminders' => ['enabled' => 'sim']], ['reminders' => ['beforePercent' => 80]], ['reminders' => ['enabled' => true, 'beforePercent' => 5]],
            ['reminders' => ['enabled' => true, 'beforePercent' => 96]], ['reminders' => ['enabled' => true, 'beforePercent' => '80']], ['reminders' => ['enabled' => true, 'before' => ['mode' => 'hours', 'value' => 4]]],
            ['escalation' => [['after' => 1]]], ['onDue' => 'route'], ['dueTargetKey' => 'fim'], ['actionPlan' => ['mode' => 'capture']],
        ] as $change) {
            $this->rejects($change + $ok);
        }
        // mesma coisa que já está: a mudança não altera nada
        $this->assertStringContainsString('já está assim', $this->rejects(['op' => 'set_stage_sla', 'stage' => 'revisada', 'value' => 2, 'unit' => 'days']));
        $this->assertStringContainsString('já está assim', $this->rejects(['op' => 'set_stage_sla', 'stage' => 'revisada', 'value' => 2, 'unit' => 'days', 'reminders' => ['enabled' => true, 'beforePercent' => 80]]));
        // lembrete diferente já é mudança
        $this->assertCount(1, $this->validate(['op' => 'set_stage_sla', 'stage' => 'revisada', 'value' => 2, 'unit' => 'days', 'reminders' => ['enabled' => true, 'beforePercent' => 50]]));
    }

    public function test_the_deadline_can_target_a_task_created_in_the_same_proposal(): void
    {
        $items = (new AiProposalValidator)->validate([
            ['op' => 'add_stage', 'ref' => 'new:1', 'name' => 'Conferência', 'type' => 'user_task', 'after' => 'aprovacao'],
            ['op' => 'set_stage_sla', 'stage' => 'new:1', 'value' => 4, 'unit' => 'hours'],
        ], $this->context());
        $this->assertSame(['i1'], $items[1]['dependsOn']);
        $this->assertNull($items[1]['preview']['before']['sla']);
        // e uma espera nova não é tarefa: não tem prazo
        $this->expectException(AiProposalRejected::class);
        (new AiProposalValidator)->validate([
            ['op' => 'add_stage', 'ref' => 'new:1', 'name' => 'Aguardar', 'type' => 'timer', 'after' => 'aprovacao', 'timer' => ['mode' => 'duration', 'duration' => 'PT1H']],
            ['op' => 'set_stage_sla', 'stage' => 'new:1', 'value' => 4, 'unit' => 'hours'],
        ], $this->context());
    }

    // ------------------------------------------------------------ contexto

    public function test_the_context_carries_lean_stage_config_and_active_operations_without_credentials(): void
    {
        $task = $this->firstTask();
        app(StageService::class)->update($task, ['config' => ['slaDays' => 5, 'allowReturn' => true, 'reminders' => ['enabled' => true, 'before' => ['mode' => 'percent', 'value' => 70]],
            'notifyAssignee' => ['enabled' => true, 'subject' => 'ASSUNTO-SECRETO-DO-EMAIL', 'body' => 'CORPO-SECRETO {{link}}']]], $this->dev('designer'));
        $context = app(AiContextBuilder::class)->build($this->version());

        $stage = collect($context['stages'])->firstWhere('key', $task->stage_key);
        $this->assertSame(['value' => 5, 'unit' => 'days'], $stage['config']['sla']);
        $this->assertSame(['enabled' => true, 'beforePercent' => 70, 'beforeHours' => null], $stage['config']['reminders']);
        // B14: a tarefa também diz se o e-mail está ligado (nunca o texto), se permite devolver e as aprovações
        $this->assertSame(['sla', 'reminders', 'operation', 'timer', 'notify', 'allowReturn', 'multiApproval', 'simpleApproval', 'visibility'], array_keys($stage['config']));
        $this->assertSame(['enabled' => true, 'groupPolicy' => 'members'], $stage['config']['notify']);
        $this->assertTrue($stage['config']['allowReturn']);
        $json = (string) json_encode($context, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('SECRETO', $json, 'texto de e-mail não vai ao provedor');
        // B15: a visibilidade vai resumida (null quando a etapa não tem regra)
        $this->assertNull($stage['config']['visibility']);

        $this->assertIsBool($context['businessCalendar']);
        foreach ($context['operations'] as $operation) {
            $this->assertSame(['key', 'label', 'inputs', 'outputs'], array_keys($operation));
        }
        $operations = mb_strtolower((string) json_encode($context['operations'], JSON_UNESCAPED_UNICODE));
        foreach (['secret', 'password', 'senha', 'token', 'url', 'http', 'endpoint', 'authorization'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $operations, $forbidden);
        }
    }

    // ------------------------------------------------------------ aplicação

    public function test_applying_a_deadline_keeps_the_rest_of_the_task_configuration_and_one_undo_restores_everything(): void
    {
        $this->enable();
        $task = $this->firstTask();
        app(StageService::class)->update($task, ['config' => ['slaDays' => 5, 'allowReturn' => true, 'allowPass' => true, 'notifyOnComplete' => ['COMPRAS'], 'onDue' => 'none',
            'reminders' => ['enabled' => false, 'before' => ['mode' => 'percent', 'value' => 50], 'overdue' => false]]], $this->dev('designer'));
        $before = DraftSnapshot::take($this->version());

        $c = $this->ask('#mock:sla Dê um prazo');
        $this->assertSame('proposal', $c['status']);
        $this->assertSame('Prazo de “'.$task->name.'”', $c['proposal']['items'][0]['label']);
        $this->applyAll($c);

        $config = $task->fresh()->config;
        $this->assertSame([3, 'days'], [$config['slaValue'], $config['slaUnit']]);
        $this->assertArrayNotHasKey('slaDays', $config, 'o prazo antigo em dias sai (a validação recusa os dois juntos)');
        $this->assertTrue($config['allowReturn'] && $config['allowPass']);
        $this->assertSame(['COMPRAS'], $config['notifyOnComplete']);
        $this->assertSame(['enabled' => true, 'before' => ['mode' => 'percent', 'value' => 80], 'overdue' => false], $config['reminders'], 'só liga e muda a antecedência; o aviso de atraso fica como estava');

        $this->undoLast();
        $this->assertSame($before, DraftSnapshot::take($this->version()));
    }

    public function test_applying_a_wait_and_an_integration_creates_the_stages_and_one_undo_removes_them(): void
    {
        $this->enable();
        $before = DraftSnapshot::take($this->version());

        $timer = $this->ask('#mock:timer Espere dois dias');
        $this->assertSame('proposal', $timer['status']);
        $this->assertSame('timer', $timer['proposal']['items'][0]['preview']['kind']);
        $this->applyAll($timer);
        $stage = ProcessStageVersion::where('definition_version_id', $this->version()->id)->where('stage_type', 'timer')->firstOrFail();
        $this->assertSame(['mode' => 'duration', 'duration' => 'P2D'], $stage->config);
        $this->undoLast();
        $this->assertSame($before, DraftSnapshot::take($this->version()));

        $integration = $this->ask('#mock:integration Chame a integração');
        $this->assertSame('proposal', $integration['status']);
        $this->applyAll($integration);
        $service = ProcessStageVersion::where('definition_version_id', $this->version()->id)->where('stage_type', 'service_task')->firstOrFail();
        $operations = AiContextBuilder::operations();
        $this->assertSame($operations[0]['key'] ?? null, $service->config['operation'] ?? null);
        $this->assertSame('Consulta feita automaticamente pelo sistema.', $service->description);
        if ($operations === []) {
            $this->assertSame(['Selecione a integração executada pela etapa.'], $integration['proposal']['items'][0]['pending']);
        }
        $this->undoLast();
        $this->assertSame($before, DraftSnapshot::take($this->version()));
    }
}
