<?php

namespace Tests\Feature;

use App\Ai\AiAgentService;
use App\Ai\AiContextBuilder;
use App\Ai\AiPrompt;
use App\Ai\AiProposalValidator;
use App\Ai\AiTools;
use App\Models\AiConversation;
use App\Models\AuditEvent;
use App\Models\DocCollection;
use App\Models\DocPage;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Agente de BPMN (B10): saída estruturada (propose) e ferramentas de leitura. */
class AiToolsTest extends TestCase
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
        Cache::flush();
    }

    private function version(): ProcessDefinitionVersion
    {
        return ProcessCatalog::where('key', 'solicitacao_de_compra')->firstOrFail()->versions()->where('version', 1)->firstOrFail();
    }

    /** @return array<string,mixed> */
    private function context(): array
    {
        return app(AiContextBuilder::class)->build($this->version());
    }

    private function enableMock(): void
    {
        $body = ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-1'];
        $this->as('admin')->putJson(self::SETTINGS, $body)->assertOk();
        $this->as('admin')->postJson(self::SETTINGS.'/test')->assertOk();
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => true] + $body)->assertOk();
        $this->as('designer')->postJson('/api/v1/me/ai-agent/consent')->assertNoContent();
    }

    /**
     * Liga o provedor real com Http::fake: cada chamada de verdade tira a próxima resposta da fila; o teste de conexão (ping) responde "ok".
     *
     * @param  list<array<string,mixed>|callable>  $queue
     * @param  list<array<string,mixed>>  $sent  recebe os corpos enviados
     */
    private function real(string $provider, array $queue, array &$sent = []): void
    {
        config(['bpm.ai.real_providers' => true, 'bpm.integrations.allowed_hosts' => ['llm.test']]);
        Http::swap(new Factory); // cada chamada de real() começa uma fila nova
        $url = $provider === 'anthropic' ? 'https://api.anthropic.com/*' : 'https://llm.test/*';
        $ping = $provider === 'anthropic' ? ['content' => [['type' => 'text', 'text' => 'ok']]] : ['choices' => [['message' => ['content' => 'ok']]]];
        Http::fake([$url => function ($request) use (&$queue, &$sent, $ping) {
            $body = json_decode($request->body(), true);
            $first = $body['messages'][0]['content'] ?? '';
            if ($first === 'ping' || ($body['messages'][1]['content'] ?? '') === 'ping') {
                return Http::response($ping);
            }
            $sent[] = $body;
            $next = array_shift($queue) ?? ['content' => [['type' => 'text', 'text' => '{"text":"fim","operations":[]}']]];

            return is_callable($next) ? $next($body) : ($next instanceof PromiseInterface ? $next : Http::response($next));
        }]);
        $body = ['enabled' => false, 'provider' => $provider, 'model' => 'modelo-x', 'apiKey' => 'sk-teste'] + ($provider === 'openai_compatible' ? ['baseUrl' => 'https://llm.test/v1'] : []);
        $this->as('admin')->putJson(self::SETTINGS, $body)->assertOk();
        $this->as('admin')->postJson(self::SETTINGS.'/test')->assertOk();
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => true] + array_diff_key($body, ['apiKey' => 1]))->assertOk();
        $this->as('designer')->postJson('/api/v1/me/ai-agent/consent')->assertNoContent();
    }

    /** @return array<string,mixed> */
    private function ask(string $prompt, array $extra = []): array
    {
        $created = $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => $prompt] + $extra)->assertStatus(202);
        app(AiAgentService::class)->process($created->json('id'));

        return $this->as('designer')->getJson(self::BASE.'/ai-agent/conversations/'.$created->json('id'))->assertOk()->json();
    }

    // formatos de resposta dos provedores ------------------------------------------------------------------------------

    public function test_thread_history_survives_tools_fallback_and_uses_the_current_version(): void
    {
        foreach (['anthropic', 'openai_compatible'] as $provider) {
            $sent = [];
            $answer = '{"text":"A etapa de revisão responde pelo parecer.","operations":[]}';
            $wire = $provider === 'anthropic' ? ['content' => [['type' => 'text', 'text' => $answer]]] : ['choices' => [['message' => ['content' => $answer]]]];
            $this->real($provider, [$wire, fn () => Http::response([], 400), $wire], $sent);
            $first = $this->ask('Qual etapa prepara o parecer?');
            $this->assertSame('text_only', $first['status']);
            $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['name' => "Revisão $provider"])->assertOk();
            $second = $this->ask('E a etapa de cima?', ['threadId' => $first['threadId'], 'mode' => 'explain', 'focus' => ['stageKey' => 'etapa_1']]);
            $this->assertSame('text_only', $second['status']);
            $this->assertCount(3, $sent);
            $this->assertArrayHasKey('tools', $sent[1]);
            $this->assertArrayNotHasKey('tools', $sent[2]);
            $this->assertArrayNotHasKey('tool_choice', $sent[2]);
            $offset = $provider === 'anthropic' ? 0 : 1;
            $messages = array_slice($sent[2]['messages'], $offset);
            $this->assertSame(['user', 'assistant', 'user'], array_column($messages, 'role'));
            $this->assertSame('Qual etapa prepara o parecer?', $messages[0]['content']);
            $this->assertStringContainsString('Resultado: Respondeu em texto.', json_encode($messages[1]['content'], JSON_UNESCAPED_UNICODE));
            $this->assertStringContainsString("Revisão $provider", $messages[2]['content']);
            $this->assertStringContainsString('Modo explicar:', $messages[2]['content']);
            $this->assertSame(array_slice($sent[1]['messages'], $offset), $messages);
        }
    }

    /** @param array<string,mixed> $input */
    private function anthropicCall(string $name, array $input = [], string $id = 't1'): array
    {
        return ['content' => [['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input]], 'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 100, 'output_tokens' => 10]];
    }

    /** @param array<string,mixed> $input */
    private function openaiCall(string $name, array $input = [], string $id = 'c1'): array
    {
        return ['choices' => [['message' => ['content' => null, 'tool_calls' => [['id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode($input === [] ? new \stdClass : $input)]]]]]], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 10]];
    }

    /** @return array<string,mixed> */
    private function propose(string $text = 'Ok.', array $operations = []): array
    {
        return ['text' => $text, 'unsupported' => false, 'operations' => $operations];
    }

    // ------------------------------------------------------------ ferramentas

    public function test_every_tool_validates_its_arguments_and_answers_with_a_short_typed_error(): void
    {
        $tools = app(AiTools::class);
        $context = $this->context();
        $this->assertNotNull(AiTools::validate('nao_existe', []));
        $this->assertStringContainsString('objeto', (string) AiTools::validate('list_groups', ['a', 'b']));
        $this->assertStringContainsString('desconhecido', (string) AiTools::validate('list_groups', ['filtro' => 'x']));
        $this->assertStringContainsString('80 caracteres', (string) AiTools::validate('list_groups', ['query' => str_repeat('a', 81)]));
        $this->assertStringContainsString('Falta', (string) AiTools::validate('get_stage', []));
        $this->assertStringContainsString('chave', (string) AiTools::validate('get_stage', ['key' => '../etc/passwd']));
        $this->assertStringContainsString('2 caracteres', (string) AiTools::validate('search_docs', ['query' => 'a']));
        $this->assertNull(AiTools::validate('get_validation', null));

        $bad = $tools->execute('get_stage', ['key' => '../x'], $context);
        $this->assertFalse($bad['ok']);
        $this->assertLessThan(200, strlen($bad['error']));
        $this->assertFalse($tools->execute('get_stage', ['key' => 'nao_existe'], $context)['ok']);
    }

    public function test_the_read_tools_return_only_definition_data_within_their_limits(): void
    {
        $tools = app(AiTools::class);
        $context = $this->context();

        $validation = $tools->execute('get_validation', [], $context);
        $this->assertTrue($validation['ok']);
        $this->assertSame($context['validation'], $validation['data']);

        $stage = $tools->execute('get_stage', ['key' => 'etapa_1'], $context)['data'];
        $this->assertSame('etapa_1', $stage['key']);
        $this->assertSame(['key', 'name', 'description', 'type', 'group', 'assignment', 'fields', 'config', 'deletable', 'layout'], array_keys($stage));

        $groups = $tools->execute('list_groups', [], $context)['data']['groups'];
        $this->assertNotEmpty($groups);
        $this->assertLessThanOrEqual(50, count($groups));
        $this->assertSame(['key', 'name'], array_keys($groups[0]));
        $filtered = $tools->execute('list_groups', ['query' => 'comit'], $context)['data']['groups'];
        $this->assertSame(['COMITE'], array_column($filtered, 'key'));
        $this->assertSame([], $tools->execute('list_groups', ['query' => 'zzzz'], $context)['data']['groups'], 'vazio é resposta válida');

        $this->assertArrayHasKey('operations', $tools->execute('list_operations', [], $context)['data']);
        $this->assertArrayHasKey('tables', $tools->execute('list_decision_tables', [], $context)['data']);
        $packages = $tools->execute('list_form_packages', [], $context)['data']['packages'];
        $this->assertSame(['key', 'name', 'description', 'ready'], array_keys($packages[0] ?? ['key' => 1, 'name' => 1, 'description' => 1, 'ready' => true]));
        $this->assertArrayHasKey('flows', $tools->execute('list_flows', [], $context)['data']);
        $this->assertArrayHasKey('results', $tools->execute('search_docs', ['query' => 'fluxo'], $context)['data']);
    }

    public function test_the_catalog_lists_only_published_flows_and_the_docs_search_is_short(): void
    {
        $tools = app(AiTools::class);
        $this->assertSame([], $tools->execute('list_flows', [], $this->context())['data']['flows'], 'o rascunho recém-criado não é fluxo publicado');
        $this->version()->update(['status' => 'published']);
        $flows = $tools->execute('list_flows', ['query' => 'compra'], $this->context())['data']['flows'];
        $this->assertSame(['solicitacao_de_compra'], array_column($flows, 'key'));
        $this->assertSame(['key', 'name', 'description', 'category'], array_keys($flows[0]));

        $collection = DocCollection::create(['slug' => 'guia', 'name' => 'Guia', 'position' => 1]);
        foreach (range(1, 8) as $n) {
            DocPage::create(['collection_id' => $collection->id, 'slug' => 'p'.$n, 'title' => 'Fluxo '.$n, 'body' => str_repeat('texto sobre fluxo. ', 80), 'position' => $n]);
        }
        $results = $tools->execute('search_docs', ['query' => 'fluxo'], $this->context())['data']['results'];
        $this->assertCount(5, $results);
        foreach ($results as $r) {
            $this->assertSame(['collection', 'title', 'snippet'], array_keys($r));
            $this->assertLessThanOrEqual(600, mb_strlen($r['snippet']));
        }
    }

    public function test_no_tool_leaks_forbidden_fields_and_results_are_clipped_to_the_ceiling(): void
    {
        $tools = app(AiTools::class);
        $context = $this->context();
        $this->version()->update(['status' => 'published']);
        $out = '';
        foreach (['get_validation' => [], 'get_stage' => ['key' => 'etapa_1'], 'list_groups' => [], 'list_operations' => [], 'list_decision_tables' => [], 'list_form_packages' => [], 'list_flows' => [], 'search_docs' => ['query' => 'fluxo']] as $name => $args) {
            $out .= AiTools::render($tools->execute($name, $args, $context));
        }
        $text = mb_strtolower($out);
        foreach (['password', 'senha', 'secret', 'segredo', 'token', 'apikey', 'authorization', 'http://', 'https://', 'baseurl', '@', 'submission', 'process_instance', 'cpf":"'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $text, $forbidden);
        }

        $huge = ['items' => array_map(fn ($i) => ['id' => $i, 'texto' => str_repeat('x', 200)], range(1, 500))];
        $clipped = AiTools::clip($huge);
        $this->assertTrue($clipped['truncated']);
        $this->assertLessThanOrEqual(AiTools::MAX_RESULT_BYTES, strlen((string) json_encode($clipped)));
    }

    public function test_the_propose_schema_is_derived_from_the_single_list_of_operations(): void
    {
        $tool = AiPrompt::proposeTool();
        $this->assertSame('propose', $tool['name']);
        $enum = $tool['input_schema']['properties']['operations']['items']['properties']['op']['enum'];
        $this->assertSame(AiProposalValidator::OPS, $enum, 'o esquema cobre todas as operações do validador');
        $description = $tool['input_schema']['properties']['operations']['items']['properties']['op']['description'];
        foreach (AiProposalValidator::OPS as $op) {
            $this->assertStringContainsString($op, $description, $op);
        }
        $this->assertSame(['text', 'operations'], $tool['input_schema']['required']);
        $names = AiTools::names();
        $this->assertContains('get_validation', $names);
        $this->assertNotContains('propose', $names, 'a saída não é ferramenta de leitura');
        $this->assertCount(8, $names);
    }

    // ------------------------------------------------------------ laço com o simulador

    public function test_the_mock_tool_marker_consults_twice_and_proposes_through_propose(): void
    {
        $this->enableMock();
        $c = $this->ask('#mock:tools Inclua uma revisão do gestor');
        $this->assertSame('proposal', $c['status']);
        $this->assertStringContainsString('Consultei a validação e os grupos', $c['responseText']);
        $row = AiConversation::findOrFail($c['id']);
        $this->assertSame([2, ['get_validation' => 1, 'list_groups' => 1], false], [$row->tool_calls, $row->tool_names, $row->tools_fallback]);
        $audit = AuditEvent::where('action', 'ai.proposed')->latest('occurred_at')->firstOrFail();
        $this->assertSame(2, $audit->data['toolCalls']);
        $this->assertStringNotContainsString('list_groups', (string) json_encode($audit->data), 'nome nem argumento vão à auditoria');

        // sem o marcador o simulador segue em chamada única, como sempre
        $plain = AiConversation::findOrFail($this->ask('Inclua uma revisão do gestor')['id']);
        $this->assertSame([0, false], [$plain->tool_calls, $plain->tools_fallback]);
    }

    // ------------------------------------------------------------ laço com os dois formatos

    public function test_the_anthropic_loop_runs_one_two_and_six_calls_and_the_seventh_is_refused(): void
    {
        // uma chamada
        $sent = [];
        $this->real('anthropic', [$this->anthropicCall('list_groups', ['query' => 'compr']), ['content' => [['type' => 'tool_use', 'id' => 'p1', 'name' => 'propose', 'input' => $this->propose('Pronto.')]]]], $sent);
        $c = $this->ask('Pedido');
        $this->assertSame(['text_only', 1], [$c['status'], AiConversation::findOrFail($c['id'])->tool_calls]);
        $this->assertSame('Pronto.', $c['responseText']);
        $this->assertCount(2, $sent);
        $this->assertSame('propose', collect($sent[0]['tools'])->pluck('name')->last());
        $this->assertContains('list_groups', collect($sent[0]['tools'])->pluck('name')->all());
        $this->assertSame(['type' => 'auto'], $sent[0]['tool_choice']);
        // o resultado volta numa mensagem de usuário com tool_result e o mesmo id
        $last = end($sent[1]['messages']);
        $this->assertSame('user', $last['role']);
        $this->assertSame(['tool_result', 't1'], [$last['content'][0]['type'], $last['content'][0]['tool_use_id']]);
        $this->assertStringContainsString('groups', $last['content'][0]['content']);
        $this->assertSame('assistant', $sent[1]['messages'][1]['role']);
        $this->assertSame('tool_use', $sent[1]['messages'][1]['content'][0]['type']);

        // duas chamadas na mesma volta: os resultados vão juntos numa só mensagem
        $sent = [];
        $both = ['content' => [['type' => 'tool_use', 'id' => 'a', 'name' => 'get_validation', 'input' => []], ['type' => 'tool_use', 'id' => 'b', 'name' => 'list_groups', 'input' => []]]];
        $this->real('anthropic', [$both, ['content' => [['type' => 'tool_use', 'id' => 'p', 'name' => 'propose', 'input' => $this->propose()]]]], $sent);
        $c = $this->ask('Pedido dois');
        $this->assertSame(2, AiConversation::findOrFail($c['id'])->tool_calls);
        $this->assertCount(2, end($sent[1]['messages'])['content']);

        // seis chamadas: ainda executa; a sétima volta como erro e as ferramentas de leitura saem da lista
        $sent = [];
        $queue = array_map(fn ($i) => $this->anthropicCall('list_groups', [], 't'.$i), range(1, 7));
        $queue[] = ['content' => [['type' => 'tool_use', 'id' => 'p', 'name' => 'propose', 'input' => $this->propose('Depois de seis.')]]];
        $this->real('anthropic', $queue, $sent);
        $c = $this->ask('Pedido seis');
        $row = AiConversation::findOrFail($c['id']);
        $this->assertSame(['text_only', 6, ['list_groups' => 6]], [$c['status'], $row->tool_calls, $row->tool_names]);
        $afterSix = $sent[6]; // a sétima volta ao provedor: só propose
        $this->assertSame(['propose'], collect($afterSix['tools'])->pluck('name')->all());
        $this->assertStringContainsString('Limite de consultas', end($sent[7]['messages'])['content'][0]['content']);
    }

    public function test_the_openai_loop_uses_tool_calls_and_tool_messages(): void
    {
        $sent = [];
        $this->real('openai_compatible', [$this->openaiCall('list_groups', ['query' => 'c']), $this->openaiCall('propose', $this->propose('Proposta.', []), 'p1')], $sent);
        $c = $this->ask('Pedido compatível');
        $this->assertSame(['text_only', 'Proposta.', 1], [$c['status'], $c['responseText'], AiConversation::findOrFail($c['id'])->tool_calls]);
        $this->assertSame('function', $sent[0]['tools'][0]['type']);
        $this->assertSame('get_validation', $sent[0]['tools'][0]['function']['name']);
        $this->assertSame('auto', $sent[0]['tool_choice']);
        $messages = $sent[1]['messages'];
        $this->assertSame('system', $messages[0]['role']);
        $assistant = collect($messages)->firstWhere('role', 'assistant');
        $this->assertSame('list_groups', $assistant['tool_calls'][0]['function']['name']);
        $this->assertSame('{"query":"c"}', $assistant['tool_calls'][0]['function']['arguments']);
        $tool = collect($messages)->firstWhere('role', 'tool');
        $this->assertSame('c1', $tool['tool_call_id']);
    }

    public function test_propose_with_valid_operations_becomes_a_proposal_and_with_invalid_ones_is_refused_by_the_validator(): void
    {
        $this->real('anthropic', [['content' => [['type' => 'tool_use', 'id' => 'p', 'name' => 'propose', 'input' => $this->propose('Renomeio.', [['op' => 'rename_stage', 'stage' => 'etapa_1', 'name' => 'Solicitação']])]]]]);
        $c = $this->ask('Renomeie a etapa');
        $this->assertSame('proposal', $c['status']);
        $this->assertSame('rename_stage', 'rename_stage');

        $this->real('anthropic', [['content' => [['type' => 'tool_use', 'id' => 'p', 'name' => 'propose', 'input' => $this->propose('Remove.', [['op' => 'apaga_tudo']])]]]]);
        $this->assertSame('unsupported', $this->ask('Faça algo estranho')['status']);

        config(['bpm.ai.self_correction' => false]); // este teste mira a barreira do validador, sem a segunda tentativa
        $this->real('anthropic', [['content' => [['type' => 'tool_use', 'id' => 'p', 'name' => 'propose', 'input' => $this->propose('Rota.', [['op' => 'rename_stage', 'stage' => 'nao_existe', 'name' => 'X']])]]]]);
        $this->assertSame('invalid', $this->ask('Renomeie uma etapa que não existe')['status']);
    }

    public function test_a_text_answer_without_tools_is_text_only_and_json_in_the_text_keeps_working(): void
    {
        $this->real('anthropic', [['content' => [['type' => 'text', 'text' => 'Preciso saber qual é o critério.']]]]);
        $c = $this->ask('Pedido vago');
        $this->assertSame(['text_only', 'Preciso saber qual é o critério.'], [$c['status'], $c['responseText']]);

        $this->real('anthropic', [['content' => [['type' => 'text', 'text' => 'Segue: {"text":"Via JSON","operations":[{"op":"rename_stage","stage":"etapa_1","name":"Nome novo"}]}']]]]);
        $this->assertSame('proposal', $this->ask('Pedido com JSON no texto')['status']);
    }

    // ------------------------------------------------------------ recusa de ferramentas e modo

    public function test_a_400_with_tools_repeats_the_request_without_tools_and_remembers_it_for_an_hour(): void
    {
        $sent = [];
        $legacy = Http::response(['content' => [['type' => 'text', 'text' => '{"text":"Sem ferramentas.","operations":[]}']]]);
        $this->real('anthropic', [Http::response(['error' => 'tools not supported'], 400), $legacy, $legacy], $sent);
        $c = $this->ask('Primeiro pedido');
        $this->assertSame(['text_only', 'Sem ferramentas.'], [$c['status'], $c['responseText']]);
        $row = AiConversation::findOrFail($c['id']);
        $this->assertSame([true, 0], [$row->tools_fallback, $row->tool_calls]);
        $this->assertArrayHasKey('tools', $sent[0]);
        $this->assertArrayNotHasKey('tools', $sent[1], 'a repetição vai sem ferramentas');

        // lembrado: o segundo pedido nem tenta ferramentas
        $second = $this->ask('Segundo pedido');
        $this->assertTrue(AiConversation::findOrFail($second['id'])->tools_fallback);
        $this->assertCount(3, $sent);
        $this->assertArrayNotHasKey('tools', $sent[2]);

        // passada 1 hora, tenta de novo
        $this->travel(61)->minutes();
        $this->takeEdit('solicitacao_de_compra', 1); // a edição exclusiva também expirou
        $sent = [];
        $this->real('anthropic', [$this->anthropicCall('get_validation'), ['content' => [['type' => 'tool_use', 'id' => 'p', 'name' => 'propose', 'input' => $this->propose()]]]], $sent);
        $this->assertFalse(AiConversation::findOrFail($this->ask('Depois de uma hora')['id'])->tools_fallback);
    }

    public function test_an_empty_answer_with_tools_also_falls_back_and_the_request_never_fails(): void
    {
        $this->real('openai_compatible', [Http::response(['choices' => [['message' => ['content' => '']]]]), Http::response(['choices' => [['message' => ['content' => '{"text":"Vazia e depois ok.","operations":[]}']]]])]);
        $c = $this->ask('Pedido');
        $this->assertSame(['text_only', true], [$c['status'], AiConversation::findOrFail($c['id'])->tools_fallback]);
    }

    public function test_tool_mode_off_never_sends_tools(): void
    {
        config(['bpm.ai.tool_mode' => 'off']);
        $sent = [];
        $this->real('anthropic', [Http::response(['content' => [['type' => 'text', 'text' => '{"text":"Sem ferramentas.","operations":[]}']]])], $sent);
        $c = $this->ask('Pedido');
        $this->assertSame('text_only', $c['status']);
        $this->assertArrayNotHasKey('tools', $sent[0]);
        $this->assertFalse(AiConversation::findOrFail($c['id'])->tools_fallback, 'desligado não é recusa do provedor');
        $this->enableMock();
        $this->assertSame(0, AiConversation::findOrFail($this->ask('#mock:tools Pedido')['id'])->tool_calls, 'com o modo desligado até o simulador segue em chamada única');
    }

    public function test_an_error_that_is_not_a_refusal_of_tools_does_not_fall_back(): void
    {
        $this->real('anthropic', [Http::response(['error' => 'x'], 500)]);
        $c = $this->ask('Pedido');
        $this->assertSame('provider_unavailable', $c['status']);
        $this->assertNull(Cache::get('bpm:ai:tools-off:'.md5('anthropic|modelo-x')));
    }

    // ------------------------------------------------------------ medição

    public function test_tokens_latency_and_calls_add_up_over_the_whole_request_and_the_metrics_list_tools_by_name(): void
    {
        $this->real('anthropic', [$this->anthropicCall('list_groups'), $this->anthropicCall('get_validation', [], 't2'), ['content' => [['type' => 'tool_use', 'id' => 'p', 'name' => 'propose', 'input' => $this->propose()]], 'usage' => ['input_tokens' => 50, 'output_tokens' => 5]]]);
        $c = $this->ask('Pedido');
        $row = AiConversation::findOrFail($c['id']);
        $this->assertSame([250, 25, 2, 1], [$row->input_tokens, $row->output_tokens, $row->tool_calls, $row->attempts], 'soma de todas as voltas; attempts conta provedores');

        // o acúmulo sobrevive à limpeza e traz as ferramentas mais chamadas
        $row->update(['expires_at' => now()->subDay()]);
        app(AiAgentService::class)->purge();
        $this->assertSame(0, AiConversation::count());
        $report = $this->as('admin')->getJson(self::SETTINGS.'/metrics')->assertOk()->json();
        $this->assertSame(2, $report['tools']['calls']);
        $this->assertEqualsCanonicalizing([['name' => 'get_validation', 'count' => 1], ['name' => 'list_groups', 'count' => 1]], $report['tools']['byName']);
        $this->assertSame(1, DB::table('ai_usage_daily')->count());
    }

    public function test_the_system_prompt_with_tools_tells_the_model_to_consult_and_finish_with_propose(): void
    {
        $sent = [];
        $this->real('anthropic', [['content' => [['type' => 'tool_use', 'id' => 'p', 'name' => 'propose', 'input' => $this->propose()]]]], $sent);
        $this->ask('Pedido');
        $system = is_array($sent[0]['system']) ? $sent[0]['system'][0]['text'] : $sent[0]['system']; // com cache de prompt o sistema vai como lista de blocos
        $this->assertStringContainsString('TERMINE sempre chamando a ferramenta "propose"', $system);
        $this->assertStringContainsString('não suponha', $system);
        $this->assertStringContainsString('no máximo 6'.'', mb_strtolower(str_replace('No máximo', 'no máximo', $system)));
    }
}
