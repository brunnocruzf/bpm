<?php

namespace Tests\Feature;

use App\Ai\AiAgentService;
use App\Models\AiConversation;
use App\Models\AppSetting;
use App\Models\AppSettingRevision;
use App\Models\AuditEvent;
use App\Settings\SettingsRepository;
use App\Settings\Types\AiAgentSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Agente de BPMN (ADR-0030, B03): provedor reserva. */
class AiFallbackTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/definitions/solicitacao_de_compra/versions/1';

    private const SETTINGS = '/api/v1/admin/settings/ai-agent';

    /** Como o principal (Anthropic) e a reserva (compatível com OpenAI) respondem às chamadas de conversa: ok, 500, 429, 401 ou timeout. */
    private string $primary = 'ok';

    private string $reserve = 'ok';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $res = $this->as('designer')->postJson('/api/v1/flows', ['name' => 'Solicitação de compra', 'category' => 'Compras'])->assertCreated();
        $this->takeEdit($res->json('flow.key'), 1);
    }

    private function fakeProviders(): void
    {
        Http::fake(function (Request $request) {
            $isPing = str_contains($request->body(), 'ping');
            $mode = str_contains($request->url(), 'api.anthropic.com') ? $this->primary : $this->reserve;
            if (! $isPing) {
                if ($mode === 'timeout') {
                    throw new ConnectionException('cURL error 28: Operation timed out');
                }
                if (in_array($mode, ['500', '429', '401'], true)) {
                    return Http::response([], (int) $mode);
                }
            }
            if (str_contains($request->url(), 'api.anthropic.com')) {
                return Http::response(['content' => [['type' => 'text', 'text' => '{"text":"Resposta do principal.","operations":[]}']], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]]);
            }

            return Http::response(['choices' => [['message' => ['content' => '{"text":"Resposta da reserva.","operations":[]}']]], 'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 8]]);
        });
    }

    /** Principal e reserva simulados, os dois testados e ligados. */
    private function mockPair(): void
    {
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-1', 'fallback' => ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-reserva']])->assertOk();
        $this->as('admin')->postJson(self::SETTINGS.'/test')->assertOk()->assertJsonPath('ok', true);
        $this->as('admin')->postJson(self::SETTINGS.'/test', ['target' => 'fallback'])->assertOk()->assertJsonPath('ok', true);
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => true, 'provider' => 'mock', 'model' => 'mock-1', 'fallback' => ['enabled' => true]])->assertOk()
            ->assertJsonPath('enabled', true)->assertJsonPath('fallback.enabled', true);
        $this->as('designer')->postJson('/api/v1/me/ai-agent/consent')->assertNoContent();
    }

    /** Principal Anthropic e reserva compatível com OpenAI, ambos testados (com o fake de rede) e ligados. */
    private function realPair(bool $fallbackOn = true): void
    {
        config(['bpm.ai.real_providers' => true, 'bpm.integrations.allowed_hosts' => ['llm.test']]);
        $this->fakeProviders();
        $fallback = ['enabled' => false, 'provider' => 'openai_compatible', 'baseUrl' => 'https://llm.test/v1', 'model' => 'modelo-reserva', 'apiKey' => 'sk-RESERVA-SECRETA'];
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => false, 'provider' => 'anthropic', 'model' => 'modelo-principal', 'apiKey' => 'sk-PRINCIPAL-SECRETA', 'fallback' => $fallback])->assertOk();
        $this->as('admin')->postJson(self::SETTINGS.'/test')->assertOk()->assertJsonPath('ok', true);
        $this->as('admin')->postJson(self::SETTINGS.'/test', ['target' => 'fallback'])->assertOk()->assertJsonPath('ok', true);
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => true, 'provider' => 'anthropic', 'model' => 'modelo-principal', 'fallback' => ['enabled' => $fallbackOn]])->assertOk();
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

    /** Altera o valor gravado sem passar pela validação (simula estado antigo ou adulterado). */
    private function patchStored(callable $change): void
    {
        $setting = AppSetting::where('key', AiAgentSettings::KEY)->firstOrFail();
        $setting->update(['value' => $change((array) $setting->value)]);
        app(SettingsRepository::class)->forget(app(AiAgentSettings::class));
    }

    private function fallbackEvents(): int
    {
        return AuditEvent::where('action', 'ai.fallback_used')->count();
    }

    public function test_the_fallback_starts_off_and_never_returns_its_key(): void
    {
        $get = $this->as('admin')->getJson(self::SETTINGS)->assertOk();
        $this->assertSame(['enabled' => false, 'secretConfigured' => false, 'lastConnectionTest' => null], array_intersect_key($get->json('fallback'), array_flip(['enabled', 'secretConfigured', 'lastConnectionTest'])));

        $this->realPair(false);
        $json = (string) $this->as('admin')->getJson(self::SETTINGS)->assertOk()->assertJsonPath('fallback.secretConfigured', true)->assertJsonPath('fallback.enabled', false)->getContent();
        $this->assertStringNotContainsString('RESERVA-SECRETA', $json);
        $this->assertStringNotContainsString('PRINCIPAL-SECRETA', $json);
    }

    public function test_enabling_the_fallback_needs_its_own_successful_test_and_changes_invalidate_it(): void
    {
        $base = ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-1'];
        $refused = $this->as('admin')->putJson(self::SETTINGS, $base + ['fallback' => ['enabled' => true, 'provider' => 'mock', 'model' => 'mock-reserva']])->assertStatus(422);
        $this->assertStringContainsString('Teste a conexão da reserva', $refused->json('errors')['fallback.enabled'][0]);
        $this->as('admin')->putJson(self::SETTINGS, $base + ['fallback' => ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-reserva']])->assertOk();
        $this->as('admin')->postJson(self::SETTINGS.'/test', ['target' => 'fallback'])->assertOk()->assertJsonPath('provider', 'mock')->assertJsonPath('model', 'mock-reserva');

        $get = $this->as('admin')->getJson(self::SETTINGS)->assertJsonPath('fallback.lastConnectionTest.ok', true)->assertJsonPath('fallback.lastConnectionTest.current', true);
        $this->assertNull($get->json('lastConnectionTest'), 'o teste da reserva não vira o teste do principal');

        // o teste da reserva vale só para a reserva: mudar o modelo dela o invalida
        $this->as('admin')->putJson(self::SETTINGS, $base + ['fallback' => ['model' => 'mock-reserva-2']])->assertOk()->assertJsonPath('fallback.lastConnectionTest.current', false);
        $this->as('admin')->putJson(self::SETTINGS, $base + ['fallback' => ['enabled' => true]])->assertStatus(422);

        $this->as('admin')->postJson(self::SETTINGS.'/test', ['target' => 'fallback'])->assertOk();
        $this->as('admin')->putJson(self::SETTINGS, $base + ['fallback' => ['enabled' => true]])->assertOk()->assertJsonPath('fallback.enabled', true);
        // sem a chave "fallback" no pedido, nada da reserva muda
        $this->as('admin')->putJson(self::SETTINGS, $base)->assertOk()->assertJsonPath('fallback.enabled', true)->assertJsonPath('fallback.model', 'mock-reserva-2');
    }

    public function test_a_new_key_for_the_fallback_invalidates_its_test_and_keeps_the_primary_key(): void
    {
        $this->realPair(false);
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => true, 'provider' => 'anthropic', 'model' => 'modelo-principal', 'fallback' => ['apiKey' => 'sk-RESERVA-NOVA']])->assertOk()
            ->assertJsonPath('fallback.lastConnectionTest.current', false)->assertJsonPath('lastConnectionTest.current', true)->assertJsonPath('enabled', true);
    }

    public function test_the_fallback_validates_like_the_primary_and_the_test_target_is_checked(): void
    {
        $base = ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-1'];
        $this->as('admin')->putJson(self::SETTINGS, $base + ['fallback' => ['provider' => 'openai_compatible', 'model' => 'x', 'baseUrl' => 'nao-e-url']])->assertUnprocessable()->assertJsonStructure(['errors' => ['fallback.baseUrl']]);
        $this->as('admin')->putJson(self::SETTINGS, $base + ['fallback' => ['provider' => 'desconhecido']])->assertUnprocessable()->assertJsonStructure(['errors' => ['fallback.provider']]);
        $this->as('admin')->putJson(self::SETTINGS, $base + ['fallback' => 'ligada'])->assertUnprocessable()->assertJsonStructure(['errors' => ['fallback']]);
        $this->as('admin')->putJson(self::SETTINGS, $base + ['fallback' => ['enabled' => 'sim']])->assertUnprocessable();
        $this->as('admin')->postJson(self::SETTINGS.'/test', ['target' => 'terceiro'])->assertUnprocessable()->assertJsonStructure(['errors' => ['target']]);
        // reserva real sem chave não liga
        config(['bpm.ai.real_providers' => true]);
        $this->as('admin')->putJson(self::SETTINGS, $base + ['fallback' => ['enabled' => true, 'provider' => 'anthropic', 'model' => 'm']])->assertUnprocessable();
    }

    public function test_real_providers_stay_blocked_for_the_fallback_test_too(): void
    {
        Http::fake();
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-1', 'fallback' => ['provider' => 'anthropic', 'model' => 'claude-x', 'apiKey' => 'k']])->assertOk();
        $this->as('admin')->postJson(self::SETTINGS.'/test', ['target' => 'fallback'])->assertStatus(409)->assertJsonPath('code', 'ai_provider_not_approved');
        Http::assertNothingSent();
    }

    public function test_the_simulated_primary_down_is_answered_by_the_fallback_and_shown_as_such(): void
    {
        $this->mockPair();
        $c = $this->ask('#mock:primary_down Inclua uma revisão do gestor');
        $this->assertSame('proposal', $c['status']);
        $this->assertTrue($c['usedFallback']);
        $row = $this->row($c['id']);
        $this->assertSame(['mock', 'mock', 2, true], [$row->provider, $row->model, $row->attempts, $row->used_fallback]);
        $this->assertNotNull($row->counted_at, 'a resposta da reserva conta para o limite do dia');

        $event = AuditEvent::where('action', 'ai.fallback_used')->firstOrFail();
        $this->assertSame(['primaryProvider' => 'mock', 'primaryCode' => 'provider_error', 'fallbackProvider' => 'mock'], array_intersect_key($event->data, array_flip(['primaryProvider', 'primaryCode', 'fallbackProvider'])));
        $this->assertStringNotContainsString('revisão do gestor', mb_strtolower(json_encode($event->data, JSON_UNESCAPED_UNICODE)));

        // sem o marcador, o principal responde e nada de reserva
        $ok = $this->ask('Inclua uma revisão do gestor');
        $this->assertFalse($ok['usedFallback']);
        $this->assertSame([1, false], [$this->row($ok['id'])->attempts, $this->row($ok['id'])->used_fallback]);
        $this->assertSame(1, $this->fallbackEvents());
    }

    public function test_when_both_fail_the_last_failure_wins_with_two_attempts(): void
    {
        $this->mockPair();
        $c = $this->ask('#mock:both_down');
        $this->assertSame('provider_unavailable', $c['status']);
        $this->assertFalse($c['usedFallback']);
        $row = $this->row($c['id']);
        $this->assertSame([2, false, null], [$row->attempts, $row->used_fallback, $row->counted_at]);
        $this->assertSame(0, $this->fallbackEvents());
    }

    public function test_the_fallback_answers_for_provider_error_timeout_and_throttled(): void
    {
        $this->realPair();
        foreach (['500' => 'provider_error', 'timeout' => 'timeout', '429' => 'throttled'] as $mode => $code) {
            $this->primary = $mode;
            $c = $this->ask('Pedido '.$code);
            $this->assertSame('text_only', $c['status'], $code);
            $this->assertTrue($c['usedFallback'], $code);
            $row = $this->row($c['id']);
            $this->assertSame(['openai_compatible', 'modelo-reserva', 2, 20, 8], [$row->provider, $row->model, $row->attempts, $row->input_tokens, $row->output_tokens], $code);
            $event = AuditEvent::where('action', 'ai.fallback_used')->where('entity_id', $c['id'])->firstOrFail();
            $this->assertSame(['anthropic', $code, 'openai_compatible'], [$event->data['primaryProvider'], $event->data['primaryCode'], $event->data['fallbackProvider']]);
        }
        $this->assertSame(3, $this->fallbackEvents());
    }

    public function test_the_fallback_is_not_used_for_invalid_credentials_or_blocked_targets(): void
    {
        $this->realPair();
        $this->primary = '401';
        $c = $this->ask('Pedido com chave inválida');
        $this->assertSame(['provider_unavailable', 'credential_invalid', false, 1], [$c['status'], $c['errorCode'], $c['usedFallback'], $this->row($c['id'])->attempts]);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'llm.test') && str_contains($r->body(), 'Pedido com chave'));

        // principal compatível com OpenAI apontando para um destino que a política bloqueia
        $this->patchStored(fn (array $v) => [...$v, 'provider' => 'openai_compatible', 'baseUrl' => 'https://localhost/v1']);
        $c = $this->ask('Pedido com destino bloqueado');
        $this->assertSame(['provider_unavailable', 'target_blocked', false, 1], [$c['status'], $c['errorCode'], $c['usedFallback'], $this->row($c['id'])->attempts]);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'llm.test') && str_contains($r->body(), 'Pedido com destino'));
        $this->assertSame(0, $this->fallbackEvents());
    }

    public function test_the_fallback_is_not_used_when_off_without_a_current_test_or_unapproved(): void
    {
        $this->realPair(false);
        $this->primary = '500';
        $c = $this->ask('Pedido com reserva desligada');
        $this->assertSame(['provider_unavailable', 1], [$c['status'], $this->row($c['id'])->attempts]);

        // ligada e testada: entra
        $this->patchStored(fn (array $v) => [...$v, 'fallback' => [...$v['fallback'], 'enabled' => true]]);
        $this->assertTrue($this->ask('Pedido com reserva ligada e testada')['usedFallback']);

        // o teste dela deixou de valer (modelo mudou por fora da validação)
        $this->patchStored(fn (array $v) => [...$v, 'fallback' => [...$v['fallback'], 'model' => 'outro-modelo']]);
        $c = $this->ask('Pedido com teste vencido');
        $this->assertSame(['provider_unavailable', false, 1], [$c['status'], $c['usedFallback'], $this->row($c['id'])->attempts]);

        // trava de provedores reais fechada (principal simulado fora do ar): a reserva real nunca é chamada
        $this->patchStored(fn (array $v) => [...$v, 'provider' => 'mock', 'model' => 'mock-1', 'fallback' => [...$v['fallback'], 'model' => 'modelo-reserva']]);
        config(['bpm.ai.real_providers' => false]);
        $c = $this->ask('#mock:primary_down Pedido com trava fechada');
        $this->assertSame(['provider_unavailable', false], [$c['status'], $c['usedFallback']]);
        $this->assertCount(0, Http::recorded(fn (Request $r) => str_contains($r->url(), 'llm.test') && str_contains($r->body(), 'trava fechada')));
    }

    public function test_only_one_attempt_is_made_on_the_fallback(): void
    {
        $this->realPair();
        $this->primary = '500';
        $this->reserve = '500';
        $c = $this->ask('Pedido com as duas fora');
        $this->assertSame(['provider_unavailable', 2, false], [$c['status'], $this->row($c['id'])->attempts, $c['usedFallback']]);
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), 'api.anthropic.com') && str_contains($r->body(), 'Pedido com as duas fora')));
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), 'llm.test') && str_contains($r->body(), 'Pedido com as duas fora')));
        $this->assertSame(0, $this->fallbackEvents());
    }

    public function test_the_fallback_key_never_reaches_responses_audit_or_history(): void
    {
        $this->realPair();
        $this->primary = '500';
        $this->ask('Pedido para a reserva');
        $every = (string) json_encode([AuditEvent::all()->toArray(), AppSettingRevision::all()->toArray(), AiConversation::all()->toArray(), $this->as('admin')->getJson(self::SETTINGS)->json()]);
        $this->assertStringNotContainsString('RESERVA-SECRETA', $every);
        $this->assertStringNotContainsString('PRINCIPAL-SECRETA', $every);
        // a chave só viaja no cabeçalho da chamada à reserva, nunca no corpo nem na URL
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'llm.test') && $r->hasHeader('Authorization', 'Bearer sk-RESERVA-SECRETA') && ! str_contains($r->body(), 'SECRETA') && ! str_contains($r->url(), 'SECRETA'));
    }

    public function test_the_demo_instance_keeps_the_fallback_unavailable(): void
    {
        $this->mockPair();
        config(['bpm.organization.key' => 'demo', 'bpm.auth.driver' => 'dev']);
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-1', 'fallback' => ['enabled' => false]])->assertStatus(409);
        $this->as('admin')->postJson(self::SETTINGS.'/test', ['target' => 'fallback'])->assertStatus(409);
        // ADR-0032 (emenda): a demonstração roda o agente, só com o provedor de teste e sem reserva. A porta aceita
        // a conversa; com a reserva desligada, o principal simulado fora do ar vira falha da conversa, sem reserva.
        $c = $this->ask('#mock:primary_down oi');
        $this->assertSame(['provider_unavailable', false], [$c['status'], $c['usedFallback']]);
        $this->assertSame(0, $this->fallbackEvents());
    }
}
