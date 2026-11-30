<?php

namespace Tests\Feature;

use App\Ai\AiAgentService;
use App\Ai\AiContextBuilder;
use App\Ai\AiProposalRejected;
use App\Ai\AiProposalValidator;
use App\Flow\History\DraftSnapshot;
use App\Forms\FormioBuilder;
use App\Jobs\ProcessAiConversation;
use App\Models\AiConversation;
use App\Models\AppSettingRevision;
use App\Models\AuditEvent;
use App\Models\DefinitionVersionEvent;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Agente de BPMN (ADR-0030): configuração, teste, conversa com o driver MOCK, aplicar em um evento e desfazer. */
class AiAgentTest extends TestCase
{
    use RefreshDatabase;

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

    /** Liga o agente com o provedor de teste: salva, testa e liga, como a tela faz. */
    private function enable(array $extra = []): void
    {
        $body = ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-1'] + $extra;
        $this->as('admin')->putJson('/api/v1/admin/settings/ai-agent', $body)->assertOk();
        $this->as('admin')->postJson('/api/v1/admin/settings/ai-agent/test')->assertOk()->assertJsonPath('ok', true);
        $this->as('admin')->putJson('/api/v1/admin/settings/ai-agent', ['enabled' => true] + $body)->assertOk()->assertJsonPath('enabled', true);
        $this->as('designer')->postJson('/api/v1/me/ai-agent/consent')->assertNoContent();
    }

