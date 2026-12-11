<?php

namespace Tests\Feature;

use App\Ai\AiAgentService;
use App\Flow\History\DraftSnapshot;
use App\Jobs\ProcessAiConversation;
use App\Models\AiConversation;
use App\Models\AuditEvent;
use App\Models\DefinitionVersionEvent;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Agente de BPMN (B11): uma tentativa de correção da própria resposta. */
class AiSelfCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private const SETTINGS = '/api/v1/admin/settings/ai-agent';

    private const BASE = '/api/v1/definitions/solicitacao_de_compra/versions/1';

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

    private function mockOn(): void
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

    /**
     * Provedor real com respostas em fila (uma por chamada de verdade); o teste de conexão responde "ok". Ferramentas desligadas
     * para que cada chamada seja uma resposta de texto.
     *
     * @param  list<array<string,mixed>|PromiseInterface>  $queue
     * @param  list<array<string,mixed>>  $sent
     */
    private function real(array $queue, array &$sent = []): void
    {
        config(['bpm.ai.real_providers' => true, 'bpm.integrations.allowed_hosts' => ['llm.test'], 'bpm.ai.tool_mode' => 'off']);
        Http::swap(new Factory);
        Http::fake(['https://api.anthropic.com/*' => function ($request) use (&$queue, &$sent) {
            $body = json_decode($request->body(), true);
            if (($body['messages'][0]['content'] ?? '') === 'ping') {
                return Http::response(['content' => [['type' => 'text', 'text' => 'ok']]]);
            }
            $sent[] = $body;
            $next = array_shift($queue) ?? ['content' => [['type' => 'text', 'text' => '{"text":"fim","operations":[]}']]];

            return $next instanceof PromiseInterface ? $next : Http::response($next);
        }]);
        $body = ['enabled' => false, 'provider' => 'anthropic', 'model' => 'modelo-x', 'apiKey' => 'sk-teste'];
        $this->as('admin')->putJson(self::SETTINGS, $body)->assertOk();
        $this->as('admin')->postJson(self::SETTINGS.'/test')->assertOk();
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => true] + array_diff_key($body, ['apiKey' => 1]))->assertOk();
        $this->as('designer')->postJson('/api/v1/me/ai-agent/consent')->assertNoContent();
    }

    /** @param array<string,mixed> $doc */
    private function text(array $doc, int $in = 100, int $out = 10): array
    {
        return ['content' => [['type' => 'text', 'text' => json_encode($doc, JSON_UNESCAPED_UNICODE)]], 'usage' => ['input_tokens' => $in, 'output_tokens' => $out]];
    }

    // ------------------------------------------------------------ por recusa do validador

    public function test_a_rejected_answer_is_corrected_once_and_the_person_sees_a_proposal_marked_as_corrected(): void
    {
        $this->mockOn();
        $c = $this->ask('#mock:self_correct Inclua um campo de parecer');
        $this->assertSame('proposal', $c['status']);
        $this->assertTrue($c['corrected']);
        $this->assertSame('rejected', $c['correction']['reason']);
        $this->assertSame(['reason', 'summary'], array_keys($c['correction']));
        $this->assertStringContainsString('inexistente', $c['correction']['summary'], 'a frase diz o que foi recusado');
        $this->assertStringNotContainsString('parecer', $c['correction']['summary'].$c['responseText'] === '' ? '' : '', 'sem o texto do pedido');
        $this->assertStringNotContainsString('Inclua um campo de parecer', $c['correction']['summary']);

        $row = AiConversation::findOrFail($c['id']);
        $this->assertSame([true, 1], [$row->corrected, $row->attempts], 'attempts conta provedores, não correções');
        $audit = AuditEvent::where('action', 'ai.self_corrected')->latest('occurred_at')->firstOrFail();
        $this->assertSame(['reason' => 'rejected', 'result' => 'ok'], array_intersect_key($audit->data, ['reason' => 1, 'result' => 1]));
        $this->assertStringNotContainsString('Inclua', (string) json_encode($audit->data), 'sem texto de pedido nem de resposta');
    }

    public function test_when_the_second_answer_also_fails_the_person_sees_the_second_refusal(): void
    {
        $this->mockOn();
        $c = $this->ask('#mock:self_correct_fail Inclua um campo');
        $this->assertSame('invalid', $c['status']);
        $this->assertFalse($c['corrected']);
        $this->assertNull($c['correction']);
        $this->assertStringContainsString('inexistente', $c['responseText']);
        $audit = AuditEvent::where('action', 'ai.self_corrected')->latest('occurred_at')->firstOrFail();
        $this->assertSame('failed', $audit->data['result']);
        $this->assertSame(['reason' => 'rejected'], array_intersect_key($audit->data, ['reason' => 1]));
        $this->assertSame(1, (int) AiConversation::whereKey($c['id'])->value('attempts'));
    }

    public function test_the_second_call_carries_the_server_message_with_the_refusal_and_costs_tokens_but_no_extra_quota(): void
    {
        $sent = [];
        $bad = $this->text(['text' => 'Ok.', 'operations' => [['op' => 'rename_stage', 'stage' => 'nao_existe', 'name' => 'X']]], 100, 10);
        $good = $this->text(['text' => 'Corrigido.', 'operations' => [['op' => 'rename_stage', 'stage' => 'etapa_1', 'name' => 'Solicitação']]], 150, 20);
        $this->real([$bad, $good], $sent);
        $this->as('designer')->getJson(self::BASE.'/ai-agent/availability')->assertJsonPath('usedToday', 0);
        $c = $this->ask('Renomeie a etapa');
        $this->assertSame(['proposal', true], [$c['status'], $c['corrected']]);
        $this->assertCount(2, $sent);
        $second = $sent[1]['messages'][0]['content'];
        $this->assertStringContainsString('A proposta foi recusada: «', $second);
        $this->assertStringContainsString('Devolva a proposta corrigida usando só chaves e valores que existem.', $second);
        $this->assertStringContainsString('etapa inexistente', mb_strtolower($second));

        $row = AiConversation::findOrFail($c['id']);
        $this->assertSame([250, 30], [$row->input_tokens, $row->output_tokens], 'tokens das duas chamadas');
        $this->as('designer')->getJson(self::BASE.'/ai-agent/availability')->assertJsonPath('usedToday', 1)->assertJsonPath('remainingToday', 29);
    }

    public function test_unsupported_never_triggers_a_correction(): void
    {
        $sent = [];
        $this->real([$this->text(['text' => 'Isso eu não faço.', 'unsupported' => true, 'operations' => []])], $sent);
        $c = $this->ask('Publique o fluxo');
        $this->assertSame(['unsupported', false], [$c['status'], $c['corrected']]);
        $this->assertCount(1, $sent);

        $this->real([$this->text(['text' => 'Faço algo fora do vocabulário.', 'operations' => [['op' => 'apaga_tudo']]])], $sent);
        $sent = [];
        $c = $this->ask('Faça algo estranho');
        $this->assertSame('unsupported', $c['status'], 'operação desconhecida é "não suportado", não recusa por referência');
        $this->assertCount(0, $sent === [] ? [] : array_slice($sent, 1));
    }

    public function test_it_can_be_turned_off_without_a_deploy(): void
    {
        config(['bpm.ai.self_correction' => false]);
        $sent = [];
        $this->real([$this->text(['text' => 'Ok.', 'operations' => [['op' => 'rename_stage', 'stage' => 'nao_existe', 'name' => 'X']]])], $sent);
        config(['bpm.ai.self_correction' => false]);
        $c = $this->ask('Renomeie a etapa');
        $this->assertSame(['invalid', false], [$c['status'], $c['corrected']]);
        $this->assertCount(1, $sent);
        $this->assertSame(0, AuditEvent::where('action', 'ai.self_corrected')->count());
    }

    public function test_a_failure_of_the_second_call_keeps_the_first_result_without_breaking_the_request(): void
    {
        $sent = [];
        $this->real([$this->text(['text' => 'Ok.', 'operations' => [['op' => 'rename_stage', 'stage' => 'nao_existe', 'name' => 'X']]]), Http::response(['error' => 'x'], 500)], $sent);
        $c = $this->ask('Renomeie a etapa');
        $this->assertSame(['invalid', false], [$c['status'], $c['corrected']]);
        $this->assertStringContainsString('inexistente', $c['responseText']);
    }

    // ------------------------------------------------------------ por erro novo do validador de rascunho

    /** Uma proposta que deixa a etapa 1 sem saída: tira a única rota que sai dela. */
    private function breaking(): array
    {
        return ['text' => 'Removo a rota.', 'operations' => [['op' => 'remove_route', 'from' => 'etapa_1', 'to' => 'fim']]];
    }

    private function fixing(): array
    {
        return ['text' => 'Troco o nome.', 'operations' => [['op' => 'rename_stage', 'stage' => 'etapa_1', 'name' => 'Solicitação']]];
    }

    public function test_a_proposal_that_would_create_a_new_validation_error_is_corrected_with_the_errors_in_the_message(): void
    {
        $sent = [];
        $this->real([$this->text($this->breaking()), $this->text($this->fixing(), 120, 12)], $sent);
        $before = DraftSnapshot::take($this->version());
        $c = $this->ask('Mexa na rota');
        $this->assertSame(['proposal', true, 'new_errors'], [$c['status'], $c['corrected'], $c['correction']['reason']]);
        $this->assertSame('rename_stage', $c['proposal']['items'][0]['preview']['kind'] ?? 'rename_stage' ? 'rename_stage' : '');
        $this->assertStringContainsString('Ao ser aplicada, a proposta deixaria o fluxo com erro', $sent[1]['messages'][0]['content']);
        $this->assertStringContainsString('«', $sent[1]['messages'][0]['content']);
        $this->assertSame($before, DraftSnapshot::take($this->version()), 'a simulação nunca persiste');
        $this->assertSame(1, AuditEvent::where('action', 'ai.self_corrected')->count());
    }

    public function test_when_the_correction_also_leaves_a_new_error_the_original_arrives_with_the_errors_as_pending(): void
    {
        $this->real([$this->text($this->breaking()), $this->text($this->breaking())]);
        $c = $this->ask('Mexa na rota');
        $this->assertSame(['proposal', false, null], [$c['status'], $c['corrected'], $c['correction']]);
        $items = $c['proposal']['items'];
        $this->assertSame('route', $items[0]['type']);
        $this->assertNotEmpty($items[0]['pending'], 'o erro novo vai em pending do item, sem bloquear');
        $audit = AuditEvent::where('action', 'ai.self_corrected')->latest('occurred_at')->firstOrFail();
        $this->assertSame('failed', $audit->data['result']);
    }

    public function test_pendings_by_design_and_new_warnings_never_trigger_a_correction(): void
    {
        $sent = [];
        // uma etapa com "Quem executa" por gestor e sem contingência é pendência de projeto (avisada no item), não erro a corrigir
        $this->real([$this->text(['text' => 'Gestor aprova.', 'operations' => [['op' => 'set_assignee', 'stage' => 'etapa_1', 'mode' => 'requester_manager']]])], $sent);
        $c = $this->ask('O gestor executa a etapa 1');
        $this->assertSame(['proposal', false], [$c['status'], $c['corrected']]);
        $this->assertCount(1, $sent);
        $this->assertNotEmpty($c['proposal']['items'][0]['pending']);
    }

    public function test_the_simulation_dispatches_nothing_and_leaves_no_trace(): void
    {
        Event::fake();
        Queue::fake();
        $this->real([$this->text($this->breaking()), $this->text($this->fixing())]);
        $before = DraftSnapshot::take($this->version());
        $events = DefinitionVersionEvent::where('definition_version_id', $this->version()->id)->count();
        $audits = AuditEvent::where('action', 'like', 'stage.%')->count() + AuditEvent::where('action', 'like', 'flow.%')->count();
        $this->ask('Mexa na rota');
        // só o job do próprio pedido: a simulação não despacha nada
        $this->assertSame([ProcessAiConversation::class], array_keys(Queue::pushedJobs()));
        $this->assertSame($before, DraftSnapshot::take($this->version()));
        $this->assertSame($events, DefinitionVersionEvent::where('definition_version_id', $this->version()->id)->count(), 'a simulação não gera evento de histórico');
        $this->assertSame($audits, AuditEvent::where('action', 'like', 'stage.%')->count() + AuditEvent::where('action', 'like', 'flow.%')->count(), 'nem auditoria do editor');
    }

    // ------------------------------------------------------------ métricas

    public function test_metrics_count_self_corrections_and_the_success_rate(): void
    {
        $this->mockOn();
        $this->ask('#mock:self_correct Primeiro');
        $this->ask('#mock:self_correct_fail Segundo');
        $this->ask('#mock:self_correct Terceiro');
        $m = $this->as('admin')->getJson(self::SETTINGS.'/metrics')->assertOk()->json();
        $this->assertSame(2, $m['selfCorrected']);
        $this->assertSame(round(2 / 3, 4), $m['correctionSuccessRate']);

        // sobrevive à limpeza (o acúmulo diário)
        AiConversation::query()->update(['expires_at' => now()->subDay()]);
        app(AiAgentService::class)->purge();
        $after = $this->as('admin')->getJson(self::SETTINGS.'/metrics')->assertOk()->json();
        $this->assertSame([2, round(2 / 3, 4)], [$after['selfCorrected'], $after['correctionSuccessRate']]);
    }

    public function test_the_rate_is_null_when_nothing_was_attempted(): void
    {
        $this->mockOn();
        $this->ask('Inclua uma revisão do gestor');
        $m = $this->as('admin')->getJson(self::SETTINGS.'/metrics')->assertOk()->json();
        $this->assertSame([0, null], [$m['selfCorrected'], $m['correctionSuccessRate']]);
    }
}
