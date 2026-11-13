<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Jobs\SendTeamsNotification;
use App\Models\AuditEvent;
use App\Models\IntegrationConnection;
use App\Models\NotificationMessage;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskProjection;
use App\Models\User;
use App\Models\UserNotification;
use App\Notifications\Notifier;
use App\Notifications\TeamsNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** N08: sino (notificação interna no mesmo ponto do e-mail) e canal opcional do Teams. Nunca fala com o Teams de verdade. */
class NotificationCenterTest extends TestCase
{
    use RefreshDatabase;

    private const FLOW = 'sino';

    private const GRAPH = 'https://graph.example.test/v1.0';

    private FakeFlowable $engine;

    /** @var list<Request> */
    private array $graphSent = [];

    private int $graphStatus = 204;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        config(['bpm.integrations.allowed_hosts' => ['graph.example.test']]);
        $catalog = B::create([
            'key' => self::FLOW, 'name' => 'Fluxo do sino', 'category' => 'Teste', 'prefix' => 'SIN',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'CQ'],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::textarea('pedido', 'Pedido'), F::text('cpfSolicitante', 'CPF')]]],
                ['key' => 'avaliar', 'name' => 'Avaliar', 'type' => S::USER_TASK, 'lane' => 'SUP', 'config' => ['notifyAssignee' => ['enabled' => true, 'groupPolicy' => 'members', 'onReassign' => true]],
                    'form' => ['components' => [F::textarea('parecer', 'Parecer')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'avaliar'], ['avaliar', 'fim']],
        ], $this->dev('designer'));
        $this->engine = FakeFlowable::install();
        app(PublishService::class)->publish($catalog->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
    }

    /** Solicitação aberta por "cq"; a etapa "Avaliar" (grupo SUP) fica aberta e avisa o responsável. */
    private function open(): ProcessInstance
    {
        $this->engine->nextTasksOnStart = ['abrir'];
        $this->engine->nextTasksOnComplete = ['avaliar'];
        $this->as('cq')->withHeader('Idempotency-Key', 'k-'.Str::random(12))
            ->postJson('/api/v1/process-instances', ['flowKey' => self::FLOW, 'data' => ['pedido' => 'Segredo do formulário', 'cpfSolicitante' => '123.456.789-00']])->assertStatus(202);
        $this->drainOutbox();

        return ProcessInstance::sole();
    }

    private function enableTeams(): string
    {
        // um único fake do Graph (o FakeFlowable também usa o Http::fake): o status muda por $graphStatus e as chamadas ficam em $graphSent
        Http::fake([
            self::GRAPH.'/oauth2/token' => Http::response(['access_token' => 'tok-ficticio', 'expires_in' => 3600]),
            self::GRAPH.'/users/*/teamwork/sendActivityNotification' => function (Request $r) {
                $this->graphSent[] = $r;

                return Http::response($this->graphStatus === 204 ? '' : ['error' => 'x'], $this->graphStatus);
            },
        ]);
        $id = $this->as('admin')->postJson('/api/v1/admin/integrations/connections', [
            'key' => 'graph', 'name' => 'Microsoft Graph — mensagens do Teams', 'system' => 'Microsoft Graph', 'baseUrl' => self::GRAPH, 'environment' => 'producao',
            'authType' => 'oauth2_client_credentials', 'secret' => 'client-secret-ficticio',
            'authConfig' => ['tokenUrl' => self::GRAPH.'/oauth2/token', 'clientId' => 'bpm-client', 'scope' => 'https://graph.microsoft.com/.default'],
        ])->assertCreated()->json('id');
        IntegrationConnection::whereKey($id)->update(['enabled' => true]); // o administrador habilita a conexão no catálogo
        $this->as('admin')->putJson('/api/v1/admin/settings/teams', ['enabled' => true, 'connectionId' => $id])->assertOk();

        return $id;
    }

    public function test_the_bell_gets_the_same_recipients_as_the_email_with_only_title_type_and_reference(): void
    {
        $instance = $this->open();
        $sup = $this->dev('sup');
        $this->assertTrue(NotificationMessage::where('recipient_user_id', $sup->id)->where('event', 'task.assigned')->exists(), 'o e-mail existe');

        $list = $this->as('sup')->getJson('/api/v1/me/notifications')->assertOk()
            ->assertJsonPath('unreadCount', 1)->assertJsonPath('meta', ['page' => 1, 'perPage' => 20, 'total' => 1, 'lastPage' => 1]);
        $item = $list->json('data.0');
        $this->assertSame('task_assigned', $item['type']);
        $this->assertSame('Nova tarefa: Avaliar', $item['title']);
        $this->assertSame($instance->number.' · Fluxo do sino', $item['subtitle']);
        $task = TaskProjection::where('stage_key', 'avaliar')->sole();
        $this->assertSame(['kind' => 'task', 'taskId' => $task->id, 'instanceId' => $instance->id], $item['reference']);
        $this->assertSame('/tasks/'.$task->id, $item['url']);
        $this->assertNull($item['readAt']);
        $this->assertStringNotContainsString('Segredo do formulário', json_encode($list->json()), 'nada de dado do formulário');
        $this->assertStringNotContainsString('123.456', json_encode(UserNotification::all()->toArray()));
        $this->as('sup')->getJson('/api/v1/me/notifications/summary')->assertOk()->assertJsonPath('unreadCount', 1);
        $this->assertSame(90, (int) round(UserNotification::first()->created_at->diffInDays(UserNotification::first()->expires_at)));
        // quem não era destinatário não vê nada
        $this->as('cq')->getJson('/api/v1/me/notifications')->assertOk()->assertJsonPath('data', [])->assertJsonPath('unreadCount', 0);
    }

    public function test_mark_one_several_or_all_as_read_and_never_someone_elses(): void
    {
        $this->open();
        $sup = $this->dev('sup');
        $extra = collect(range(1, 3))->map(fn ($i) => UserNotification::create([
            'user_id' => $sup->id, 'type' => 'instance_ended', 'title' => "Solicitação encerrada $i", 'subtitle' => 'X', 'process_instance_id' => ProcessInstance::value('id'),
            'dedupe_key' => "t-$i", 'expires_at' => now()->addDays(5),
        ]));
        $this->as('sup')->getJson('/api/v1/me/notifications/summary')->assertJsonPath('unreadCount', 4);
        $this->as('sup')->getJson('/api/v1/me/notifications?status=unread&perPage=2&page=2')->assertOk()->assertJsonPath('meta.total', 4)->assertJsonPath('meta.lastPage', 2)->assertJsonCount(2, 'data');

        $this->as('sup')->postJson('/api/v1/me/notifications/read', ['ids' => [$extra[0]->id]])->assertOk()->assertJsonPath('updated', 1)->assertJsonPath('unreadCount', 3);
        $this->as('sup')->postJson('/api/v1/me/notifications/read', ['ids' => [$extra[0]->id]])->assertOk()->assertJsonPath('updated', 0);
        $this->as('cq')->postJson('/api/v1/me/notifications/read', ['ids' => [$extra[1]->id]])->assertOk()->assertJsonPath('updated', 0);
        $this->assertNull(UserNotification::find($extra[1]->id)->read_at, 'o de outra pessoa não muda');
        $this->as('sup')->postJson('/api/v1/me/notifications/read', ['all' => true])->assertOk()->assertJsonPath('updated', 3)->assertJsonPath('unreadCount', 0);
        $this->as('sup')->getJson('/api/v1/me/notifications?status=unread')->assertJsonPath('data', []);
        $this->as('sup')->getJson('/api/v1/me/notifications?status=all')->assertJsonPath('meta.total', 4);
        $this->as('sup')->postJson('/api/v1/me/notifications/read', [])->assertStatus(422);
        $this->as('sup')->postJson('/api/v1/me/notifications/read', ['ids' => [$extra[0]->id], 'all' => true])->assertStatus(422);
    }

    public function test_losing_access_to_the_request_hides_the_notification_and_the_count(): void
    {
        $instance = $this->open();
        $faturamento = $this->dev('faturamento');
        UserNotification::create(['user_id' => $faturamento->id, 'type' => 'instance_ended', 'title' => 'Solicitação encerrada', 'subtitle' => 'X', 'process_instance_id' => $instance->id, 'dedupe_key' => 'sem-acesso', 'expires_at' => now()->addDays(5)]);
        $this->as('faturamento')->getJson('/api/v1/me/notifications')->assertOk()->assertJsonPath('data', [])->assertJsonPath('unreadCount', 0)->assertJsonPath('meta.total', 0);
        $this->as('faturamento')->getJson('/api/v1/me/notifications/summary')->assertJsonPath('unreadCount', 0);
        // quem tem acesso vê
        $this->as('cq')->getJson('/api/v1/me/notifications')->assertOk();
        UserNotification::create(['user_id' => $this->dev('cq')->id, 'type' => 'instance_ended', 'title' => 'Solicitação encerrada', 'subtitle' => 'X', 'process_instance_id' => $instance->id, 'dedupe_key' => 'com-acesso', 'expires_at' => now()->addDays(5)]);
        $this->as('cq')->getJson('/api/v1/me/notifications')->assertJsonPath('unreadCount', 1)->assertJsonPath('data.0.url', '/instances/'.$instance->id);
    }

    public function test_reminder_overdue_and_cancellation_create_notifications_with_the_approved_titles(): void
    {
        $instance = $this->open();
        $task = TaskProjection::where('stage_key', 'avaliar')->sole();
        $notifier = app(Notifier::class);
        $notifier->taskDeadline($task, 'reminder');
        $notifier->taskDeadline($task, 'overdue');
        $titles = UserNotification::where('user_id', $this->dev('sup')->id)->orderBy('created_at')->pluck('title', 'type')->all();
        $this->assertSame('Lembrete de prazo: Avaliar', $titles['task_reminder']);
        $this->assertSame('Prazo vencido: Avaliar', $titles['task_overdue']);

        $instance->forceFill(['status' => ProcessInstance::CANCELLED, 'cancelled_by' => $this->dev('gestor')->id, 'cancel_reason' => 'Duplicada'])->save();
        $notifier->instanceCancelled($instance->fresh(), [$task->id]);
        $this->assertTrue(UserNotification::where('user_id', $this->dev('cq')->id)->where('type', 'instance_cancelled')->where('title', 'Solicitação cancelada')->exists());
        $this->assertTrue(UserNotification::where('user_id', $this->dev('sup')->id)->where('type', 'instance_cancelled')->exists());
        $this->assertFalse(UserNotification::where('user_id', $this->dev('gestor')->id)->exists(), 'quem cancelou não é avisado');
        // repetir o mesmo aviso não duplica
        $count = UserNotification::count();
        $notifier->instanceCancelled($instance->fresh(), [$task->id]);
        $this->assertSame($count, UserNotification::count());
    }

    public function test_expired_notifications_are_removed_by_the_routine(): void
    {
        $instance = $this->open();
        $sup = $this->dev('sup');
        UserNotification::create(['user_id' => $sup->id, 'type' => 'instance_ended', 'title' => 'Antiga', 'subtitle' => 'X', 'process_instance_id' => $instance->id, 'dedupe_key' => 'velha', 'expires_at' => now()->subDay()]);
        $this->as('sup')->getJson('/api/v1/me/notifications')->assertJsonMissing(['title' => 'Antiga']);
        Artisan::call('bpm:notification-center-expire');
        $this->assertFalse(UserNotification::where('title', 'Antiga')->exists());
        $this->assertTrue(UserNotification::where('user_id', $sup->id)->exists(), 'as recentes ficam');
    }

    public function test_teams_is_off_by_default_and_the_setting_validates_the_connection(): void
    {
        $this->as('admin')->getJson('/api/v1/admin/settings/teams')->assertOk()->assertJsonPath('status', 'disabled')->assertJsonPath('value.enabled', false)
            ->assertJsonPath('value.connection', null)->assertJsonPath('value.preview.title', 'Nova tarefa: 11 — Gerar RACF');
        $this->as('designer')->getJson('/api/v1/admin/settings/teams')->assertForbidden();
        $this->as('admin')->putJson('/api/v1/admin/settings/teams', ['enabled' => true, 'connectionId' => null])->assertStatus(422)->assertJsonPath('errors.connectionId.0', 'Escolha uma conexão ativa do catálogo, com login de aplicativo (OAuth2), que possa enviar mensagem a um usuário.');
        $this->as('admin')->putJson('/api/v1/admin/settings/teams', ['enabled' => 'sim'])->assertStatus(422);
        $this->open();
        $this->assertSame([null], UserNotification::pluck('teams_state')->unique()->values()->all(), 'desligado: nada vai ao Teams');

        $id = $this->enableTeams();
        $this->as('admin')->getJson('/api/v1/admin/settings/teams')->assertJsonPath('status', 'configured')->assertJsonPath('value.connection.id', $id)->assertJsonPath('value.eligibleConnections.0.id', $id);
        $this->assertTrue(AuditEvent::where('action', 'settings.updated')->get()->contains(fn ($e) => ($e->data['setting'] ?? null) === 'notifications.teams'));
        $this->as('admin')->putJson('/api/v1/admin/settings/teams', ['enabled' => false, 'connectionId' => $id])->assertOk()->assertJsonPath('status', 'disabled')->assertJsonPath('value.connectionId', $id);
    }

    public function test_with_teams_on_the_same_notices_also_go_to_teams_and_a_failure_never_blocks_email_or_bell(): void
    {
        $this->enableTeams();
        $sup = $this->dev('sup');
        $sup->forceFill(['entra_oid' => (string) Str::uuid()])->save();
        $this->open();
        $n = UserNotification::where('user_id', $sup->id)->firstOrFail();
        $this->assertSame('queued', $n->teams_state);
        (new SendTeamsNotification($n->id))->handle(app(TeamsNotifier::class));

        $this->assertSame('sent', $n->fresh()->teams_state);
        $this->assertCount(1, $this->graphSent);
        $body = $this->graphSent[0]->data();
        $this->assertStringContainsString('/users/'.$sup->entra_oid.'/teamwork/sendActivityNotification', $this->graphSent[0]->url());
        $this->assertSame('Nova tarefa: Avaliar', $body['topic']['value']);
        $this->assertSame('bpmNotification', $body['activityType']);
        $this->assertStringContainsString('/tasks/', $body['topic']['webUrl']);
        $this->assertStringNotContainsString('Segredo do formulário', json_encode($body), 'nenhum dado do formulário vai ao Teams');
        $this->assertSame('Bearer tok-ficticio', $this->graphSent[0]->header('Authorization')[0]);
        $this->assertTrue(AuditEvent::where('action', 'notification.teams_sent')->exists());

        // falha do Teams: o e-mail e o sino já existem; o estado e a auditoria registram
        $this->graphStatus = 403;
        $other = UserNotification::create(['user_id' => $sup->id, 'type' => 'instance_ended', 'title' => 'Solicitação encerrada', 'subtitle' => 'X', 'process_instance_id' => ProcessInstance::value('id'), 'dedupe_key' => 'falha', 'expires_at' => now()->addDays(5), 'teams_state' => 'queued']);
        (new SendTeamsNotification($other->id))->handle(app(TeamsNotifier::class));
        $this->assertSame('failed', $other->fresh()->teams_state);
        $this->assertStringContainsString('forbidden', (string) $other->fresh()->teams_error);
        $this->assertTrue(AuditEvent::where('action', 'notification.teams_failed')->exists());
        $this->assertTrue(NotificationMessage::where('recipient_user_id', $sup->id)->exists());
        $sup->forceFill(['entra_oid' => null])->save(); // o login de demonstração só vale para quem não tem conta do Entra
        $this->as('sup')->getJson('/api/v1/me/notifications/summary')->assertJsonPath('unreadCount', 2);

        // quem não tem conta do Entra: falha registrada, sem tentar a chamada
        $semOid = UserNotification::create(['user_id' => $this->dev('cq')->id, 'type' => 'instance_ended', 'title' => 'Solicitação encerrada', 'subtitle' => 'X', 'process_instance_id' => ProcessInstance::value('id'), 'dedupe_key' => 'sem-oid', 'expires_at' => now()->addDays(5), 'teams_state' => 'queued']);
        (new SendTeamsNotification($semOid->id))->handle(app(TeamsNotifier::class));
        $this->assertStringContainsString('no_entra_account', (string) $semOid->fresh()->teams_error);
    }

    public function test_the_test_message_goes_only_to_the_requester(): void
    {
        $this->as('admin')->postJson('/api/v1/admin/settings/teams/test')->assertStatus(409)->assertJsonPath('code', 'teams_disabled');
        $this->enableTeams();
        $this->as('admin')->postJson('/api/v1/admin/settings/teams/test')->assertStatus(409)->assertJsonPath('code', 'no_entra_account');
        $admin = $this->dev('admin');
        $admin->forceFill(['entra_oid' => (string) Str::uuid()])->save();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->actingAs($admin->fresh(), 'api')->postJson('/api/v1/admin/settings/teams/test')->assertOk()->assertJsonPath('ok', true)->assertJsonPath('message', 'Mensagem de teste enviada para você no Teams.');
        $this->assertCount(1, $this->graphSent);
        $this->assertStringContainsString('/users/'.$admin->entra_oid.'/', $this->graphSent[0]->url());
        $this->assertSame('Teste das notificações do BPM', $this->graphSent[0]->data()['topic']['value']);
        $this->assertStringContainsString('mensagem de teste', $this->graphSent[0]->data()['previewText']['content']);
        $this->as('designer')->postJson('/api/v1/admin/settings/teams/test')->assertForbidden();
        $this->graphStatus = 500;
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->actingAs($admin->fresh(), 'api')->postJson('/api/v1/admin/settings/teams/test')->assertOk()->assertJsonPath('ok', false);
        $this->assertInstanceOf(User::class, $admin);
    }
}
