<?php

namespace Tests\Feature;

use App\Ai\AiAgentService;
use App\Ai\AiPrompt;
use App\Ai\AiProposalValidator;
use App\Ai\AiUsageMetrics;
use App\Models\AiConversation;
use App\Models\DefinitionVersionEvent;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Tenancy\TenantDB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Agente de BPMN (ADR-0030, B01): medição, trilha, preço opcional, acúmulo que sobrevive à limpeza e a classe do prompt. */
class AiAgentMetricsTest extends TestCase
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

    /** Liga o agente com o provedor de teste (ou com o provedor real, já com Http::fake). */
    private function enable(array $body = []): void
    {
        $body += ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-1'];
        $this->as('admin')->putJson(self::SETTINGS, $body)->assertOk();
        $this->as('admin')->postJson(self::SETTINGS.'/test')->assertOk()->assertJsonPath('ok', true);
        // a chave só é enviada uma vez: reenviá-la muda a revisão da chave e invalida o teste de conexão
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => true] + array_diff_key($body, ['apiKey' => 1]))->assertOk()->assertJsonPath('enabled', true);
        $this->as('designer')->postJson('/api/v1/me/ai-agent/consent')->assertNoContent();
    }

    /** @return array<string,mixed> */
    private function ask(string $prompt): array
    {
        $created = $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => $prompt])->assertStatus(202);
        app(AiAgentService::class)->process($created->json('id'));

        return $this->as('designer')->getJson(self::BASE.'/ai-agent/conversations/'.$created->json('id'))->assertOk()->json();
    }

    private function row(string $id): AiConversation
    {
        return AiConversation::findOrFail($id);
    }

    private function metrics(string $query = ''): TestResponse
    {
        return $this->as('admin')->getJson(self::SETTINGS.'/metrics'.$query);
    }

    private function realProvider(string $provider, array $extra = []): void
    {
        config(['bpm.ai.real_providers' => true, 'bpm.integrations.allowed_hosts' => ['llm.test']]);
        $this->enable(['provider' => $provider, 'model' => 'modelo-x', 'apiKey' => 'sk-teste-chave'] + $extra);
    }

    public function test_the_prompt_lives_in_aiprompt_with_a_version_and_cites_every_operation(): void
    {
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-[a-z0-9]+$/', AiPrompt::VERSION);
        $this->assertLessThanOrEqual(16, strlen(AiPrompt::VERSION));
        foreach (AiProposalValidator::OPS as $op) {
            $this->assertStringContainsString($op, AiPrompt::system(), "o prompt não cita a operação $op");
        }
        $this->assertEqualsCanonicalizing(AiProposalValidator::OPS, AiPrompt::operations());
    }

    public function test_the_simulator_records_model_prompt_version_tokens_and_latency_for_every_answered_state(): void
    {
        $this->enable();
        foreach (['Inclua uma revisão do gestor' => 'proposal', '#mock:text_only' => 'text_only', '#mock:unsupported' => 'unsupported', '#mock:invalid' => 'invalid'] as $prompt => $status) {
            $c = $this->ask($prompt);
            $this->assertSame($status, $c['status']);
            $row = $this->row($c['id']);
            $this->assertSame('mock', $row->model, $status);
            $this->assertSame(AiPrompt::VERSION, $row->prompt_version);
            $this->assertGreaterThan(0, $row->input_tokens);
            $this->assertGreaterThan(0, $row->output_tokens);
            $this->assertSame(120, $row->latency_ms);
            $this->assertSame(1, $row->attempts);
        }
    }

    public function test_a_provider_failure_records_only_model_prompt_version_and_latency(): void
    {
        $this->enable();
        foreach (['#mock:provider_unavailable' => 'provider_unavailable', '#mock:limit_reached' => 'limit_reached'] as $prompt => $status) {
            $c = $this->ask($prompt);
            $this->assertSame($status, $c['status']);
            $row = $this->row($c['id']);
            $this->assertSame('mock', $row->model);
            $this->assertSame(AiPrompt::VERSION, $row->prompt_version);
            $this->assertNotNull($row->latency_ms);
            $this->assertNull($row->input_tokens);
            $this->assertNull($row->output_tokens);
        }
    }

    public function test_the_anthropic_and_openai_usage_formats_are_read_and_a_missing_usage_is_null(): void
    {
        config(['bpm.ai.tool_mode' => 'off']); // caminho antigo, de chamada única
        Http::fake(['https://api.anthropic.com/*' => Http::sequence()
            ->push(['content' => [['type' => 'text', 'text' => '{"text":"ok"}']]])
            ->push(['content' => [['type' => 'text', 'text' => '{"text":"Preciso saber o critério.","operations":[]}']], 'usage' => ['input_tokens' => 321, 'output_tokens' => 45]])
            ->push(['content' => [['type' => 'text', 'text' => '{"text":"Sem uso informado.","operations":[]}']]])
            ->push(['content' => [['type' => 'text', 'text' => 'isto não é JSON']], 'usage' => ['input_tokens' => 50, 'output_tokens' => 9]])]);
        $this->realProvider('anthropic');
        $row = $this->row($this->ask('Pedido com uso')['id']);
        $this->assertSame('text_only', $row->status);
        $this->assertSame(['modelo-x', 321, 45], [$row->model, $row->input_tokens, $row->output_tokens]);
        $this->assertGreaterThanOrEqual(0, $row->latency_ms);

        $row = $this->row($this->ask('Pedido sem uso')['id']);
        $this->assertSame('text_only', $row->status);
        $this->assertNull($row->input_tokens);
        $this->assertNull($row->output_tokens);
        $this->assertNotNull($row->latency_ms);

        // resposta fora do formato: o provedor respondeu e cobrou, mas não há proposta; a trilha fica sem tokens (a chamada falhou antes de ler o uso)
        $failed = $this->row($this->ask('Pedido ruim')['id']);
        $this->assertSame('provider_unavailable', $failed->status);
        $this->assertSame('modelo-x', $failed->model);
        $this->assertNotNull($failed->latency_ms);
    }

    public function test_the_openai_compatible_format_reads_prompt_and_completion_tokens(): void
    {
        Http::fake(['https://llm.test/*' => Http::sequence()
            ->push(['choices' => [['message' => ['content' => '{"text":"ok"}']]]])
            ->push(['choices' => [['message' => ['content' => '{"text":"Preciso saber o critério.","operations":[]}']]], 'usage' => ['prompt_tokens' => 210, 'completion_tokens' => 33]])]);
        $this->realProvider('openai_compatible', ['baseUrl' => 'https://llm.test/v1']);
        $row = $this->row($this->ask('Pedido compatível')['id']);
        $this->assertSame(['text_only', 'modelo-x', 210, 33], [$row->status, $row->model, $row->input_tokens, $row->output_tokens]);
    }

    public function test_metrics_totals_rates_tokens_and_cost(): void
    {
        $this->enable();
        $proposal = $this->ask('Inclua uma revisão do gestor');
        $this->ask('Inclua outra revisão do gestor');
        $this->ask('#mock:text_only');
        $this->ask('#mock:unsupported');
        $this->ask('#mock:invalid');
        $this->ask('#mock:provider_unavailable');
        $this->ask('#mock:limit_reached');
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations/'.$proposal['id'].'/apply', ['selectedItemIds' => ['i1', 'i2']])->assertOk();

        $r = $this->metrics()->assertOk();
        $r->assertJsonPath('period.to', now()->toDateString())->assertJsonPath('period.from', now()->subDays(29)->toDateString());
        $this->assertSame(['requests' => 7, 'answered' => 5, 'proposals' => 2, 'applied' => 1, 'discarded' => 0, 'undone' => 0, 'autoApplied' => 0, 'autoUndone' => 0, 'textOnly' => 1, 'unsupported' => 1, 'invalid' => 1,
            'providerUnavailable' => 1, 'limitReached' => 1, 'cancelled' => 0, 'stale' => 0], $r->json('totals'));
        $this->assertEquals(['applyRate' => 0.5, 'undoRate' => 0.0, 'invalidRate' => 0.2, 'autoUndoRate' => null, 'manualUndoRate' => 0.0], $r->json('rates'));
        // 5 respostas de 120 ms do simulador e 2 falhas de provedor com o tempo real medido (≈ 0)
        $this->assertGreaterThanOrEqual((int) floor(5 * 120 / 7), $r->json('latencyMs.avg'));
        $this->assertLessThan(500, $r->json('latencyMs.avg'));
        $this->assertSame([1000, 1000], [$r->json('latencyMs.p50'), $r->json('latencyMs.p95')]);
        $this->assertSame(AiConversation::sum('input_tokens'), $r->json('tokens.input'));
        $this->assertSame((int) AiConversation::sum('output_tokens'), $r->json('tokens.output'));
        $this->assertNull($r->json('cost'), 'sem preço informado, não há custo');
        $r->assertJsonPath('byDay.0.date', now()->toDateString())->assertJsonPath('byDay.0.requests', 7)->assertJsonPath('byDay.0.applied', 1)->assertJsonPath('byDay.0.invalid', 1);
        $r->assertJsonPath('byModel.0.provider', 'mock')->assertJsonPath('byModel.0.model', 'mock')->assertJsonPath('byModel.0.requests', 7)->assertJsonPath('byModel.0.applyRate', 0.5);
        $r->assertJsonPath('byPromptVersion.0.promptVersion', AiPrompt::VERSION)->assertJsonPath('byPromptVersion.0.requests', 7);

        // com preço, o custo vem da conta tokens ÷ 1.000.000 × preço
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => true, 'provider' => 'mock', 'model' => 'mock-1', 'inputPricePerMillion' => 3, 'outputPricePerMillion' => 15.5, 'currency' => 'USD'])->assertOk();
        $cost = $this->metrics()->assertOk()->json('cost');
        $expected = round(AiConversation::sum('input_tokens') / 1_000_000 * 3 + AiConversation::sum('output_tokens') / 1_000_000 * 15.5, 4);
        $this->assertSame('USD', $cost['currency']);
        $this->assertEqualsWithDelta($expected, $cost['amount'], 0.00005);
        $this->assertSame('USD', $this->metrics()->json('byModel.0.cost.currency'));

        // preço pela metade (só a entrada): sem custo
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => true, 'provider' => 'mock', 'model' => 'mock-1', 'outputPricePerMillion' => null])->assertOk();
        $this->assertNull($this->metrics()->json('cost'));
    }

    public function test_top_rejections_are_grouped_after_replacing_quoted_names(): void
    {
        $this->assertSame('A etapa … não existe no rascunho.', AiUsageMetrics::normalizeReason('A etapa "Revisão do gestor" não existe no rascunho.'));
        $this->assertSame('Campo … da etapa … duplicado', AiUsageMetrics::normalizeReason("Campo “parecer” da etapa 'etapa_1' duplicado"));
        $this->assertSame(200, mb_strlen(AiUsageMetrics::normalizeReason(str_repeat('x', 500))));

        $this->enable();
        $this->ask('#mock:invalid');
        $this->ask('#mock:invalid');
        $top = $this->metrics()->assertOk()->json('topRejections');
        $this->assertCount(1, $top);
        $this->assertSame(2, $top[0]['count']);
        $this->assertStringNotContainsString('etapa_inexistente', $top[0]['message']);
    }

    public function test_the_period_is_validated_and_empty_periods_have_null_rates(): void
    {
        $this->enable();
        $this->ask('#mock:text_only');
        $this->metrics('?from=2020-01-01&to=2021-02-05')->assertUnprocessable();            // 401 dias
        $this->metrics('?from=2020-01-01&to=2021-02-03')->assertOk();                         // 400 dias
        $this->metrics('?from=2021-01-02&to=2021-01-01')->assertUnprocessable();
        $this->metrics('?from=ontem')->assertUnprocessable();
        $this->metrics('?from=2021-02-30')->assertUnprocessable();

        $empty = $this->metrics('?from=2020-01-01&to=2020-01-31')->assertOk();
        $this->assertSame(['applyRate' => null, 'undoRate' => null, 'invalidRate' => null, 'autoUndoRate' => null, 'manualUndoRate' => null], $empty->json('rates'));
        $this->assertSame(['avg' => null, 'p50' => null, 'p95' => null], $empty->json('latencyMs'));
        $this->assertSame(0, $empty->json('totals.requests'));
        $this->assertSame([], $empty->json('byDay'));
        $this->assertSame([], $empty->json('topRejections'));
        $empty->assertJsonPath('period', ['from' => '2020-01-01', 'to' => '2020-01-31']);
    }

    public function test_metrics_need_settings_manage_like_usage(): void
    {
        foreach (['designer', 'cq'] as $user) {
            $this->as($user)->getJson(self::SETTINGS.'/usage')->assertForbidden();
            $this->as($user)->getJson(self::SETTINGS.'/metrics')->assertForbidden();
        }
    }

    public function test_undone_counts_only_after_the_undo(): void
    {
        $this->enable();
        $c = $this->ask('Inclua uma revisão do gestor');
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations/'.$c['id'].'/apply', ['selectedItemIds' => ['i1', 'i2']])->assertOk();
        $this->assertEquals([1, 0, 0.0], [$this->metrics()->json('totals.applied'), $this->metrics()->json('totals.undone'), $this->metrics()->json('rates.undoRate')]);

        $event = DefinitionVersionEvent::where('kind', 'ai_applied')->firstOrFail();
        $this->as('designer')->postJson(self::BASE.'/history/'.$event->id.'/undo')->assertOk();
        $this->assertEquals([1, 1, 1.0], [$this->metrics()->json('totals.applied'), $this->metrics()->json('totals.undone'), $this->metrics()->json('rates.undoRate')]);
    }

    public function test_purge_accumulates_before_deleting_is_idempotent_and_keeps_no_text(): void
    {
        $this->enable(['retentionDays' => 1]);
        $applied = $this->ask('Inclua uma revisão do gestor SEGREDO-DO-PEDIDO');
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations/'.$applied['id'].'/apply', ['selectedItemIds' => ['i1', 'i2']])->assertOk();
        $event = DefinitionVersionEvent::where('kind', 'ai_applied')->firstOrFail();
        $this->as('designer')->postJson(self::BASE.'/history/'.$event->id.'/undo')->assertOk();
        $this->ask('#mock:invalid SEGREDO-DO-PEDIDO');
        $this->ask('#mock:text_only');
        $this->ask('#mock:provider_unavailable');

        $before = $this->metrics()->assertOk()->json();
        $this->assertSame(4, $before['totals']['requests']);

        AiConversation::query()->update(['expires_at' => now()->subMinute()]);
        $service = app(AiAgentService::class);
        $this->assertSame(4, $service->purge());
        $this->assertSame(0, AiConversation::count());
        $this->assertSame(0, $service->purge(), 'rodar de novo não conta duas vezes');
        $this->assertEquals($before, $this->metrics()->json(), 'as métricas do período não mudam ao apagar as conversas');

        $stored = DB::table('ai_usage_daily')->get();
        $this->assertCount(1, $stored);
        $this->assertSame(4, (int) $stored[0]->requests);
        $this->assertSame(1, (int) $stored[0]->undone);
        $this->assertStringNotContainsString('SEGREDO-DO-PEDIDO', json_encode($stored));
        $this->assertStringNotContainsString('revisão do gestor', mb_strtolower(json_encode($stored, JSON_UNESCAPED_UNICODE)));

        // novas conversas somam ao acúmulo do mesmo dia sem perder o que já estava
        $this->ask('#mock:text_only');
        $this->assertSame(5, $this->metrics()->json('totals.requests'));
        AiConversation::query()->update(['expires_at' => now()->subMinute()]);
        $service->purge();
        $this->assertSame(5, (int) DB::table('ai_usage_daily')->sum('requests'));
        $this->assertSame(5, $this->metrics()->json('totals.requests'));
    }

    public function test_the_accumulation_is_kept_for_400_days_and_then_pruned(): void
    {
        DB::table('ai_usage_daily')->insert([
            TenantDB::stamp(['day' => now()->subDays(401)->toDateString(), 'provider' => 'mock', 'model' => 'mock', 'prompt_version' => 'x', 'requests' => 3]),
            TenantDB::stamp(['day' => now()->subDays(399)->toDateString(), 'provider' => 'mock', 'model' => 'mock', 'prompt_version' => 'x', 'requests' => 2]),
        ]);
        app(AiAgentService::class)->purge();
        $this->assertSame([2], DB::table('ai_usage_daily')->pluck('requests')->map(fn ($n) => (int) $n)->all());
    }

    public function test_changing_the_price_keeps_the_connection_test_but_changing_the_model_invalidates_it(): void
    {
        $this->enable();
        $this->as('admin')->getJson(self::SETTINGS)->assertJsonPath('lastConnectionTest.current', true)->assertJsonPath('inputPricePerMillion', null)->assertJsonPath('currency', 'BRL');

        $r = $this->as('admin')->putJson(self::SETTINGS, ['enabled' => true, 'provider' => 'mock', 'model' => 'mock-1', 'inputPricePerMillion' => 2.5, 'outputPricePerMillion' => 10, 'currency' => 'USD'])->assertOk();
        $r->assertJsonPath('inputPricePerMillion', 2.5)->assertJsonPath('outputPricePerMillion', 10)->assertJsonPath('currency', 'USD')->assertJsonPath('lastConnectionTest.current', true);

        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-2'])->assertOk()->assertJsonPath('lastConnectionTest.current', false);
    }

    public function test_price_validation_uses_the_problem_format(): void
    {
        foreach ([['inputPricePerMillion', -1], ['outputPricePerMillion', 'caro'], ['inputPricePerMillion', 2000000], ['currency', 'EUR']] as [$field, $value]) {
            $this->as('admin')->putJson(self::SETTINGS, ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-1', $field => $value])
                ->assertUnprocessable()->assertJsonStructure(['errors' => [$field]]);
        }
        // em branco limpa o preço
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-1', 'inputPricePerMillion' => 1])->assertOk();
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-1', 'inputPricePerMillion' => null])->assertOk()->assertJsonPath('inputPricePerMillion', null);
    }
}