    /** Cria o pedido e roda o trabalho da fila (nos testes a fila é nula). */
    private function ask(string $prompt, array $extra = []): array
    {
        $created = $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => $prompt] + $extra)->assertStatus(202);
        $this->assertSame('preparing', $created->json('status'));
        app(AiAgentService::class)->process($created->json('id'));

        return $this->as('designer')->getJson(self::BASE.'/ai-agent/conversations/'.$created->json('id'))->assertOk()->json();
    }

    public function test_configuration_starts_off_and_never_returns_the_key(): void
    {
        $this->as('designer')->getJson('/api/v1/admin/settings/ai-agent')->assertForbidden();
        $get = $this->as('admin')->getJson('/api/v1/admin/settings/ai-agent')->assertOk();
        $get->assertJsonPath('enabled', false)->assertJsonPath('demo', false)->assertJsonPath('requestsPerUserPerDay', 30)->assertJsonPath('maxPromptCharacters', 2000)
            ->assertJsonPath('retentionDays', 30)->assertJsonPath('secret.configured', false)->assertJsonPath('lastConnectionTest', null);

        $res = $this->as('admin')->putJson('/api/v1/admin/settings/ai-agent', ['enabled' => false, 'provider' => 'anthropic', 'model' => 'claude-x', 'apiKey' => 'sk-ant-SEGREDO-123'])->assertOk();
        $res->assertJsonPath('secret.configured', true)->assertJsonPath('secret.updatedByName', $this->dev('admin')->name);
        $this->assertStringNotContainsString('SEGREDO', $res->getContent());
        $this->assertStringNotContainsString('SEGREDO', $this->as('admin')->getJson('/api/v1/admin/settings/ai-agent')->getContent());
        foreach (AuditEvent::all() as $event) {
            $this->assertStringNotContainsString('SEGREDO', json_encode($event->toArray()));
        }
        $this->assertStringNotContainsString('SEGREDO', json_encode(AppSettingRevision::all()->toArray()));
    }

    public function test_enabling_requires_a_successful_test_of_the_saved_values_and_changes_invalidate_it(): void
    {
        $body = ['enabled' => true, 'provider' => 'mock', 'model' => 'mock-1'];
        $this->as('admin')->putJson('/api/v1/admin/settings/ai-agent', $body)->assertStatus(422)->assertJsonPath('errors.enabled.0', fn ($m) => str_contains($m, 'Teste a conexão'));
        $this->as('admin')->postJson('/api/v1/admin/settings/ai-agent/test')->assertStatus(409)->assertJsonPath('code', 'ai_not_saved');

        $this->enable();
        $get = $this->as('admin')->getJson('/api/v1/admin/settings/ai-agent')->assertJsonPath('lastConnectionTest.ok', true)->assertJsonPath('lastConnectionTest.current', true);
        $this->assertSame('mock', $get->json('lastConnectionTest.provider'));

        // mudar o modelo invalida o teste; ligar de novo exige testar outra vez
        $this->as('admin')->putJson('/api/v1/admin/settings/ai-agent', ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-2'])->assertOk()->assertJsonPath('lastConnectionTest.current', false);
        $this->as('admin')->putJson('/api/v1/admin/settings/ai-agent', ['enabled' => true, 'provider' => 'mock', 'model' => 'mock-2'])->assertStatus(422);
    }

    public function test_real_providers_stay_blocked_without_approval_and_make_no_external_call(): void
    {
        Http::fake();
        $this->as('admin')->putJson('/api/v1/admin/settings/ai-agent', ['enabled' => false, 'provider' => 'anthropic', 'model' => 'claude-x', 'apiKey' => 'k'])->assertOk();
        $this->as('admin')->postJson('/api/v1/admin/settings/ai-agent/test')->assertStatus(409)->assertJsonPath('code', 'ai_provider_not_approved');
        Http::assertNothingSent();
    }

    public function test_demo_instance_is_always_unavailable(): void
    {
        $this->enable();
        config(['bpm.organization.key' => 'demo', 'bpm.auth.driver' => 'dev']);
        $this->as('admin')->getJson('/api/v1/admin/settings/ai-agent')->assertJsonPath('demo', true);
        $this->as('admin')->putJson('/api/v1/admin/settings/ai-agent', ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-1'])->assertStatus(409);
        $this->as('admin')->postJson('/api/v1/admin/settings/ai-agent/test')->assertStatus(409);
        $this->as('designer')->getJson(self::BASE.'/ai-agent/availability')->assertJsonPath('available', false)->assertJsonPath('reason', 'demo_unavailable');
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => 'oi'])->assertStatus(409);
    }

    public function test_availability_reflects_the_server_decision(): void
    {
        $this->as('designer')->getJson(self::BASE.'/ai-agent/availability')->assertOk()->assertJsonPath('available', false)->assertJsonPath('reason', 'organization_disabled');
        $this->enable(['requestsPerUserPerDay' => 2, 'maxPromptCharacters' => 50]);
        $a = $this->as('designer')->getJson(self::BASE.'/ai-agent/availability')->assertOk();
        $a->assertJsonPath('available', true)->assertJsonPath('reason', 'available')->assertJsonPath('provider', 'mock')->assertJsonPath('maxPromptCharacters', 50)
            ->assertJsonPath('dailyLimit', 2)->assertJsonPath('remainingToday', 2)->assertJsonPath('consentRequired', false);
        $this->as('cq')->getJson(self::BASE.'/ai-agent/availability')->assertForbidden();
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => str_repeat('a', 51)])->assertStatus(422);

        // edição exclusiva de outra pessoa
        $this->takeEdit('solicitacao_de_compra', 1, 'admin', 'aba-admin-00001', handOver: true);
        $this->as('designer')->getJson(self::BASE.'/ai-agent/availability')->assertJsonPath('reason', 'edit_locked');
    }

    public function test_first_use_needs_consent(): void
    {
        $this->enable();
        DB::table('ai_consent')->delete();
        $this->as('designer')->getJson('/api/v1/me/ai-agent/consent')->assertJsonPath('accepted', false);
        $this->as('designer')->getJson(self::BASE.'/ai-agent/availability')->assertJsonPath('consentRequired', true);
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => 'oi'])->assertStatus(409)->assertJsonPath('code', 'ai_consent_required');
        $this->as('designer')->postJson('/api/v1/me/ai-agent/consent')->assertNoContent();
        $this->as('designer')->getJson('/api/v1/me/ai-agent/consent')->assertJsonPath('accepted', true);
    }

    public function test_a_proposal_is_applied_as_one_history_event_and_one_undo_restores_the_draft(): void
    {
        $this->enable();
        $before = DraftSnapshot::take($this->version());
        $c = $this->ask('Inclua uma revisão do gestor');
        $this->assertSame('proposal', $c['status']);
        $stage = $c['proposal']['items'][0];
        $this->assertSame('stage', $stage['type']);
        $this->assertSame('new', $stage['change']);
        $this->assertSame('new:1', $stage['preview']['stageKey']);
        $this->assertSame(['Exige um grupo de contingência existente em "Quem executa".'], $stage['pending']);
        $this->assertSame([], $c['proposal']['items'][1]['pending']);
        $this->assertSame('form_field', $c['proposal']['items'][1]['type']);
        $this->assertArrayNotHasKey('op', $stage);
        $this->assertSame($before, DraftSnapshot::take($this->version()), 'propor não muda o rascunho');

        $events = DefinitionVersionEvent::where('definition_version_id', $this->version()->id)->count();
        $applied = $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations/'.$c['id'].'/apply', ['selectedItemIds' => ['i1', 'i2']])->assertOk();
        $applied->assertJsonPath('conversation.status', 'applied')->assertJsonPath('conversation.applied.itemIds', ['i1', 'i2'])->assertJsonPath('conversation.applied.skippedItemIds', ['i3']);
        $this->assertArrayHasKey('valid', $applied->json('validation'));
        $this->assertNotSame($before, DraftSnapshot::take($this->version()));
        $this->assertSame($events + 1, DefinitionVersionEvent::where('definition_version_id', $this->version()->id)->count(), 'um único evento do histórico');

        $event = DefinitionVersionEvent::where('kind', 'ai_applied')->firstOrFail();
        $this->assertSame('agent', $event->area);
        $this->assertSame('Agente: aplicou 2 mudanças propostas.', $event->summary);
        $this->assertSame($event->id, $applied->json('conversation.applied.historyEntryId'));

        // a lista do histórico traz o selo "via agente", o resumo e o que ficou de fora
        $item = collect($this->as('designer')->getJson(self::BASE.'/history')->assertOk()->json('items'))->firstWhere('id', $event->id);
        $this->assertSame('agent', $item['origin']);
        $this->assertSame(2, $item['agent']['itemCount']);
        $this->assertSame('Observação', $item['agent']['skippedItems'][0]['title']);
        $this->assertSame(3, $item['agent']['skippedItems'][0]['number']);
        $this->assertTrue($item['canUndo']);

        // um único Desfazer devolve exatamente o estado anterior
        $this->as('designer')->postJson(self::BASE.'/history/'.$event->id.'/undo')->assertOk();
        $this->assertSame($before, DraftSnapshot::take($this->version()));
        $this->as('designer')->getJson(self::BASE.'/ai-agent/conversations/'.$c['id'])->assertJsonPath('status', 'applied');
    }

    public function test_stale_proposal_blocks_apply_with_409_and_the_author(): void
    {
        $this->enable();
        $c = $this->ask('Inclua uma revisão do gestor');
        $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['name' => 'Recebimento'])->assertOk();

        $stale = $this->as('designer')->getJson(self::BASE.'/ai-agent/conversations/'.$c['id'])->assertOk();
        $stale->assertJsonPath('status', 'stale');
        $this->assertNotEmpty($stale->json('staleBy.name'));
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations/'.$c['id'].'/apply', ['selectedItemIds' => ['i1']])
            ->assertStatus(409)->assertJsonPath('code', 'ai_proposal_stale')->assertJsonStructure(['staleBy' => ['name', 'changedAt']]);

        // gerar de novo resolve
        $again = $this->ask('Inclua uma revisão do gestor', ['regenerateConversationId' => $c['id']]);
        $this->assertSame('proposal', $again['status']);
    }

    public function test_mock_markers_produce_each_state(): void
    {
        $this->enable();
        $this->assertSame('text_only', $this->ask('#mock:text_only')['status']);
        $this->assertSame('unsupported', $this->ask('#mock:unsupported')['status']);
        $invalid = $this->ask('#mock:invalid');
        $this->assertSame('invalid', $invalid['status']);
        $this->assertSame('invalid_proposal', $invalid['errorCode']);
        $this->assertNull($invalid['proposal']);
        $down = $this->ask('#mock:provider_unavailable');
        $this->assertSame('provider_unavailable', $down['status']);
        $this->assertSame('provider_error', $down['errorCode']);
        $this->assertSame('limit_reached', $this->ask('#mock:limit_reached')['status']);
        $this->assertSame('stale', $this->ask('#mock:stale')['status']);

        $created = $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => '#mock:preparing'])->assertStatus(202);
        app(AiAgentService::class)->process($created->json('id'));
        $this->as('designer')->getJson(self::BASE.'/ai-agent/conversations/'.$created->json('id'))->assertJsonPath('status', 'preparing');
        $this->as('designer')->deleteJson(self::BASE.'/ai-agent/conversations/'.$created->json('id'))->assertNoContent();
        $this->as('designer')->getJson(self::BASE.'/ai-agent/conversations/'.$created->json('id'))->assertJsonPath('status', 'cancelled');
    }

    public function test_provider_failures_do_not_consume_the_daily_limit_and_valid_answers_do(): void
    {
        $this->enable(['requestsPerUserPerDay' => 2]);
        $this->ask('#mock:provider_unavailable');
        $this->ask('#mock:limit_reached');
        $this->as('designer')->getJson(self::BASE.'/ai-agent/availability')->assertJsonPath('usedToday', 0);

        $this->ask('#mock:text_only');
        $this->ask('#mock:text_only');
        $this->as('designer')->getJson(self::BASE.'/ai-agent/availability')->assertJsonPath('usedToday', 2)->assertJsonPath('reason', 'daily_limit_reached');
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => 'mais um'])->assertStatus(429);
        $this->as('admin')->getJson('/api/v1/admin/settings/ai-agent/usage')->assertOk()->assertJson(['requests' => 2, 'people' => 1, 'maxPerPerson' => 2]);
    }

    public function test_an_invalid_proposal_is_refused_without_any_partial_change(): void
    {
        $this->enable();
        $before = DraftSnapshot::take($this->version());
        $c = $this->ask('#mock:invalid');
        $this->assertSame('invalid', $c['status']);
        $this->assertSame($before, DraftSnapshot::take($this->version()));
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations/'.$c['id'].'/apply', ['selectedItemIds' => ['i1']])->assertStatus(409)->assertJsonPath('code', 'ai_not_applicable');
        $this->assertSame($before, DraftSnapshot::take($this->version()));
    }

    public function test_apply_needs_explicit_selection_and_dependencies_and_the_edit_lock(): void
    {
        $this->enable();
        $c = $this->ask('Inclua uma revisão do gestor');
        $url = self::BASE.'/ai-agent/conversations/'.$c['id'].'/apply';
        $this->as('designer')->postJson($url, ['selectedItemIds' => []])->assertStatus(422);
        $this->as('designer')->postJson($url, ['selectedItemIds' => ['i9']])->assertStatus(422);
        $this->as('designer')->postJson($url, ['selectedItemIds' => ['i3']])->assertStatus(422); // só observação
        $this->as('designer')->postJson($url, ['selectedItemIds' => ['i2']])->assertStatus(422)->assertJsonPath('errors.selectedItemIds.0', fn ($m) => str_contains($m, 'depende'));
        $this->takeEdit('solicitacao_de_compra', 1, 'admin', 'aba-admin-00001', handOver: true);
        $this->as('designer')->postJson($url, ['selectedItemIds' => ['i1']])->assertStatus(423);
    }

    public function test_only_the_author_sees_a_conversation_and_audit_never_has_the_prompt(): void
    {
        $this->enable();
        $c = $this->ask('Pedido com segredo-do-pedido-123');
        $this->as('admin')->getJson(self::BASE.'/ai-agent/conversations/'.$c['id'])->assertNotFound();
        $this->assertCount(0, $this->as('admin')->getJson(self::BASE.'/ai-agent/conversations')->json('data'));
        $this->assertCount(1, $this->as('designer')->getJson(self::BASE.'/ai-agent/conversations')->json('data'));

        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations/'.$c['id'].'/apply', ['selectedItemIds' => ['i1', 'i2']])->assertOk();
        $this->assertGreaterThan(0, AuditEvent::where('action', 'like', 'ai.%')->count());
        foreach (AuditEvent::all() as $event) {
            $this->assertStringNotContainsString('segredo-do-pedido-123', json_encode($event->toArray()));
        }
        $this->assertLessThanOrEqual(160, mb_strlen(DefinitionVersionEvent::where('kind', 'ai_applied')->firstOrFail()->context['agent']['requestSummary']));
    }

    public function test_discard_and_purge_by_retention(): void
    {
        $this->enable(['retentionDays' => 1]);
        $c = $this->ask('Inclua uma revisão do gestor');
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations/'.$c['id'].'/discard')->assertNoContent();
        $this->as('designer')->getJson(self::BASE.'/ai-agent/conversations/'.$c['id'])->assertJsonPath('status', 'discarded');
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations/'.$c['id'].'/discard')->assertStatus(409);

        $this->assertSame(0, app(AiAgentService::class)->purge());
        AiConversation::query()->update(['expires_at' => now()->subMinute()]);
        $this->assertSame(1, app(AiAgentService::class)->purge());
        $this->assertSame(0, AiConversation::count());
    }

    public function test_the_provider_body_carries_only_the_request_and_the_draft_definition(): void
    {
        config(['bpm.ai.real_providers' => true]);
        Http::fake(['https://api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => '{"text":"ok","operations":[]}']]])]);
        $this->as('admin')->putJson('/api/v1/admin/settings/ai-agent', ['enabled' => false, 'provider' => 'anthropic', 'model' => 'claude-x', 'apiKey' => 'sk-ant-CHAVE-SECRETA'])->assertOk();
        $this->as('admin')->postJson('/api/v1/admin/settings/ai-agent/test')->assertOk()->assertJsonPath('ok', true);
        $this->as('admin')->putJson('/api/v1/admin/settings/ai-agent', ['enabled' => true, 'provider' => 'anthropic', 'model' => 'claude-x'])->assertOk();
        $this->as('designer')->postJson('/api/v1/me/ai-agent/consent')->assertNoContent();

        $c = $this->ask('Pedido do designer');
        $this->assertSame('text_only', $c['status']);
        Http::assertSent(function ($request) {
            $body = $request->body();
            if (str_contains($body, 'ping')) {
                return $request->hasHeader('x-api-key', 'sk-ant-CHAVE-SECRETA') && ! str_contains($request->url(), 'CHAVE');
            }

            return str_contains($body, 'Pedido do designer') && str_contains($body, 'Solicitação de compra') && ! str_contains($body, 'CHAVE-SECRETA')
                && ! str_contains($body, 'sk-ant') && ! str_contains($request->url(), 'CHAVE');
        });
    }

    public function test_a_slow_provider_gets_thirty_minutes_while_the_connection_test_stays_short(): void
    {
        config(['bpm.ai.real_providers' => true]);
        $timeouts = [];
        Http::fake(function (Request $request, array $options) use (&$timeouts) {
            $timeouts[str_contains($request->body(), 'ping') ? 'ping' : 'complete'] = $options['timeout'] ?? null;

            return Http::response(['content' => [['type' => 'text', 'text' => '{"text":"ok","operations":[]}']]]);
        });
        $this->as('admin')->putJson('/api/v1/admin/settings/ai-agent', ['enabled' => false, 'provider' => 'anthropic', 'model' => 'claude-x', 'apiKey' => 'k'])->assertOk();
        $this->as('admin')->postJson('/api/v1/admin/settings/ai-agent/test')->assertOk();
        $this->as('admin')->putJson('/api/v1/admin/settings/ai-agent', ['enabled' => true, 'provider' => 'anthropic', 'model' => 'claude-x'])->assertOk();
        $this->as('designer')->postJson('/api/v1/me/ai-agent/consent')->assertNoContent();
        $this->ask('Pedido lento');

        $this->assertSame(15, $timeouts['ping']);
        $this->assertSame(1800, $timeouts['complete']);
    }

    public function test_job_timeout_and_queue_retry_after_stay_above_the_provider_timeout(): void
    {
        $request = (int) config('bpm.ai.request_timeout_seconds');
        $job = new ProcessAiConversation('x');
        $this->assertSame(1800, $request);
        $this->assertGreaterThan($request, $job->timeout);
        $this->assertGreaterThan($job->timeout, (int) config('queue.connections.database_ai.retry_after'));
    }

    public function test_requests_stuck_in_preparing_are_closed_only_after_the_provider_time_plus_margin(): void
    {
        $this->enable();
        $c = $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => '#mock:preparing'])->assertStatus(202)->json();
        AiConversation::query()->update(['created_at' => now()->subMinutes(31)]);
        $this->assertSame(0, app(AiAgentService::class)->purge());
        $this->as('designer')->getJson(self::BASE.'/ai-agent/conversations/'.$c['id'])->assertJsonPath('status', 'preparing');

        AiConversation::query()->update(['created_at' => now()->subMinutes(36)]);
        app(AiAgentService::class)->purge();
        $this->as('designer')->getJson(self::BASE.'/ai-agent/conversations/'.$c['id'])->assertJsonPath('status', 'provider_unavailable')->assertJsonPath('errorCode', 'timeout');
    }

    /** Formulário da etapa 1 com um campo existente, como o fluxo real do usuário. */
    private function withSupplierField(): void
    {
        $this->as('designer')->putJson(self::BASE.'/forms/f_etapa_1', ['schema' => ['components' => [
            FormioBuilder::text('codigo_fornecedor', 'Código do fornecedor', ['required' => true, 'description' => 'Código no ERP']),
            FormioBuilder::text('observacao', 'Observação'),
        ]]])->assertOk();
    }

    private function operations(array $ops): array
    {
        $version = $this->version();

        return (new AiProposalValidator)->validate($ops, app(AiContextBuilder::class)->build($version));
    }

    public function test_renaming_a_field_label_and_a_stage_is_one_event_and_one_undo_restores(): void
    {
        $this->enable();
        $this->withSupplierField();
        $before = DraftSnapshot::take($this->version());
        $c = $this->ask('#mock:edit');
        $this->assertSame('proposal', $c['status']);
        [$field, $stage] = $c['proposal']['items'];
        $this->assertSame(['form_field', 'changed', ['label']], [$field['type'], $field['change'], $field['preview']['changes']]);
        $this->assertSame('codigo_fornecedor', $field['preview']['field']['key']);
        $this->assertSame('Código do fornecedor', $field['preview']['before']['label']);
        $this->assertSame('Código do fornecedor (revisado)', $field['preview']['after']['label']);
        $this->assertSame(['stage', 'changed', 'etapa_1'], [$stage['type'], $stage['change'], $stage['preview']['stageKey']]);
        $this->assertSame('Etapa 1 (revisada)', $stage['preview']['after']['name']);
        $this->assertSame($before, DraftSnapshot::take($this->version()), 'propor não muda o rascunho');

        $events = DefinitionVersionEvent::where('definition_version_id', $this->version()->id)->count();
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations/'.$c['id'].'/apply', ['selectedItemIds' => ['i1', 'i2']])->assertOk();
        $this->assertSame($events + 1, DefinitionVersionEvent::where('definition_version_id', $this->version()->id)->count(), 'um único evento');

        $form = $this->version()->stages()->where('stage_key', 'etapa_1')->firstOrFail()->form;
        $components = collect($form->schema['components'])->keyBy('key');
        $this->assertSame('Código do fornecedor (revisado)', $components['codigo_fornecedor']['label']);
        $this->assertSame('text', $components['codigo_fornecedor']['type'] === 'textfield' ? 'text' : 'outro');
        $this->assertTrue($components['codigo_fornecedor']['validate']['required'], 'obrigatoriedade e validações intactas');
        $this->assertSame('Código no ERP', $components['codigo_fornecedor']['description']);
        $this->assertSame('Etapa 1 (revisada)', $this->version()->stages()->where('stage_key', 'etapa_1')->value('name'));

        $event = DefinitionVersionEvent::where('kind', 'ai_applied')->firstOrFail();
        $this->as('designer')->postJson(self::BASE.'/history/'.$event->id.'/undo')->assertOk();
        $this->assertSame($before, DraftSnapshot::take($this->version()));
    }

    public function test_editing_ops_change_only_text_and_required_and_refuse_everything_else(): void
    {
        $this->withSupplierField();
        $ok = $this->operations([['op' => 'update_form_field', 'stage' => 'etapa_1', 'key' => 'codigo_fornecedor', 'label' => 'ID do fornecedor', 'required' => false, 'description' => '']]);
        $this->assertSame(['label', 'description', 'required'], $ok[0]['preview']['changes']);
        $this->assertSame('ID do fornecedor', $ok[0]['preview']['field']['label']);

        $bad = [
            'campo inexistente' => [['op' => 'update_form_field', 'stage' => 'etapa_1', 'key' => 'nao_existe', 'label' => 'X']],
            'etapa inexistente' => [['op' => 'update_form_field', 'stage' => 'nao_existe', 'key' => 'codigo_fornecedor', 'label' => 'X']],
            'mudar a chave' => [['op' => 'update_form_field', 'stage' => 'etapa_1', 'key' => 'codigo_fornecedor', 'newKey' => 'id_fornecedor', 'label' => 'X']],
            'mudar o tipo' => [['op' => 'update_form_field', 'stage' => 'etapa_1', 'key' => 'codigo_fornecedor', 'type' => 'number']],
            'mudar validações' => [['op' => 'update_form_field', 'stage' => 'etapa_1', 'key' => 'codigo_fornecedor', 'validate' => ['custom' => 'x']]],
            'rótulo vazio' => [['op' => 'update_form_field', 'stage' => 'etapa_1', 'key' => 'codigo_fornecedor', 'label' => '  ']],
            'rótulo longo' => [['op' => 'update_form_field', 'stage' => 'etapa_1', 'key' => 'codigo_fornecedor', 'label' => str_repeat('a', 121)]],
            'rótulo não texto' => [['op' => 'update_form_field', 'stage' => 'etapa_1', 'key' => 'codigo_fornecedor', 'label' => ['x']]],
            'obrigatório não booleano' => [['op' => 'update_form_field', 'stage' => 'etapa_1', 'key' => 'codigo_fornecedor', 'required' => 'sim']],
            'nada muda' => [['op' => 'update_form_field', 'stage' => 'etapa_1', 'key' => 'codigo_fornecedor', 'label' => 'Código do fornecedor']],
            'campo criado na mesma proposta' => [
                ['op' => 'add_form_field', 'stage' => 'etapa_1', 'field' => ['key' => 'novo', 'label' => 'Novo', 'type' => 'textfield', 'required' => false]],
                ['op' => 'update_form_field', 'stage' => 'etapa_1', 'key' => 'novo', 'label' => 'Outro'],
            ],
            'etapa sem formulário' => [['op' => 'update_form_field', 'stage' => 'fim', 'key' => 'x', 'label' => 'X']],
            'renomear com chave' => [['op' => 'rename_stage', 'stage' => 'etapa_1', 'name' => 'X', 'key' => 'outra']],
            'renomear vazio' => [['op' => 'rename_stage', 'stage' => 'etapa_1', 'name' => '']],
            'renomear igual' => [['op' => 'rename_stage', 'stage' => 'etapa_1', 'name' => 'Etapa 1']],
            'renomear etapa nova' => [
                ['op' => 'add_stage', 'ref' => 'new:1', 'name' => 'Nova', 'type' => 'user_task', 'after' => 'etapa_1'],
                ['op' => 'rename_stage', 'stage' => 'new:1', 'name' => 'Outra'],
            ],
        ];
        foreach ($bad as $case => $ops) {
            try {
                $this->operations($ops);
                $this->fail("deveria recusar: $case");
            } catch (AiProposalRejected $e) {
                $this->assertSame('invalid', $e->kind, $case);
            }
        }
    }

    public function test_a_rejected_edit_leaves_the_form_untouched_and_the_context_carries_keys_and_labels(): void
    {
        config(['bpm.ai.real_providers' => true]);
        $this->withSupplierField();
        $before = DraftSnapshot::take($this->version());
        Http::fake(['https://api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode(['text' => 'x', 'operations' => [
            ['op' => 'update_form_field', 'stage' => 'etapa_1', 'key' => 'codigo_fornecedor', 'newKey' => 'id_fornecedor', 'label' => 'ID do fornecedor'],
        ]])]]])]);
        $this->as('admin')->putJson('/api/v1/admin/settings/ai-agent', ['enabled' => false, 'provider' => 'anthropic', 'model' => 'claude-x', 'apiKey' => 'k'])->assertOk();
        $this->as('admin')->postJson('/api/v1/admin/settings/ai-agent/test')->assertOk();
        $this->as('admin')->putJson('/api/v1/admin/settings/ai-agent', ['enabled' => true, 'provider' => 'anthropic', 'model' => 'claude-x'])->assertOk();
        $this->as('designer')->postJson('/api/v1/me/ai-agent/consent')->assertNoContent();

        $c = $this->ask('altere o nome do campo Código do fornecedor para id do fornecedor');
        $this->assertSame('invalid', $c['status']);
        $this->assertSame($before, DraftSnapshot::take($this->version()));
        Http::assertSent(function ($r) {
            $body = json_decode($r->body(), true); // o corpo vai escapado em JSON: confere o texto já decodificado
            $sent = ($body['messages'][0]['content'] ?? '').($body['system'] ?? '');

            return str_contains($sent, 'codigo_fornecedor') && str_contains($sent, 'Código do fornecedor') && str_contains($sent, 'update_form_field');
        });
    }
}
