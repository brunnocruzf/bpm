<?php

namespace Tests\Feature;

use App\Events\UserNotificationCreated;
use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Models\Tenant;
use App\Models\UserNotification;
use App\Realtime\Credentials;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** ADR-0028: a notificação nova do sino avisa o navegador por WebSocket (Reverb). Nunca fala com um Reverb de verdade. */
class RealtimeNotificationTest extends TestCase
{
    use RefreshDatabase;

    private const FLOW = 'tempo-real';

    private FakeFlowable $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $catalog = B::create([
            'key' => self::FLOW, 'name' => 'Fluxo em tempo real', 'category' => 'Teste', 'prefix' => 'TRL',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'CQ'],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::textarea('pedido', 'Pedido')]]],
                ['key' => 'avaliar', 'name' => 'Avaliar', 'type' => S::USER_TASK, 'lane' => 'SUP', 'config' => ['notifyAssignee' => ['enabled' => true, 'groupPolicy' => 'members']],
                    'form' => ['components' => [F::textarea('parecer', 'Parecer')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'avaliar'], ['avaliar', 'fim']],
        ], $this->dev('designer'));
        $this->engine = FakeFlowable::install();
        app(PublishService::class)->publish($catalog->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
    }

    /** Liga o tempo real como o Compose faz (driver reverb + BPM_REALTIME_ENABLED) e refaz o broadcaster já resolvido no boot. */
    private function enableRealtime(): void
    {
        config(['bpm.realtime.enabled' => true, 'broadcasting.default' => 'reverb']);
        $manager = app(BroadcastManager::class);
        $manager->purge('null');
        $manager->purge('reverb');
        require base_path('routes/channels.php'); // os canais foram registrados no broadcaster "null" durante o boot
    }

    private function open(): ProcessInstance
    {
        $this->engine->nextTasksOnStart = ['abrir'];
        $this->engine->nextTasksOnComplete = ['avaliar'];
        $this->as('cq')->withHeader('Idempotency-Key', 'k-'.Str::random(12))
            ->postJson('/api/v1/process-instances', ['flowKey' => self::FLOW, 'data' => ['pedido' => 'Segredo do formulário']])->assertStatus(202);
        $this->drainOutbox();

        return ProcessInstance::sole();
    }

    public function test_a_new_bell_notification_is_broadcast_to_its_owner_with_only_the_id(): void
    {
        $this->enableRealtime();
        Queue::fake();

        $this->open();

        $sup = $this->dev('sup');
        $notification = UserNotification::where('user_id', $sup->id)->sole();
        Queue::assertPushedOn('notifications', BroadcastEvent::class, function (BroadcastEvent $job) use ($sup, $notification) {
            $event = $job->event;

            return $event instanceof UserNotificationCreated
                && array_map(fn ($c) => $c->name, $event->broadcastOn()) === ['private-users.'.$sup->id]
                && $event->broadcastAs() === 'notification.created'
                && $event->broadcastWith() === ['id' => $notification->id];
        });
        // só o supervisor era destinatário: ninguém mais é avisado
        Queue::assertPushed(BroadcastEvent::class, 1);
    }

    public function test_nothing_is_published_while_realtime_is_off(): void
    {
        Queue::fake();

        $this->open();

        $this->assertTrue(UserNotification::where('user_id', $this->dev('sup')->id)->exists(), 'o sino continua sendo criado');
        Queue::assertNotPushed(BroadcastEvent::class);
    }

    public function test_only_the_owner_can_sign_the_private_channel(): void
    {
        $this->enableRealtime();
        $sup = $this->dev('sup');
        $channel = 'private-users.'.$sup->id;

        $res = $this->as('sup')->postJson('/api/v1/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel])->assertOk();
        $expected = config('broadcasting.connections.reverb.key').':'.hash_hmac('sha256', '1234.5678:'.$channel, config('broadcasting.connections.reverb.secret'));
        $this->assertSame($expected, $res->json('auth'), 'assinatura do protocolo Pusher com o segredo derivado do APP_KEY');

        $this->as('cq')->postJson('/api/v1/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel])->assertForbidden();
        $this->as('sup')->postJson('/api/v1/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-users.'.$this->dev('cq')->id])->assertForbidden();
    }

    public function test_the_channel_signature_requires_a_login(): void
    {
        $this->enableRealtime();
        $this->flushHeaders();

        $this->postJson('/api/v1/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-users.'.$this->dev('sup')->id])->assertUnauthorized();
    }

    public function test_with_multi_tenancy_the_channel_carries_the_tenant_and_the_old_name_stops_working(): void
    {
        $this->enableRealtime();
        $tenant = Tenant::query()->whereRaw('lower(slug) = ?', [strtolower((string) config('bpm.organization.key'))])->firstOrFail();
        $tenant->domains()->create(['hostname' => 'localhost', 'status' => 'active', 'is_primary' => true]);
        $other = Tenant::create(['slug' => 'outro', 'name' => 'Outro', 'status' => 'active']);
        $id = $this->dev('sup')->id;
        config(['bpm.tenancy.enabled' => 'true']);
        $auth = fn (string $channel) => $this->as('sup')->postJson('/api/v1/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel]);

        $this->assertSame("tenants.{$tenant->id}.users.{$id}", $this->as('sup')->getJson('/api/v1/me')->assertOk()->json('realtime.channel'));
        $auth("private-tenants.{$tenant->id}.users.{$id}")->assertOk();
        $auth("private-users.{$id}")->assertForbidden();
        $auth("private-tenants.{$other->id}.users.{$id}")->assertForbidden();
    }

    public function test_me_tells_the_browser_where_to_connect_only_when_realtime_is_on(): void
    {
        $this->as('sup')->getJson('/api/v1/me')->assertOk()->assertJsonPath('realtime', null);

        $this->enableRealtime();
        $me = $this->as('sup')->getJson('/api/v1/me')->assertOk();
        // channel: nome do canal privado a assinar (users.{id} com a multiempresa desligada)
        $this->assertSame(['key' => config('broadcasting.connections.reverb.key'), 'path' => '/ws', 'channel' => 'users.'.$me->json('id')], $me->json('realtime'));
        $this->assertStringNotContainsString((string) config('broadcasting.connections.reverb.secret'), json_encode($me->json()), 'o segredo nunca vai ao navegador');
    }

    public function test_credentials_come_from_the_app_key_and_the_secret_differs_from_the_public_key(): void
    {
        $appKey = (string) config('app.key');
        $this->assertSame(20, strlen(Credentials::key($appKey)));
        $this->assertSame(32, strlen(Credentials::secret($appKey)));
        $this->assertNotSame(Credentials::key($appKey), Credentials::secret($appKey));
        $this->assertNotSame(Credentials::key($appKey), Credentials::key('base64:outra-organizacao'), 'cada organização, as suas credenciais');
        // a API (publica/assina) e o Reverb (confere) precisam enxergar as mesmas credenciais
        $this->assertSame(config('broadcasting.connections.reverb.key'), config('reverb.apps.apps.0.key'));
        $this->assertSame(config('broadcasting.connections.reverb.secret'), config('reverb.apps.apps.0.secret'));
        $this->assertSame(config('broadcasting.connections.reverb.app_id'), config('reverb.apps.apps.0.app_id'));
        $this->assertSame(Credentials::key($appKey), config('reverb.apps.apps.0.key'));
        // REVERB_APP_* explícito tem preferência (Reverb compartilhado)
        $this->assertSame('chave-fixa', Credentials::key($appKey, 'chave-fixa'));
        $this->assertSame(Credentials::key($appKey), Credentials::key($appKey, ''));
    }
}
