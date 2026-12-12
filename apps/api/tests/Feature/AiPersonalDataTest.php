<?php

namespace Tests\Feature;

use App\Ai\AiAgentService;
use App\Ai\AiContextBuilder;
use App\Ai\PersonalDataDetector;
use App\Flow\StageService;
use App\Models\AiConversation;
use App\Models\AuditEvent;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Agente de BPMN (B09): dados pessoais no pedido e resultado da validação no contexto. */
class AiPersonalDataTest extends TestCase
{
    use RefreshDatabase;

    private const SETTINGS = '/api/v1/admin/settings/ai-agent';

    private const BASE = '/api/v1/definitions/solicitacao_de_compra/versions/1';

    private const CPF = '529.982.247-25';

    private const CNPJ = '11.222.333/0001-81';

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

    /** @param array<string,mixed> $extra */
    private function enable(array $extra = []): void
    {
        $body = $extra + ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-1'];
        $this->as('admin')->putJson(self::SETTINGS, $body)->assertOk();
        $this->as('admin')->postJson(self::SETTINGS.'/test')->assertOk();
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => true] + array_diff_key($body, ['apiKey' => 1]))->assertOk();
        $this->as('designer')->postJson('/api/v1/me/ai-agent/consent')->assertNoContent();
    }

    /** @param array<string,mixed> $body */
    private function askFor(array $body)
    {
        return $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', $body);
    }

    /** @return array<string,mixed> */
    private function runJob(string $id): array
    {
        app(AiAgentService::class)->process($id);

        return $this->as('designer')->getJson(self::BASE.'/ai-agent/conversations/'.$id)->assertOk()->json();
    }

    /** @return list<array{type:string,count:int}> */
    private function scan(string $text): array
    {
        return PersonalDataDetector::scan($text);
    }

    // ------------------------------------------------------------ detector

    public function test_a_valid_cpf_is_found_with_or_without_mask_and_counted(): void
    {
        $this->assertSame([['type' => 'cpf', 'count' => 1]], $this->scan('O CPF é '.self::CPF.' do solicitante'));
        $this->assertSame([['type' => 'cpf', 'count' => 1]], $this->scan('cpf 52998224725 ok'));
        $this->assertSame([['type' => 'cpf', 'count' => 2]], $this->scan('52998224725 e 111.444.777-35'));
    }

    public function test_invalid_cpf_and_repeated_sequences_are_not_flagged(): void
    {
        $this->assertSame([], $this->scan('cpf 123.456.789-00'));
        $this->assertSame([], $this->scan('111.111.111-11'));
        $this->assertSame([], $this->scan('00000000000'));
        $this->assertSame([], $this->scan('protocolo 12345678901 aberto'), 'número de 11 dígitos que não é CPF nem celular');
    }

    public function test_cnpj_needs_valid_check_digits(): void
    {
        $this->assertSame([['type' => 'cnpj', 'count' => 1]], $this->scan('fornecedor '.self::CNPJ));
        $this->assertSame([['type' => 'cnpj', 'count' => 1]], $this->scan('11222333000181'));
        $this->assertSame([], $this->scan('11.222.333/0001-82'));
        $this->assertSame([], $this->scan('11111111111111'));
    }

    public function test_emails_are_found(): void
    {
        $this->assertSame([['type' => 'email', 'count' => 1]], $this->scan('fale com maria.silva+rh@empresa.com.br hoje'));
        $this->assertSame([['type' => 'email', 'count' => 2]], $this->scan('a@b.com e c.d@e.org'));
        $this->assertSame([], $this->scan('o campo e-mail do contato e a arroba @ sozinha'));
    }

    public function test_brazilian_phones_are_found_in_the_three_usual_formats(): void
    {
        foreach (['(11) 98888-7777', '11988887777', '+55 11 98888-7777', '11 98888 7777', '(11)988887777'] as $phone) {
            $this->assertSame([['type' => 'phone', 'count' => 1]], $this->scan('ligar para '.$phone.' amanhã'), $phone);
        }
        $this->assertSame([['type' => 'phone', 'count' => 1]], $this->scan('fixo (11) 3333-4444'));
        $this->assertSame([['type' => 'phone', 'count' => 1]], $this->scan('fixo 11 3333-4444'));
    }

    public function test_short_numbers_dates_and_plain_text_are_not_flagged(): void
    {
        foreach (['Prazo de 10/12/2026 às 08:30', 'Valor de 5000 reais em 2026-12-10', 'Etapa 3 de 7, versão 12', 'pedido 1133334444', 'Aprovação do gestor quando o valor passar de 5.000,00', ''] as $text) {
            $this->assertSame([], $this->scan($text), $text);
        }
    }

    public function test_a_valid_cpf_is_never_also_counted_as_a_phone_and_the_types_come_in_a_fixed_order(): void
    {
        $text = 'fone (11) 98888-7777, e-mail a@b.com, cnpj '.self::CNPJ.' e cpf '.self::CPF.' e 52998224725';
        $this->assertSame([['type' => 'cpf', 'count' => 2], ['type' => 'cnpj', 'count' => 1], ['type' => 'email', 'count' => 1], ['type' => 'phone', 'count' => 1]], $this->scan($text));
        $this->assertTrue(PersonalDataDetector::validCpf(self::CPF));
        $this->assertTrue(PersonalDataDetector::validCnpj(self::CNPJ));
        $this->assertFalse(PersonalDataDetector::validCpf('11988887777'));
    }

    // ------------------------------------------------------------ pedido

    public function test_a_request_with_personal_data_gets_409_with_only_types_and_counts_and_creates_nothing(): void
    {
        $this->enable(['requestsPerUserPerDay' => 5]);
        $response = $this->askFor(['prompt' => 'Peça o CPF '.self::CPF.' e o e-mail ana@empresa.com do solicitante'])->assertStatus(409)
            ->assertJsonPath('code', 'ai_prompt_personal_data')->assertJsonPath('types', [['type' => 'cpf', 'count' => 1], ['type' => 'email', 'count' => 1]]);
        $this->assertSame(0, AiConversation::count(), 'sem conversa');
        $this->as('designer')->getJson(self::BASE.'/ai-agent/availability')->assertJsonPath('usedToday', 0)->assertJsonPath('remainingToday', 5);
        $json = (string) $response->getContent();
        foreach (['529', '982', '247', 'ana@empresa'] as $value) {
            $this->assertStringNotContainsString($value, $json, 'o valor detectado nunca volta');
        }
        $this->assertSame(0, AuditEvent::where('action', 'ai.requested')->count());
    }

    public function test_confirming_proceeds_as_written_and_audits_only_types_and_counts(): void
    {
        $this->enable();
        $created = $this->askFor(['prompt' => 'Peça o CPF '.self::CPF.' do solicitante', 'confirmPersonalData' => true])->assertStatus(202);
        $row = AiConversation::findOrFail($created->json('id'));
        $this->assertSame('Peça o CPF '.self::CPF.' do solicitante', $row->prompt, 'vai como foi escrito');
        $event = AuditEvent::where('action', 'ai.requested')->latest('occurred_at')->firstOrFail();
        $this->assertTrue($event->data['personalDataConfirmed']);
        $this->assertSame([['type' => 'cpf', 'count' => 1]], $event->data['personalDataTypes']);
        $audit = (string) json_encode($event->data);
        foreach (['529', '982.247', '52998224725'] as $value) {
            $this->assertStringNotContainsString($value, $audit);
        }

        // sem dado pessoal a auditoria não traz as chaves
        $this->askFor(['prompt' => 'Sem dado pessoal'])->assertStatus(202);
        $clean = AuditEvent::where('action', 'ai.requested')->latest('occurred_at')->firstOrFail();
        $this->assertArrayNotHasKey('personalDataConfirmed', $clean->data);
        $this->assertArrayNotHasKey('personalDataTypes', $clean->data);
    }

    public function test_the_environment_switch_blocks_even_when_the_person_confirms(): void
    {
        $this->enable();
        config(['bpm.ai.block_personal_data' => true]);
        $r = $this->askFor(['prompt' => 'Telefone (11) 98888-7777', 'confirmPersonalData' => true])->assertStatus(422)->assertJsonPath('code', 'ai_prompt_personal_data_blocked');
        $r->assertJsonPath('types', [['type' => 'phone', 'count' => 1]]);
        $this->assertStringNotContainsString('98888', (string) $r->getContent());
        $this->assertSame(0, AiConversation::count());
        $this->askFor(['prompt' => 'Sem dado pessoal'])->assertStatus(202);
    }

    public function test_adjustment_and_regenerate_go_through_the_same_check(): void
    {
        $this->enable();
        $first = $this->askFor(['prompt' => '#mock:proposal Primeiro pedido'])->assertStatus(202)->json('id');
        $this->runJob($first);
        $this->askFor(['prompt' => 'Ajuste com '.self::CPF, 'adjustmentToConversationId' => $first])->assertStatus(409)->assertJsonPath('code', 'ai_prompt_personal_data');
        $this->askFor(['prompt' => 'Gere de novo com '.self::CNPJ, 'regenerateConversationId' => $first])->assertStatus(409)->assertJsonPath('types.0.type', 'cnpj');
        $this->askFor(['prompt' => 'Ajuste com '.self::CPF, 'adjustmentToConversationId' => $first, 'confirmPersonalData' => true])->assertStatus(202);
    }

    public function test_the_order_of_checks_is_consent_then_size_then_personal_data_then_the_daily_limit(): void
    {
        $this->enable(['requestsPerUserPerDay' => 1, 'maxPromptCharacters' => 100]);
        $withCpf = 'Peça o CPF '.self::CPF;

        // consumiu o único pedido do dia
        $this->askFor(['prompt' => '#mock:text_only um'])->assertStatus(202);
        app(AiAgentService::class)->process(AiConversation::firstOrFail()->id);
        $this->askFor(['prompt' => 'Sem dado pessoal'])->assertStatus(429)->assertJsonPath('code', 'ai_daily_limit');

        // dado pessoal vem antes do limite do dia
        $this->askFor(['prompt' => $withCpf])->assertStatus(409)->assertJsonPath('code', 'ai_prompt_personal_data');
        $this->askFor(['prompt' => $withCpf, 'confirmPersonalData' => true])->assertStatus(429)->assertJsonPath('code', 'ai_daily_limit');

        // tamanho vem antes do dado pessoal
        $this->askFor(['prompt' => str_repeat('a', 101).' '.self::CPF])->assertStatus(422)->assertJsonValidationErrors('prompt');

        // ciência vem antes de tudo isso
        \DB::table('ai_consent')->delete();
        $this->askFor(['prompt' => $withCpf])->assertStatus(409)->assertJsonPath('code', 'ai_consent_required');
    }

    public function test_a_request_without_confirmation_makes_no_provider_call_and_a_confirmed_one_sends_what_was_written(): void
    {
        config(['bpm.ai.real_providers' => true, 'bpm.integrations.allowed_hosts' => ['llm.test']]);
        Http::fake(['https://api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => '{"text":"ok","operations":[]}']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]])]);
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => false, 'provider' => 'anthropic', 'model' => 'claude-x', 'apiKey' => 'sk-ant-CHAVE'])->assertOk();
        $this->as('admin')->postJson(self::SETTINGS.'/test')->assertOk();
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => true, 'provider' => 'anthropic', 'model' => 'claude-x'])->assertOk();
        $this->as('designer')->postJson('/api/v1/me/ai-agent/consent')->assertNoContent();
        Http::fake(['https://api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => '{"text":"ok","operations":[]}']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]])]); // zera o histórico do teste de conexão

        $this->askFor(['prompt' => 'Peça o CPF '.self::CPF])->assertStatus(409);
        Http::assertNothingSent();

        $id = $this->askFor(['prompt' => 'Peça o CPF '.self::CPF, 'confirmPersonalData' => true])->assertStatus(202)->json('id');
        $this->runJob($id);
        Http::assertSent(fn ($request) => str_contains($request->body(), self::CPF) && str_contains($request->body(), '\"validation\":{\"valid\":'));
    }

    // ------------------------------------------------------------ validação no contexto

    public function test_the_context_carries_the_validator_result_with_only_four_properties_per_problem(): void
    {
        $context = app(AiContextBuilder::class)->build($this->version());
        $validation = $context['validation'];
        $this->assertFalse($validation['valid'], 'o esqueleto recém-criado ainda tem pendências');
        $this->assertNotEmpty($validation['problems']);
        foreach ($validation['problems'] as $p) {
            $this->assertSame(['severity', 'code', 'message', 'stageKey'], array_keys($p));
            $this->assertContains($p['severity'], ['error', 'warning', 'info']);
        }
        $this->assertArrayNotHasKey('truncated', $validation);
        $this->assertArrayNotHasKey('total', $validation);
    }

    public function test_problems_are_cut_at_30_with_errors_first_and_the_total_reported(): void
    {
        $service = app(StageService::class);
        foreach (range(1, 18) as $n) {
            $service->add($this->version(), 'user_task', 'etapa_1', 'Tarefa '.$n, $this->dev('designer'));
        }
        $validation = app(AiContextBuilder::class)->build($this->version())['validation'];
        $this->assertCount(30, $validation['problems']);
        $this->assertTrue($validation['truncated']);
        $this->assertGreaterThan(30, $validation['total']);
        $rank = ['error' => 0, 'warning' => 1, 'info' => 2];
        $order = array_map(fn ($p) => $rank[$p['severity']], $validation['problems']);
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order, 'erros, depois avisos, depois informações');
        $this->assertSame(0, $order[0]);
    }

    public function test_the_mock_explains_the_first_problem_of_the_real_validator(): void
    {
        $this->enable();
        $id = $this->askFor(['prompt' => '#mock:explain Por que a validação acusa isso?'])->assertStatus(202)->json('id');
        $c = $this->runJob($id);
        $this->assertSame('text_only', $c['status']);
        $first = app(AiContextBuilder::class)->build($this->version())['validation']['problems'][0];
        $this->assertStringContainsString(AiAgentService::typographic($first['message']), $c['responseText']);
        $this->assertNull($c['proposal']);
    }
}
