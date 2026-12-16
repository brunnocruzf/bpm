<?php

namespace Tests\Feature;

use App\Engine\ProjectionSync;
use App\Flow\FlowBlueprint;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Integrations\Rest\HostResolver;
use App\Models\AuditEvent;
use App\Models\EngineCommand;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Models\ServiceAccount;
use App\Models\TaskProjection;
use App\Models\WebhookDelivery;
use App\Models\WebhookSubscription;
use App\PublicApi\WebhookOutbox;
use App\PublicApi\WebhookSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

class PublicApiTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '/api/v1/admin/api-access';

    private const PUBLIC = '/api/v1/public';

    private FakeFlowable $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $this->engine = FakeFlowable::install();
        Storage::fake('attachments_local');
        $catalog = FlowBlueprint::create([
            'key' => 'publico', 'name' => 'Público', 'category' => 'Teste', 'prefix' => 'PUB',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abertura', 'name' => 'Abertura', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [
                    F::text('item', 'Item', ['required' => true]) + ['properties' => ['apiExposed' => 'true']],
                    F::text('interno', 'Interno') + ['properties' => ['tmsaSensitive' => 'true']],
                    F::file('anexo', 'Anexo'),
                ]]],
                ['key' => 'sistema', 'name' => 'Sistema', 'type' => S::USER_TASK, 'lane' => 'CQ', 'config' => ['systemTask' => true], 'form' => ['components' => [F::text('resposta', 'Resposta', ['required' => true])]]],
                ['key' => 'humana', 'name' => 'Humana', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('nota', 'Nota')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abertura'], ['abertura', 'sistema'], ['sistema', 'humana'], ['humana', 'fim']],
        ], $this->dev('designer'));
        app(PublishService::class)->publish($catalog->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
        $this->engine->nextTasksOnStart = ['abertura'];
    }

    public function test_account_opening_validation_idempotency_audit_and_immediate_revocation(): void
    {
        $this->as('designer')->getJson(self::ADMIN.'/service-accounts')->assertForbidden();
        $account = $this->account();
        $this->assertSame(hash('sha256', $account['token']), ServiceAccount::findOrFail($account['id'])->token_hash);
        $this->as('admin')->getJson(self::ADMIN.'/service-accounts')->assertOk()->assertJsonMissingPath('data.0.token');
        $this->as('cq')->postJson(self::PUBLIC.'/flows/publico/instances', ['data' => []])->assertUnauthorized();
        $this->token($account)->postJson(self::PUBLIC.'/flows/publico/instances', ['data' => []])->assertUnprocessable();

        $id = $this->open($account);
        $this->assertSame($id, $this->open($account));
        $this->assertSame(1, EngineCommand::where('command', EngineCommand::START)->count());
        $this->assertSame('Conta de serviço Robô', ProcessInstance::findOrFail($id)->requester_name);
        $this->assertDatabaseHas('audit_event', ['action' => 'instance.created', 'actor_type' => 'service_account', 'actor_name' => 'Conta de serviço Robô']);
        $this->assertDatabaseHas('audit_event', ['action' => 'public_api.request', 'entity_id' => $account['id'], 'outcome' => 'blocked']);
        $this->token($account)->postJson(self::PUBLIC.'/flows/publico/instances', ['data' => ['item' => 'outro']])->assertConflict();
        $this->token($account)->getJson(self::PUBLIC.'/instances/'.$id)->assertOk()
            ->assertJsonPath('fields.abertura.item', 'Parafuso')->assertJsonMissingPath('fields.abertura.interno');
        $this->as('admin')->postJson(self::ADMIN.'/service-accounts/'.$account['id'].'/revoke')->assertOk();
        $this->token($account)->getJson(self::PUBLIC.'/instances/'.$id)->assertUnauthorized();
        $this->assertStringNotContainsString($account['token'], AuditEvent::query()->get()->toJson());
    }

    public function test_public_scope_ip_expiration_and_rate_limit(): void
    {
        $read = $this->account(['scopes' => ['instances.read']]);
        $this->token($read)->postJson(self::PUBLIC.'/flows/publico/instances', ['data' => []])->assertForbidden();
        $blocked = $this->account(['allowedIps' => ['192.0.2.20']]);
        $this->token($blocked)->postJson(self::PUBLIC.'/flows/publico/instances', ['data' => []])
            ->assertForbidden()->assertJsonPath('code', 'service_ip_denied');
        $expired = $this->account();
        ServiceAccount::findOrFail($expired['id'])->update(['expires_at' => now()->subMinute()]);
        $this->token($expired)->postJson(self::PUBLIC.'/flows/publico/instances', ['data' => []])->assertUnauthorized();
        for ($attempt = 0; $attempt < 59; $attempt++) {
            $this->token($read)->getJson(self::PUBLIC.'/instances/'.str_repeat('a', 8).'-aaaa-4aaa-8aaa-aaaaaaaaaaaa')->assertNotFound();
        }
        $this->token($read)->postJson(self::PUBLIC.'/flows/publico/instances', ['data' => []])->assertTooManyRequests()->assertHeader('Retry-After');
    }

    public function test_upload_and_system_task_use_runtime_and_human_task_is_denied(): void
    {
        $account = $this->account();
        $upload = $this->token($account)->post(self::PUBLIC.'/attachments', [
            'flowKey' => 'publico',
            'file' => UploadedFile::fake()->createWithContent('papel.pdf', "%PDF-1.4\n%documento\n"),
        ], ['Accept' => 'application/json'])->assertCreated();
        $instance = $this->token($account)->postJson(self::PUBLIC.'/flows/publico/instances', ['data' => [
            'item' => 'Parafuso', 'anexo' => [$upload->json('file')],
        ]])->assertAccepted()->json('id');
        $this->assertDatabaseHas('attachment', ['id' => $upload->json('id'), 'process_instance_id' => $instance]);
        $this->engine->nextTasksOnComplete = ['sistema'];
        $this->drainOutbox();
        $task = TaskProjection::where('stage_key', 'sistema')->firstOrFail();
        $this->token($account)->getJson(self::PUBLIC.'/instances/'.$instance.'/timeline')->assertOk()
            ->assertJsonFragment(['stageKey' => 'sistema', 'systemTask' => true]);
        $this->token($account, 'complete-001')->postJson(self::PUBLIC.'/tasks/'.$task->id.'/complete', ['data' => []])->assertUnprocessable();
        $this->engine->nextTasksOnComplete = ['humana'];
        $this->token($account, 'complete-001')->postJson(self::PUBLIC.'/tasks/'.$task->id.'/complete', ['data' => ['resposta' => 'ok']])->assertAccepted();
        $this->drainOutbox();
        $human = TaskProjection::where('stage_key', 'humana')->firstOrFail();
        $this->token($account, 'complete-002')->postJson(self::PUBLIC.'/tasks/'.$human->id.'/complete', ['data' => []])
            ->assertForbidden()->assertJsonPath('code', 'system_task_required');
    }

    public function test_webhook_signature_retry_dead_letter_and_manual_requeue(): void
    {
        $this->mock(HostResolver::class, function ($mock) {
            $mock->shouldReceive('ips')->with('receiver.example')->andReturn(['8.8.8.8']);
            $mock->shouldReceive('ips')->with('interna.example')->andReturn(['8.8.8.8', '10.0.0.1']);
            $mock->shouldReceive('ownNetworks')->andReturn([]);
        });
        $input = ['name' => 'ERP', 'url' => 'https://interna.example/eventos', 'events' => ['instance.started'], 'flowKeys' => ['publico']];
        $this->as('admin')->postJson(self::ADMIN.'/webhook-subscriptions', $input)->assertUnprocessable();
        $input['url'] = 'https://receiver.example/eventos';
        $subscription = $this->as('admin')->postJson(self::ADMIN.'/webhook-subscriptions', $input)->assertCreated()->json();
        $this->as('admin')->getJson(self::ADMIN.'/webhook-subscriptions')->assertOk()->assertJsonMissingPath('data.0.secret');
        $this->open($this->account());
        $this->drainOutbox();

        $delivery = WebhookDelivery::sole();
        $this->assertSame('pending', $delivery->status);
        $this->assertStringContainsString('Parafuso', $delivery->body);
        $this->assertStringNotContainsString('segredo', $delivery->body);
        Http::preventStrayRequests();
        Http::fake(['https://receiver.example/eventos' => Http::sequence()->push('', 503)->push('', 503)->push('', 503)->push('', 503)->push('', 503)->push('', 204)]);
        $sender = app(WebhookSender::class);
        foreach ([30, 120, 600, 1800] as $delay) {
            $sender->run();
            $delivery->refresh();
            $this->assertSame('pending', $delivery->status);
            $this->assertEqualsWithDelta($delay, now()->diffInSeconds($delivery->available_at), 2);
            $sender->run();
            $this->travel($delay + 1)->seconds();
        }
        $sender->run();
        $this->assertSame('dead', $delivery->refresh()->status);
        Http::assertSentCount(5);
        Http::assertSent(fn (Request $request) => $request->hasHeader('X-BPM-Delivery', $delivery->id)
            && $request->hasHeader('X-BPM-Signature', 'sha256='.hash_hmac('sha256', $request->header('X-BPM-Timestamp')[0].'.'.$request->body(), $subscription['secret'])));
        $this->as('admin')->postJson(self::ADMIN.'/webhook-deliveries/'.$delivery->id.'/retry')->assertOk()->assertJsonPath('status', 'pending');
        $sender->run();
        $this->assertSame('delivered', $delivery->refresh()->status);
    }

    public function test_confirmed_completion_cancellation_and_overdue_events_are_deduplicated(): void
    {
        $this->mock(HostResolver::class, function ($mock) {
            $mock->shouldReceive('ips')->with('receiver.example')->andReturn(['8.8.8.8']);
            $mock->shouldReceive('ownNetworks')->andReturn([]);
        });
        $this->as('admin')->postJson(self::ADMIN.'/webhook-subscriptions', [
            'name' => 'ERP', 'url' => 'https://receiver.example/events',
            'events' => WebhookSubscription::EVENTS, 'flowKeys' => ['publico'],
        ])->assertCreated();
        $account = $this->account();
        $id = $this->open($account);
        $this->engine->nextTasksOnComplete = ['sistema'];
        $this->drainOutbox();
        $task = TaskProjection::where('stage_key', 'sistema')->firstOrFail();
        $task->update(['due_at' => now()->subMinute()]);
        $outbox = app(WebhookOutbox::class);
        $outbox->recordOverdue();
        $outbox->recordOverdue();
        $this->assertSame(1, WebhookDelivery::where('event', 'task.overdue')->count());
        $this->token($account, 'complete-003')->postJson(self::PUBLIC.'/tasks/'.$task->id.'/complete',
            ['data' => ['resposta' => 'ok']])->assertAccepted();
        $this->drainOutbox();
        $instance = ProcessInstance::findOrFail($id);
        $this->engine->endProcess($instance->engine_process_instance_id, 'fim');
        app(ProjectionSync::class)->syncInstance($instance->fresh());
        $this->assertSame(1, WebhookDelivery::where('event', 'instance.completed')->count());
        $this->assertSame(2, WebhookDelivery::where('event', 'stage.completed')->count());

        $id = $this->token($account, 'public-open-002')->postJson(self::PUBLIC.'/flows/publico/instances',
            ['data' => ['item' => 'Segundo']])->assertAccepted()->json('id');
        $this->drainOutbox();
        $instance = ProcessInstance::findOrFail($id);
        $this->engine->endProcess($instance->engine_process_instance_id, null, 'cancelado');
        app(ProjectionSync::class)->syncInstance($instance->fresh());
        $this->assertSame(1, WebhookDelivery::where('event', 'instance.cancelled')->count());
    }

    public function test_delivery_rechecks_dns_and_never_calls_a_new_private_address(): void
    {
        $this->mock(HostResolver::class, function ($mock) {
            $mock->shouldReceive('ips')->with('receiver.example')->andReturn(['8.8.8.8'], ['::ffff:127.0.0.1']);
            $mock->shouldReceive('ownNetworks')->andReturn([]);
        });
        $this->as('admin')->postJson(self::ADMIN.'/webhook-subscriptions', [
            'name' => 'ERP', 'url' => 'https://receiver.example/events',
            'events' => ['instance.started'], 'flowKeys' => ['publico'],
        ])->assertCreated();
        $this->open($this->account());
        $this->drainOutbox();
        Http::fake();
        app(WebhookSender::class)->run();

        Http::assertNothingSent();
        $delivery = WebhookDelivery::sole();
        $this->assertSame('pending', $delivery->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertNull($delivery->http_status);
    }

    public function test_public_contract_is_the_documented_public_subset(): void
    {
        $this->flushHeaders();
        $public = json_decode($this->get(self::PUBLIC.'/openapi.json')->assertOk()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $root = Yaml::parseFile(base_path('openapi.yaml'));
        $this->assertCount(6, $public['paths']);
        $this->assertSame($public['paths'], array_filter($root['paths'], fn (string $key) => array_key_exists($key, $public['paths']), ARRAY_FILTER_USE_KEY));
        $this->assertSame($public['webhooks'], $root['webhooks']);
        foreach ($public['components']['schemas'] as $key => $schema) {
            $this->assertSame($schema, $root['components']['schemas'][$key]);
        }
    }

    private function account(array $overrides = []): array
    {
        return $this->as('admin')->postJson(self::ADMIN.'/service-accounts', $overrides + [
            'name' => 'Robô', 'scopes' => ServiceAccount::SCOPES, 'flowKeys' => ['publico'], 'expiresAt' => now()->addDay()->toIso8601String(),
        ])->assertCreated()->json();
    }

    private function token(array $account, string $key = 'public-open-001'): static
    {
        $this->app['auth']->forgetGuards();

        return $this->flushHeaders()->withToken($account['token'])->withHeader('Idempotency-Key', $key);
    }

    private function open(array $account): string
    {
        return $this->token($account)->postJson(self::PUBLIC.'/flows/publico/instances', [
            'data' => ['item' => 'Parafuso', 'interno' => 'segredo'],
        ])->assertAccepted()->json('id');
    }
}
