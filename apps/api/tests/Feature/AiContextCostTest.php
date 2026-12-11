<?php

namespace Tests\Feature;

use App\Ai\AiAgentService;
use App\Ai\AiContextBuilder;
use App\Ai\AiContextCompactor;
use App\Ai\AiContextTooLarge;
use App\Ai\AiPrompt;
use App\Ai\AiTools;
use App\Ai\Providers\AnthropicProvider;
use App\Flow\StageService;
use App\Models\AiConversation;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Agente de BPMN (B13): contexto compacto, cache de prompt e custo. */
class AiContextCostTest extends TestCase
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

    /** Fluxo sintético: início, `$n` tarefas em sequência (cada uma com `$fields` campos de texto) e fim. @return array<string,mixed> */
    private function flow(int $n, int $fields = 6): array
    {
        $stages = [['key' => 'inicio', 'name' => 'Início', 'description' => '', 'type' => 'start', 'group' => null, 'assignment' => ['mode' => 'group'], 'fields' => [], 'config' => [], 'deletable' => false]];
        $routes = [];
        $previous = 'inicio';
        for ($i = 1; $i <= $n; $i++) {
            $key = 'etapa_'.$i;
            $stages[] = ['key' => $key, 'name' => 'Etapa número '.$i, 'description' => str_repeat('Descrição longa da etapa. ', 4), 'type' => 'user_task', 'group' => 'COMPRAS', 'assignment' => ['mode' => 'group'],
                'fields' => array_map(fn ($f) => ['key' => 'campo_'.$i.'_'.$f, 'label' => 'Campo '.$f.' da etapa '.$i, 'type' => 'textfield', 'required' => false, 'description' => 'Texto de ajuda do campo '.$f, 'placeholder' => 'Exemplo '.$f], range(1, $fields)),
                'config' => ['sla' => null], 'deletable' => true];
            $routes[] = ['from' => $previous, 'to' => $key, 'label' => null, 'condition' => $i % 10 === 0 ? ['match' => 'all', 'rules' => [['field' => 'campo_'.$i.'_1', 'operator' => 'eq', 'value' => 'x']]] : null, 'default' => false];
            $previous = $key;
        }
        $stages[] = ['key' => 'fim', 'name' => 'Fim', 'description' => '', 'type' => 'end', 'group' => null, 'assignment' => ['mode' => 'group'], 'fields' => [], 'config' => [], 'deletable' => false];
        $routes[] = ['from' => $previous, 'to' => 'fim', 'label' => null, 'condition' => null, 'default' => false];

        return ['flow' => ['name' => 'Fluxo grande'], 'stages' => $stages, 'routes' => $routes, 'groups' => [['key' => 'COMPRAS', 'name' => 'Compras']], 'validation' => ['valid' => true, 'problems' => []]];
    }

    private function stage(array $context, string $key): array
    {
        return collect($context['stages'])->firstWhere('key', $key) ?? $this->fail('etapa '.$key.' não vai no contexto');
    }

    // ------------------------------------------------------------ compactação

    public function test_a_small_flow_is_never_compacted(): void
    {
        $context = $this->flow(3);
        $r = app(AiContextCompactor::class)->compact($context, 'Inclua um campo', 'etapa_2');
        $this->assertFalse($r['compacted']);
        $this->assertSame($context, $r['context']);
        $this->assertArrayNotHasKey('contextTruncated', $r['context']);
    }

    public function test_a_big_flow_keeps_the_focus_neighbours_and_cited_stages_in_detail_and_summarizes_the_rest(): void
    {
        $full = $this->flow(80);
        $budget = (int) (AiContextCompactor::tokens($full) * 0.45);
        $this->assertGreaterThan($budget, AiContextCompactor::tokens($full), 'o fluxo de 80 etapas passa do orçamento');

        $r = app(AiContextCompactor::class)->compact($full, 'Inclua um campo na etapa focada e confira a Etapa número 70', 'etapa_40', $budget);
        $this->assertTrue($r['compacted']);
        $c = $r['context'];
        $this->assertLessThanOrEqual($budget, AiContextCompactor::tokens($c));
        $this->assertTrue($c['contextTruncated']);
        $this->assertStringContainsString('resumidas', $c['contextNote']);
        $this->assertStringContainsString('get_stage', $c['contextNote']);

        // foco e a citada pelo nome: completas; vizinhas até 2 saltos: com os campos (pelo menos chave, rótulo e tipo)
        $this->assertCount(6, $this->stage($c, 'etapa_40')['fields']);
        $this->assertArrayHasKey('description', $this->stage($c, 'etapa_40')['fields'][0] + ['description' => null]);
        $this->assertCount(6, $this->stage($c, 'etapa_70')['fields']);
        foreach (['etapa_38', 'etapa_39', 'etapa_41', 'etapa_42'] as $near) {
            $this->assertArrayNotHasKey('compact', $this->stage($c, $near), $near);
            $this->assertNotEmpty($this->stage($c, $near)['fields']);
        }
        // as demais viram uma linha
        $far = $this->stage($c, 'etapa_5');
        $this->assertSame(['key', 'name', 'type', 'group', 'fieldCount', 'hasCondition', 'compact'], array_keys($far));
        $this->assertSame([6, true, false], [$far['fieldCount'], $far['compact'], $far['hasCondition']]);
        $this->assertTrue($this->stage($c, 'etapa_9')['hasCondition'], 'a condição está na rota que sai da etapa 9');
        // rotas e grupos nunca saem
        $this->assertSame($full['routes'], $c['routes']);
        $this->assertSame($full['groups'], $c['groups']);
        $this->assertCount(82, $c['stages']);
    }

    public function test_the_levels_apply_in_order_and_the_focus_is_never_reduced(): void
    {
        $compactor = app(AiContextCompactor::class);
        $full = $this->flow(30, 12);
        $focusBytes = AiContextCompactor::tokens($this->stage($full, 'etapa_15'));

        // nível 1: só resumir o que está fora do alvo (a vizinha segue com os campos completos)
        $level1 = $compactor->compact($full, 'Revise a Etapa número 3', 'etapa_15', AiContextCompactor::tokens($full) - 1)['context'];
        $this->assertArrayNotHasKey('compact', $this->stage($level1, 'etapa_14'));
        $this->assertArrayHasKey('description', $this->stage($level1, 'etapa_14')['fields'][0]);
        $this->assertArrayHasKey('compact', $this->stage($level1, 'etapa_25'));

        // nível 2: orçamento logo abaixo do nível 1 → vizinhas perdem o detalhe do campo
        $level2 = $compactor->compact($full, 'Revise a Etapa número 3', 'etapa_15', AiContextCompactor::tokens($level1) - 1)['context'];
        $this->assertSame(['key', 'label', 'type'], array_keys($this->stage($level2, 'etapa_14')['fields'][0]));
        $this->assertArrayHasKey('description', $this->stage($level2, 'etapa_15')['fields'][0]);

        // nível 3: orçamento logo abaixo do nível 2 → cortam-se os textos das vizinhas; o foco e a citada seguem completos
        $level3 = $compactor->compact($full, 'Revise a Etapa número 3', 'etapa_15', AiContextCompactor::tokens($level2) - 1)['context'];
        $this->assertArrayNotHasKey('description', $this->stage($level3, 'etapa_14'));
        $this->assertSame($focusBytes, AiContextCompactor::tokens($this->stage($level3, 'etapa_15')), 'o foco nunca é reduzido');
        $this->assertSame(12, count($this->stage($level3, 'etapa_3')['fields']));
        $this->assertArrayHasKey('description', $this->stage($level3, 'etapa_3')['fields'][0], 'a citada nunca perde texto');
    }

    public function test_when_even_the_most_compact_context_does_not_fit_it_is_too_large(): void
    {
        $this->expectException(AiContextTooLarge::class);
        app(AiContextCompactor::class)->compact($this->flow(40), '', 'etapa_20', 300);
    }

    public function test_the_estimate_follows_the_real_size_and_the_default_budget_is_conservative(): void
    {
        $context = $this->flow(5);
        $chars = strlen((string) json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->assertSame((int) ceil($chars / 3.5), AiContextCompactor::tokens($context));
        $this->assertSame(30000, (int) config('bpm.ai.context_budget_tokens'));
    }

    // ------------------------------------------------------------ pedido de ponta a ponta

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

    public function test_a_context_that_does_not_fit_ends_as_invalid_without_consuming_the_quota_or_calling_the_provider(): void
    {
        $this->mockOn();
        config(['bpm.ai.context_budget_tokens' => 2000]);
        $this->as('designer')->getJson(self::BASE.'/ai-agent/availability')->assertJsonPath('usedToday', 0);
        $stages = app(StageService::class);
        foreach (range(1, 40) as $i) {
            $stages->add($this->version(), 'user_task', 'etapa_1', 'Etapa número '.$i, $this->dev('designer'));
        }
        $c = $this->ask('Inclua um campo');
        $this->assertSame(['invalid', 'context_too_large'], [$c['status'], $c['errorCode']]);
        $this->assertSame('O fluxo é grande demais para um único pedido. Aponte uma etapa ou peça por partes.', $c['responseText']);
        $this->assertNull(AiConversation::findOrFail($c['id'])->counted_at);
        $this->as('designer')->getJson(self::BASE.'/ai-agent/availability')->assertJsonPath('usedToday', 0);
    }

    public function test_a_compacted_request_is_flagged_and_the_validation_still_uses_the_complete_context(): void
    {
        $this->mockOn();
        $full = app(AiContextBuilder::class)->build($this->version());
        config(['bpm.ai.context_budget_tokens' => max(2000, (int) (AiContextCompactor::tokens($full) * 0.9))]);
        $c = $this->ask('Inclua um campo');
        $this->assertSame('proposal', $c['status']);
        $this->assertFalse(AiConversation::findOrFail($c['id'])->context_compacted, 'o esqueleto pequeno cabe no orçamento e não é compactado');

        // com o rascunho grande e o orçamento apertado, a conversa registra a compactação e a proposta continua válida (o servidor valida com o completo)
        $stages = app(StageService::class);
        foreach (range(1, 12) as $i) {
            $stages->add($this->version(), 'user_task', 'etapa_1', 'Tarefa '.$i, $this->dev('designer'));
        }
        $full = app(AiContextBuilder::class)->build($this->version());
        config(['bpm.ai.context_budget_tokens' => (int) (AiContextCompactor::tokens($full) * 0.95)]);
        $second = $this->ask('Inclua uma revisão do gestor');
        $this->assertSame('proposal', $second['status']);
        $this->assertTrue(AiConversation::findOrFail($second['id'])->context_compacted);
    }

    // ------------------------------------------------------------ prompt estático

    public function test_the_static_part_of_the_prompt_is_identical_between_requests(): void
    {
        Carbon::setTestNow('2026-12-10 08:00:00');
        $first = [AiPrompt::system().AiPrompt::toolsAddendum(), json_encode(AiTools::definitions()), json_encode(AiPrompt::proposeTool())];
        Carbon::setTestNow('2027-03-02 23:59:59');
        $second = [AiPrompt::system().AiPrompt::toolsAddendum(), json_encode(AiTools::definitions()), json_encode(AiPrompt::proposeTool())];
        Carbon::setTestNow();
        $this->assertSame($first, $second);
        $this->assertSame(hash('sha256', $first[0]), hash('sha256', $second[0]));
        foreach (['2026', '2027', 'Diego', 'solicitacao_de_compra', 'RB7'] as $variable) {
            $this->assertStringNotContainsString($variable, $first[0].$first[1].$first[2], $variable);
        }
    }

    // ------------------------------------------------------------ cache de prompt (Anthropic)

    /** @return array<string,mixed> */
    private function sentBody(string $system): array
    {
        $captured = [];
        Http::swap(new Factory);
        Http::fake(function ($request) use (&$captured) {
            $captured = json_decode($request->body(), true);

            return Http::response(['content' => [['type' => 'text', 'text' => '{"text":"ok","operations":[]}']], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]]);
        });
        config(['bpm.integrations.allowed_hosts' => ['api.anthropic.com']]);
        (new AnthropicProvider('sk-teste', 'modelo-x'))->complete('Pedido', ['stages' => []], null, 100);

        return $captured;
    }

    public function test_the_static_system_prompt_gets_an_ephemeral_cache_point_only_when_big_enough_and_enabled(): void
    {
        $this->assertGreaterThan(AnthropicProvider::MIN_CACHEABLE_TOKENS, (int) ceil(strlen(AiPrompt::system()) / 3.5), 'o prompt real passa do mínimo');
        $body = $this->sentBody(AiPrompt::system());
        $this->assertIsArray($body['system']);
        $this->assertSame(['type' => 'text', 'text' => AiPrompt::system(), 'cache_control' => ['type' => 'ephemeral']], $body['system'][0]);

        config(['bpm.ai.prompt_cache' => false]);
        $this->assertSame(AiPrompt::system(), $this->sentBody(AiPrompt::system())['system'], 'cache desligado: texto simples, sem marcador');
    }

    public function test_a_prompt_below_the_minimum_does_not_send_the_marker(): void
    {
        $reflection = new \ReflectionMethod(AnthropicProvider::class, 'systemBlocks');
        $instance = new AnthropicProvider('k', 'm');
        $this->assertSame('curto', $reflection->invoke($instance, 'curto'));
        $this->assertIsArray($reflection->invoke($instance, str_repeat('x', 8000)));
    }

    // ------------------------------------------------------------ usage com e sem cache

    private function real(string $provider, array $usage): void
    {
        config(['bpm.ai.real_providers' => true, 'bpm.integrations.allowed_hosts' => ['llm.test']]);
        Http::swap(new Factory);
        $ok = $provider === 'anthropic'
            ? ['content' => [['type' => 'text', 'text' => '{"text":"ok","operations":[]}']], 'usage' => $usage]
            : ['choices' => [['message' => ['content' => '{"text":"ok","operations":[]}']]], 'usage' => $usage];
        $ping = $provider === 'anthropic' ? ['content' => [['type' => 'text', 'text' => 'ok']]] : ['choices' => [['message' => ['content' => 'ok']]]];
        Http::fake([$provider === 'anthropic' ? 'https://api.anthropic.com/*' : 'https://llm.test/*' => function ($request) use ($ok, $ping) {
            $b = json_decode($request->body(), true);
            $isPing = ($b['messages'][0]['content'] ?? '') === 'ping' || ($b['messages'][1]['content'] ?? '') === 'ping';

            return Http::response($isPing ? $ping : $ok);
        }]);
        $body = ['enabled' => false, 'provider' => $provider, 'model' => 'modelo-x', 'apiKey' => 'sk-teste', 'inputPricePerMillion' => 3, 'outputPricePerMillion' => 15, 'cacheReadPricePerMillion' => 0.3, 'cacheWritePricePerMillion' => 3.75, 'currency' => 'USD']
            + ($provider === 'openai_compatible' ? ['baseUrl' => 'https://llm.test/v1'] : []);
        config(['bpm.ai.tool_mode' => 'off']);
        $this->as('admin')->putJson(self::SETTINGS, $body)->assertOk();
        $this->as('admin')->postJson(self::SETTINGS.'/test')->assertOk();
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => true] + array_diff_key($body, ['apiKey' => 1]))->assertOk();
        $this->as('designer')->postJson('/api/v1/me/ai-agent/consent')->assertNoContent();
    }

    public function test_anthropic_cache_tokens_are_recorded_and_absent_cache_fields_stay_null(): void
    {
        $this->real('anthropic', ['input_tokens' => 100, 'output_tokens' => 20, 'cache_read_input_tokens' => 900, 'cache_creation_input_tokens' => 300]);
        $row = AiConversation::findOrFail($this->ask('Pedido com cache')['id']);
        $this->assertSame([100, 20, 900, 300], [$row->input_tokens, $row->output_tokens, $row->cache_read_tokens, $row->cache_write_tokens]);

        $this->real('anthropic', ['input_tokens' => 100, 'output_tokens' => 20]);
        $row = AiConversation::findOrFail($this->ask('Pedido sem cache')['id']);
        $this->assertSame([100, null, null], [$row->input_tokens, $row->cache_read_tokens, $row->cache_write_tokens]);
    }

    public function test_the_openai_cached_tokens_are_recorded_only_when_the_provider_reports_them(): void
    {
        $this->real('openai_compatible', ['prompt_tokens' => 1000, 'completion_tokens' => 30, 'prompt_tokens_details' => ['cached_tokens' => 800]]);
        $row = AiConversation::findOrFail($this->ask('Com cache')['id']);
        $this->assertSame([200, 30, 800, null], [$row->input_tokens, $row->output_tokens, $row->cache_read_tokens, $row->cache_write_tokens], 'a entrada normal é prompt − cache');

        $this->real('openai_compatible', ['prompt_tokens' => 1000, 'completion_tokens' => 30]);
        $row = AiConversation::findOrFail($this->ask('Sem cache')['id']);
        $this->assertSame([1000, null, null], [$row->input_tokens, $row->cache_read_tokens, $row->cache_write_tokens]);
    }

    // ------------------------------------------------------------ métricas e custo

    public function test_metrics_report_cache_tokens_hit_rate_cost_with_cache_prices_and_context_size(): void
    {
        $this->real('anthropic', ['input_tokens' => 100, 'output_tokens' => 20, 'cache_read_input_tokens' => 900, 'cache_creation_input_tokens' => 0]);
        $this->ask('Primeiro');
        $this->real('anthropic', ['input_tokens' => 300, 'output_tokens' => 40, 'cache_read_input_tokens' => 100, 'cache_creation_input_tokens' => 600]);
        $this->ask('Segundo');

        $m = $this->as('admin')->getJson(self::SETTINGS.'/metrics')->assertOk()->json();
        $this->assertSame(['input' => 400, 'output' => 60, 'cacheRead' => 1000, 'cacheWrite' => 600], $m['tokens']);
        $this->assertSame(round(1000 / 1400, 4), $m['cacheHitRate']);
        $expected = 400 / 1e6 * 3 + 60 / 1e6 * 15 + 1000 / 1e6 * 0.3 + 600 / 1e6 * 3.75;
        $this->assertEqualsWithDelta($expected, $m['cost']['amount'], 0.0001);
        $this->assertSame([1000, 1000, 0], [$m['context']['avgTokens'], $m['context']['maxTokens'], $m['context']['compactedRequests']], 'tamanho = entrada normal + leitura + gravação de cache; média e máximo');
        $this->assertSame(round(1000 / 1400, 4), $m['byDay'][0]['cacheHitRate']);
        $this->assertSame(1000, $m['byModel'][0]['cacheRead']);
    }

    public function test_cache_prices_are_optional_and_do_not_invalidate_the_connection_test(): void
    {
        $body = ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-1'];
        $this->as('admin')->putJson(self::SETTINGS, $body)->assertOk();
        $this->as('admin')->postJson(self::SETTINGS.'/test')->assertOk();
        $this->as('admin')->putJson(self::SETTINGS, $body + ['cacheReadPricePerMillion' => 0.3, 'cacheWritePricePerMillion' => 3.75])->assertOk()
            ->assertJsonPath('cacheReadPricePerMillion', 0.3)->assertJsonPath('cacheWritePricePerMillion', 3.75);
        $this->as('admin')->getJson(self::SETTINGS)->assertJsonPath('lastConnectionTest.current', true);
        $this->as('admin')->putJson(self::SETTINGS, $body + ['cacheReadPricePerMillion' => -1])->assertStatus(422);
        $this->as('admin')->putJson(self::SETTINGS, $body + ['cacheReadPricePerMillion' => null, 'cacheWritePricePerMillion' => null])->assertOk()->assertJsonPath('cacheReadPricePerMillion', null);
    }

    public function test_the_tool_loop_sums_cache_tokens_over_all_the_turns(): void
    {
        $this->real('anthropic', ['input_tokens' => 1, 'output_tokens' => 1]);
        config(['bpm.ai.tool_mode' => 'auto']);
        $calls = [
            ['content' => [['type' => 'tool_use', 'id' => 'a', 'name' => 'get_validation', 'input' => []]], 'usage' => ['input_tokens' => 100, 'output_tokens' => 10, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 500]],
            ['content' => [['type' => 'tool_use', 'id' => 'p', 'name' => 'propose', 'input' => ['text' => 'Ok.', 'operations' => []]]], 'usage' => ['input_tokens' => 120, 'output_tokens' => 12, 'cache_read_input_tokens' => 500, 'cache_creation_input_tokens' => 0]],
        ];
        Http::swap(new Factory);
        Http::fake(function ($request) use (&$calls) {
            $b = json_decode($request->body(), true);

            return Http::response(($b['messages'][0]['content'] ?? '') === 'ping' ? ['content' => [['type' => 'text', 'text' => 'ok']]] : array_shift($calls));
        });
        $row = AiConversation::findOrFail($this->ask('Pedido com ferramentas')['id']);
        $this->assertSame([220, 22, 500, 500, 1], [$row->input_tokens, $row->output_tokens, $row->cache_read_tokens, $row->cache_write_tokens, $row->tool_calls]);
    }
}
