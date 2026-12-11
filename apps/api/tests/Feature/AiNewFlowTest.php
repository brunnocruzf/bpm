<?php

namespace Tests\Feature;

use App\Ai\AiAgentService;
use App\Ai\AiContextBuilder;
use App\Ai\AiPrompt;
use App\Ai\AiProposalRejected;
use App\Ai\AiProposalValidator;
use App\Flow\FlowGraph;
use App\Flow\FlowIcons;
use App\Flow\FlowValidator;
use App\Flow\FormSchemaService;
use App\Flow\History\DraftSnapshot;
use App\Flow\StageService;
use App\Models\AiConversation;
use App\Models\AuditEvent;
use App\Models\DefinitionVersionEvent;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Agente de BPMN (B08): fluxo novo a partir de uma descrição. */
class AiNewFlowTest extends TestCase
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

    private function catalog(): ProcessCatalog
    {
        return ProcessCatalog::where('key', 'solicitacao_de_compra')->firstOrFail();
    }

    private function version(): ProcessDefinitionVersion
    {
        return $this->catalog()->versions()->where('version', 1)->firstOrFail();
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

    /** @return array<string,mixed> */
    private function ask(string $prompt, string $origin = 'new_flow'): array
    {
        $created = $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => $prompt, 'origin' => $origin])->assertStatus(202);
        app(AiAgentService::class)->process($created->json('id'));

        return $this->as('designer')->getJson(self::BASE.'/ai-agent/conversations/'.$created->json('id'))->assertOk()->json();
    }

    /** @return array<string,mixed> resposta do apply */
    private function applyAll(array $conversation): array
    {
        return $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations/'.$conversation['id'].'/apply', ['selectedItemIds' => array_column($conversation['proposal']['items'], 'id')])->assertOk()->json();
    }

    // ------------------------------------------------------------ disponibilidade sem rascunho

    public function test_availability_without_a_draft_reports_the_reasons_that_do_not_depend_on_one(): void
    {
        $url = '/api/v1/ai-agent/availability';
        $this->as('designer')->getJson($url)->assertOk()->assertJsonPath('available', false)->assertJsonPath('reason', 'organization_disabled');

        $this->enable(['requestsPerUserPerDay' => 2, 'maxPromptCharacters' => 500]);
        $ok = $this->as('designer')->getJson($url)->assertOk()->assertJsonPath('available', true)->assertJsonPath('reason', 'available')
            ->assertJsonPath('dailyLimit', 2)->assertJsonPath('usedToday', 0)->assertJsonPath('maxPromptCharacters', 500)->assertJsonPath('consentRequired', false);
        $this->assertSame(array_keys($this->as('designer')->getJson(self::BASE.'/ai-agent/availability')->json()), array_keys($ok->json()), 'a mesma forma de resposta da disponibilidade do rascunho');

        // sem papel de designer: forbidden (a rota é de quem lê definições, mas o agente só serve a designers e administradores)
        $this->as('cq')->getJson($url)->assertStatus(403);

        // limite do dia
        $this->ask('#mock:new_flow Monte o fluxo');
        $this->ask('#mock:text_only Outro pedido');
        $this->as('designer')->getJson($url)->assertJsonPath('available', false)->assertJsonPath('reason', 'daily_limit_reached')->assertJsonPath('usedToday', 2);

        // demonstração isolada
        config(['bpm.organization.key' => 'demo', 'bpm.auth.driver' => 'dev']);
        $this->as('designer')->getJson($url)->assertJsonPath('reason', 'demo_unavailable');
    }

    public function test_availability_without_a_draft_never_mentions_the_draft_reasons(): void
    {
        $this->enable();
        $this->version()->update(['status' => 'published']);
        $this->assertSame('published_read_only', $this->as('designer')->getJson(self::BASE.'/ai-agent/availability')->json('reason'));
        $this->as('designer')->getJson('/api/v1/ai-agent/availability')->assertJsonPath('reason', 'available');
    }

    public function test_consent_is_required_before_the_first_request_in_both_places(): void
    {
        $this->enable();
        \DB::table('ai_consent')->delete();
        $this->as('designer')->getJson('/api/v1/ai-agent/availability')->assertJsonPath('consentRequired', true);
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => 'x', 'origin' => 'new_flow'])->assertStatus(409)->assertJsonPath('code', 'ai_consent_required');
    }

    // ------------------------------------------------------------ regra do esqueleto

    public function test_only_the_factory_skeleton_created_by_the_same_person_accepts_origin_new_flow(): void
    {
        $this->enable();
        $created = $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => 'Monte o fluxo', 'origin' => 'new_flow'])->assertStatus(202)->assertJsonPath('origin', 'new_flow');
        $this->assertSame('new_flow', AiConversation::findOrFail($created->json('id'))->origin);
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => 'Outro', 'origin' => 'editor'])->assertStatus(202)->assertJsonPath('origin', 'editor');
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => 'Sem origem'])->assertStatus(202)->assertJsonPath('origin', 'editor');
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => 'Ruim', 'origin' => 'telepatia'])->assertStatus(422);

        // quem pede não é quem criou o fluxo (o rascunho é de quem tem a edição, então é a regra do esqueleto que recusa)
        $this->catalog()->update(['created_by' => $this->dev('admin')->id]);
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => 'Monte o fluxo', 'origin' => 'new_flow'])
            ->assertStatus(422)->assertJsonPath('errors.origin.0', 'Esta opção só vale para um fluxo recém-criado e ainda em branco.');
    }

    public function test_a_draft_that_is_no_longer_blank_refuses_origin_new_flow(): void
    {
        $this->enable();
        $stage = ProcessStageVersion::where('definition_version_id', $this->version()->id)->where('stage_key', 'etapa_1')->firstOrFail();
        $refuse = fn () => $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => 'Monte o fluxo', 'origin' => 'new_flow'])->assertStatus(422)->assertJsonPath('errors.origin.0', 'Esta opção só vale para um fluxo recém-criado e ainda em branco.');

        // um campo no formulário da etapa 1
        $form = $stage->form;
        $schema = (array) $form->schema;
        $schema['components'] = [['type' => 'textfield', 'key' => 'campo', 'label' => 'Campo', 'input' => true]];
        app(FormSchemaService::class)->save($form, $schema, null, $this->dev('designer'));
        $refuse();

        // etapa nova
        $schema['components'] = [];
        app(FormSchemaService::class)->save($form->fresh(), $schema, null, $this->dev('designer'));
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => 'Monte o fluxo', 'origin' => 'new_flow'])->assertStatus(202);
        app(StageService::class)->add($this->version(), 'user_task', 'etapa_1', 'Outra', $this->dev('designer'));
        $refuse();
    }

    // ------------------------------------------------------------ limites e resposta cortada

    private function anthropic(string $text, ?int &$maxTokens = null): void
    {
        config(['bpm.ai.real_providers' => true, 'bpm.integrations.allowed_hosts' => ['llm.test']]);
        Http::fake(function ($request) use ($text, &$maxTokens) {
            $body = json_decode($request->body(), true);
            if (($body['messages'][0]['content'] ?? '') !== 'ping') {
                $maxTokens = $body['max_tokens'] ?? null;
            }

            return Http::response(['content' => [['type' => 'text', 'text' => $text]], 'usage' => ['input_tokens' => 10, 'output_tokens' => 20]]);
        });
        $body = ['enabled' => false, 'provider' => 'anthropic', 'model' => 'claude-x', 'apiKey' => 'sk-ant-CHAVE'];
        $this->as('admin')->putJson(self::SETTINGS, $body)->assertOk();
        $this->as('admin')->postJson(self::SETTINGS.'/test')->assertOk();
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => true, 'provider' => 'anthropic', 'model' => 'claude-x'])->assertOk();
        $this->as('designer')->postJson('/api/v1/me/ai-agent/consent')->assertNoContent();
    }

    public function test_the_output_limit_is_larger_only_for_a_new_flow_and_comes_from_the_configuration(): void
    {
        $max = null;
        $this->anthropic('{"text":"ok","operations":[]}', $max);
        $this->ask('Pedido do editor', 'editor');
        $this->assertSame(4000, $max);
        $this->ask('Pedido de fluxo novo', 'new_flow');
        $this->assertSame(8000, $max);
        config(['bpm.ai.new_flow_max_output_tokens' => 6000]);
        $this->ask('Outro fluxo novo', 'new_flow');
        $this->assertSame(6000, $max);
    }

    public function test_a_response_cut_at_the_token_limit_becomes_invalid_with_a_clear_message(): void
    {
        $this->anthropic('{"text":"Montei o fluxo","operations":[{"op":"add_stage","ref":"new:1","name":"Aprovação do ges');
        foreach (['new_flow', 'editor'] as $origin) {
            $c = $this->ask('Monte o fluxo', $origin);
            $this->assertSame('invalid', $c['status'], $origin);
            $this->assertSame('A resposta veio incompleta. Peça um fluxo menor ou tente de novo.', $c['responseText']);
            $this->assertSame('invalid_proposal', $c['errorCode']);
        }
        $this->assertNull($c['proposal']);
    }

    public function test_a_response_with_a_brace_inside_a_string_is_not_taken_for_a_cut_one(): void
    {
        $this->anthropic('{"text":"Use {chaves} e \"aspas\" à vontade","operations":[]}');
        $c = $this->ask('Pedido');
        $this->assertSame('text_only', $c['status']);
        $this->assertStringContainsString('{chaves}', $c['responseText']);
    }

    public function test_garbage_without_a_json_object_is_still_a_provider_error(): void
    {
        config(['bpm.ai.tool_mode' => 'off']); // caminho antigo, de chamada única
        $this->anthropic('não consegui responder em JSON');
        $this->assertSame('provider_unavailable', $this->ask('Pedido')['status']);
    }

    public function test_the_operation_ceiling_is_25_in_the_editor_and_40_in_a_new_flow(): void
    {
        $context = app(AiContextBuilder::class)->build($this->version(), 'new_flow');
        $fields = fn (int $n) => array_map(fn ($i) => ['op' => 'add_form_field', 'stage' => 'etapa_1', 'field' => ['key' => 'campo_'.$i, 'label' => 'Campo '.$i, 'type' => 'textfield']], range(1, $n));
        $validator = new AiProposalValidator;
        $this->assertCount(40, $validator->validate($fields(40), $context, AiProposalValidator::MAX_OPERATIONS_NEW_FLOW));
        $this->assertCount(25, $validator->validate($fields(25), $context));
        $this->expectException(AiProposalRejected::class);
        $validator->validate($fields(26), $context);
    }

    // ------------------------------------------------------------ set_flow_info

    /** @return array<string,mixed> */
    private function newFlowContext(): array
    {
        return app(AiContextBuilder::class)->build($this->version(), 'new_flow');
    }

    /** @param array<string,mixed> $op */
    private function rejectsInfo(array $op, ?array $context = null): string
    {
        try {
            (new AiProposalValidator)->validate([['op' => 'set_flow_info'] + $op], $context ?? $this->newFlowContext());
        } catch (AiProposalRejected $e) {
            return $e->getMessage();
        }
        $this->fail('devia ser recusado: '.json_encode($op));
    }

    public function test_the_new_flow_context_carries_the_flow_data_and_the_icon_ids_only_for_that_origin(): void
    {
        $context = $this->newFlowContext();
        $this->assertTrue($context['isNewFlow']);
        $this->assertSame(['name' => 'Solicitação de compra', 'category' => 'Compras', 'description' => null, 'icon' => null], $context['flow']);
        $this->assertSame(FlowIcons::ALL, $context['iconIds']);
        $this->assertSame(['inicio', 'etapa_1', 'fim'], array_column($context['stages'], 'key'));

        $editor = app(AiContextBuilder::class)->build($this->version());
        $this->assertArrayNotHasKey('isNewFlow', $editor);
        $this->assertArrayNotHasKey('iconIds', $editor);
        $this->assertSame(['name' => 'Solicitação de compra'], $editor['flow']);
        $this->assertStringContainsString('isNewFlow', AiPrompt::system());
        $this->assertStringContainsString('"etapa_1"', AiPrompt::system());
        $this->assertStringContainsString('set_flow_info', AiPrompt::system());
    }

    public function test_set_flow_info_fills_what_is_empty_and_describes_that_undo_does_not_revert_it(): void
    {
        $item = (new AiProposalValidator)->validate([['op' => 'set_flow_info', 'description' => '  <b>Pedido</b> de compra  ', 'icon' => 'clipboard-check']], $this->newFlowContext())[0];
        $this->assertSame(['flow_info', 'changed', 'Dados do fluxo'], [$item['type'], $item['change'], $item['label']]);
        $this->assertSame(['description' => null, 'icon' => null], $item['preview']['before']);
        $this->assertSame(['description' => 'Pedido de compra', 'icon' => 'clipboard-check'], $item['preview']['after']);
        $this->assertStringContainsString('Desfazer', $item['preview']['note']);
        $this->assertSame([], $item['pending']);
        $this->assertSame(['op' => 'set_flow_info', 'description' => 'Pedido de compra', 'icon' => 'clipboard-check'], $item['op']);

        $only = (new AiProposalValidator)->validate([['op' => 'set_flow_info', 'icon' => 'inbox']], $this->newFlowContext())[0];
        $this->assertSame(['icon' => 'inbox'], $only['preview']['after']);
    }

    public function test_set_flow_info_never_overwrites_and_refuses_everything_else(): void
    {
        $context = $this->newFlowContext();
        $this->assertStringContainsString('Informe', $this->rejectsInfo([]));
        $this->assertStringContainsString('só preenche a descrição e o ícone', $this->rejectsInfo(['name' => 'Outro nome']));
        $this->assertStringContainsString('só preenche a descrição e o ícone', $this->rejectsInfo(['description' => 'Ok', 'category' => 'Compras']));
        $this->assertStringContainsString('240', $this->rejectsInfo(['description' => str_repeat('a', 241)]));
        $this->assertStringContainsString('240', $this->rejectsInfo(['description' => '   ']));
        $this->assertStringContainsString('240', $this->rejectsInfo(['description' => ['x']]));
        $this->assertStringContainsString('Esse ícone não existe', $this->rejectsInfo(['icon' => 'foguete']));
        $this->assertStringContainsString('Esse ícone não existe', $this->rejectsInfo(['icon' => 123]));

        $filled = $context;
        $filled['flow']['description'] = 'Descrição da pessoa';
        $this->assertStringContainsString('já tem descrição', $this->rejectsInfo(['description' => 'Outra'], $filled));
        (new AiProposalValidator)->validate([['op' => 'set_flow_info', 'icon' => 'inbox']], $filled); // o ícone continua livre
        $filled['flow']['icon'] = 'send';
        $this->assertStringContainsString('já tem ícone', $this->rejectsInfo(['icon' => 'inbox'], $filled));

        $editor = app(AiContextBuilder::class)->build($this->version());
        $this->assertStringContainsString('fluxo novo', $this->rejectsInfo(['description' => 'Ok'], $editor));
    }

    // ------------------------------------------------------------ do pedido ao fluxo aplicado

    public function test_the_example_flow_is_a_complete_proposal_that_applies_at_once_and_passes_the_flow_validator(): void
    {
        $this->enable();
        $before = DraftSnapshot::take($this->version());
        $c = $this->ask('#mock:new_flow Monte o fluxo de compra de material');
        $this->assertSame('proposal', $c['status']);
        $this->assertSame('new_flow', $c['origin']);
        $types = array_count_values(array_column($c['proposal']['items'], 'type'));
        $this->assertGreaterThanOrEqual(1, $types['flow_info']);
        $this->assertGreaterThan(8, count($c['proposal']['items']));
        $this->assertLessThanOrEqual(40, count($c['proposal']['items']));
        $info = collect($c['proposal']['items'])->firstWhere('type', 'flow_info');
        $this->assertSame(['description', 'icon'], array_keys($info['preview']['after']));
        $this->assertTrue(collect($c['proposal']['items'])->every(fn ($i) => $i['selected']));

        $applied = $this->applyAll($c);
        $this->assertTrue($applied['validation']['valid'], json_encode($applied['validation']['problems']));
        $this->assertSame('applied', $applied['conversation']['status']);
        $keys = ProcessStageVersion::where('definition_version_id', $this->version()->id)->pluck('name', 'stage_key')->all();
        $this->assertContains('Solicitação de compra', $keys);
        $this->assertContains('Aprovação do financeiro', $keys);
        $problems = (new FlowValidator)->validate(FlowGraph::load($this->version()->fresh()));
        $this->assertFalse(FlowValidator::hasErrors($problems), json_encode($problems));

        $catalog = $this->catalog()->fresh();
        $this->assertNotNull($catalog->description);
        $this->assertSame('clipboard-check', $catalog->icon);
        $this->assertSame('Solicitação de compra', $catalog->name, 'o nome e a área são da pessoa');
        $this->assertSame('Compras', $catalog->category);
        $this->assertTrue(AuditEvent::where('action', 'flow.updated')->where('entity_id', $catalog->id)->exists());

        // um único Desfazer volta etapas, rotas e campos; descrição e ícone ficam
        $event = DefinitionVersionEvent::where('kind', 'ai_applied')->latest('seq')->firstOrFail();
        $this->as('designer')->postJson(self::BASE.'/history/'.$event->id.'/undo')->assertOk();
        $this->assertSame($before, DraftSnapshot::take($this->version()));
        $catalog = $this->catalog()->fresh();
        $this->assertNotNull($catalog->description);
        $this->assertSame('clipboard-check', $catalog->icon);

        // o rascunho voltou ao esqueleto: o pedido de fluxo novo vale de novo (ajuste depois de desfazer)
        $this->ask('#mock:text_only Agora ajuste', 'new_flow');
    }

    public function test_after_applying_the_draft_stops_being_blank_and_new_flow_is_refused(): void
    {
        $this->enable();
        $this->applyAll($this->ask('#mock:new_flow Monte o fluxo'));
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => 'Mais uma etapa', 'origin' => 'new_flow'])->assertStatus(422);
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => 'Mais uma etapa', 'origin' => 'editor'])->assertStatus(202);
    }

    public function test_the_mock_example_does_not_overwrite_data_the_person_already_gave(): void
    {
        $this->enable();
        $this->catalog()->update(['description' => 'Descrição da pessoa', 'icon' => 'send']);
        $c = $this->ask('#mock:new_flow Monte o fluxo');
        $this->assertSame('proposal', $c['status']);
        $this->assertNull(collect($c['proposal']['items'])->firstWhere('type', 'flow_info'));
        $this->applyAll($c);
        $catalog = $this->catalog()->fresh();
        $this->assertSame(['Descrição da pessoa', 'send'], [$catalog->description, $catalog->icon]);
    }

    public function test_the_mock_example_in_the_editor_says_it_only_works_in_a_new_flow(): void
    {
        $this->enable();
        $c = $this->ask('#mock:new_flow Monte o fluxo', 'editor');
        $this->assertSame('text_only', $c['status']);
    }

    public function test_only_flow_info_in_the_proposal_applies_without_a_history_entry(): void
    {
        $this->enable();
        $conversation = AiConversation::create([
            'definition_version_id' => $this->version()->id, 'user_id' => $this->dev('designer')->id, 'status' => 'preparing', 'provider' => 'mock', 'prompt' => 'x', 'origin' => 'new_flow', 'expires_at' => now()->addDay(),
        ]);
        $context = app(AiContextBuilder::class)->build($this->version(), 'new_flow');
        $update = app(AiAgentService::class)->interpret(['text' => 'Só a descrição', 'operations' => [['op' => 'set_flow_info', 'description' => 'Só isto', 'icon' => 'mail']]], $context, AiContextBuilder::revision($this->version()), false, 40);
        $conversation->update($update);
        $events = DefinitionVersionEvent::where('definition_version_id', $this->version()->id)->count();

        $r = $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations/'.$conversation->id.'/apply', ['selectedItemIds' => ['i1']])->assertOk();
        $r->assertJsonPath('conversation.status', 'applied')->assertJsonPath('conversation.applied.historyEntryId', null);
        $this->assertSame($events, DefinitionVersionEvent::where('definition_version_id', $this->version()->id)->count());
        $this->assertSame(['Só isto', 'mail'], [$this->catalog()->fresh()->description, $this->catalog()->fresh()->icon]);
    }

    public function test_the_request_audit_carries_the_origin_and_never_the_text(): void
    {
        $this->enable();
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => 'TEXTO-SECRETO-DO-PEDIDO', 'origin' => 'new_flow'])->assertStatus(202);
        $event = AuditEvent::where('action', 'ai.requested')->latest('occurred_at')->firstOrFail();
        $this->assertSame('new_flow', $event->data['origin']);
        $this->assertStringNotContainsString('TEXTO-SECRETO', (string) json_encode($event->data));
    }

    public function test_a_new_flow_request_counts_as_one_request_in_the_daily_limit(): void
    {
        $this->enable(['requestsPerUserPerDay' => 1]);
        $c = $this->ask('#mock:new_flow Monte o fluxo');
        $this->assertSame('proposal', $c['status']);
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => 'Outro', 'origin' => 'new_flow'])->assertStatus(429);
    }

    // ------------------------------------------------------------ PATCH /flows/{key} depois da extração

    public function test_patch_flow_keeps_its_behaviour_after_the_service_extraction(): void
    {
        $key = $this->catalog()->key;
        $this->as('designer')->patchJson('/api/v1/flows/'.$key, ['description' => 'Nova descrição', 'icon' => 'inbox'])->assertOk()
            ->assertJsonPath('flow.description', 'Nova descrição')->assertJsonPath('flow.icon', 'inbox');
        $this->assertSame(['Nova descrição', 'inbox'], [$this->catalog()->fresh()->description, $this->catalog()->fresh()->icon]);
        $event = AuditEvent::where('action', 'flow.updated')->latest('occurred_at')->firstOrFail();
        $this->assertSame(['description', 'icon'], $event->data['fields']);
        $this->as('designer')->patchJson('/api/v1/flows/'.$key, ['icon' => null])->assertOk()->assertJsonPath('flow.icon', null);
        $this->as('designer')->patchJson('/api/v1/flows/'.$key, ['icon' => 'foguete'])->assertStatus(422);
        $this->as('designer')->patchJson('/api/v1/flows/'.$key, ['name' => 'X'])->assertStatus(422);
        $this->as('cq')->patchJson('/api/v1/flows/'.$key, ['description' => 'x'])->assertStatus(403);
    }
}
