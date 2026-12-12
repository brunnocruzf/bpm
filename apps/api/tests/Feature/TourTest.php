<?php

namespace Tests\Feature;

use App\Backup\RuntimeState;
use App\Flow\FlowBlueprint;
use App\Flow\PublishService;
use App\Models\AuditEvent;
use App\Models\NotificationMessage;
use App\Models\ProcessCatalog;
use App\Models\ProcessInstance;
use App\Models\TaskProjection;
use App\Models\TourProgress;
use App\Models\UserNotification;
use App\Tour\TourExampleService;
use App\Tour\TourService;
use Database\Seeders\Blueprints\DemoFlows;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** Tour guiado (ADR-0031): progresso por pessoa, oferta e exemplo isolado. */
class TourTest extends TestCase
{
    use RefreshDatabase;

    private FakeFlowable $engine;

    protected function setUp(): void
    {
        parent::setUp();
        config(['bpm.backup.state_dir' => sys_get_temp_dir().'/bpm-tour-'.Str::random(8)]);
        $this->seedIdentity();
        $this->engine = FakeFlowable::install();
    }

    /** Cria o exemplo da pessoa e deixa a implantação no motor terminar. */
    private function example(string $user = 'cq'): string
    {
        $this->as($user)->postJson('/api/v1/me/tour/example')->assertStatus(202);
        $this->drainOutbox();
        $res = $this->as($user)->postJson('/api/v1/me/tour/example')->assertOk();
        $this->assertSame('ready', $res->json('example.status'));

        return $res->json('example.flowKey');
    }

    private function open(string $flowKey, string $user = 'cq'): string
    {
        $this->engine->nextTasksOnStart = ['solicitar'];
        $this->engine->nextTasksOnComplete = ['avaliar'];
        $res = $this->as($user)->withHeader('Idempotency-Key', 'k-'.Str::random(12))
            ->postJson('/api/v1/process-instances', ['flowKey' => $flowKey, 'data' => ['razaoSocial' => 'Empresa Exemplo Ltda', 'cnpj' => '11.222.333/0001-81', 'categoriaFornecimento' => 'mp']])
            ->assertStatus(202);
        $this->drainOutbox();

        return $res->json('instance.id');
    }

    public function test_offer_depends_on_the_account_and_snooze_dismiss_persist_on_the_server(): void
    {
        $new = $this->as('cq')->getJson('/api/v1/me/tour')->assertOk();
        $new->assertJsonPath('state', 'not_started')->assertJsonPath('example', null)->assertJsonPath('snoozeCount', 0)->assertJsonPath('completedParts', []);
        $this->assertSame('dialog', $new->json('offer'));

        $this->dev('cq')->forceFill(['created_at' => now()->subYear()])->save();
        $this->as('cq')->getJson('/api/v1/me/tour')->assertJsonPath('offer', 'strip');

        $this->as('cq')->postJson('/api/v1/me/tour/snooze')->assertOk()->assertJsonPath('snoozeCount', 1)->assertJsonPath('offer', 'strip');
        $this->as('cq')->postJson('/api/v1/me/tour/snooze')->assertOk()->assertJsonPath('snoozeCount', 2)->assertJsonPath('offer', 'none');
        $this->as('cq')->postJson('/api/v1/me/tour/snooze')->assertOk()->assertJsonPath('snoozeCount', 2);

        $this->as('gef')->postJson('/api/v1/me/tour/dismiss')->assertOk()->assertJsonPath('state', 'dismissed')->assertJsonPath('offer', 'none');
        // outro navegador: o estado vem do servidor
        $this->as('gef')->getJson('/api/v1/me/tour')->assertJsonPath('state', 'dismissed')->assertJsonPath('offer', 'none');
        $this->as('cq')->getJson('/api/v1/me/tour')->assertJsonPath('snoozeCount', 2);
    }

    public function test_progress_is_saved_per_step_without_any_typed_text(): void
    {
        $this->as('cq')->putJson('/api/v1/me/tour/progress', ['part' => 2, 'step' => '2.4', 'completedParts' => [0]])->assertOk()
            ->assertJsonPath('state', 'in_progress')->assertJsonPath('part', 2)->assertJsonPath('step', '2.4')->assertJsonPath('completedParts', [0])->assertJsonPath('offer', 'none');
        $this->as('cq')->getJson('/api/v1/me/tour')->assertJsonPath('step', '2.4');
        $this->as('gef')->getJson('/api/v1/me/tour')->assertJsonPath('step', null); // cada pessoa tem o seu

        foreach ([
            ['part' => 4, 'step' => '1.1', 'completedParts' => []],
            ['part' => 1, 'step' => 'Meu CNPJ é 11.222.333/0001-81', 'completedParts' => []],
            ['part' => 1, 'step' => '1.1', 'completedParts' => [0, 0]],
            ['part' => 1, 'step' => '1.1', 'completedParts' => [], 'typed' => 'Empresa Exemplo Ltda'],
        ] as $bad) {
            $this->as('cq')->putJson('/api/v1/me/tour/progress', $bad)->assertStatus(422);
        }
        $this->assertStringNotContainsString('Exemplo', json_encode(TourProgress::all()->toArray()));

        $this->as('cq')->postJson('/api/v1/me/tour/reset')->assertOk()->assertJsonPath('state', 'not_started')->assertJsonPath('step', null)->assertJsonPath('snoozeCount', 0);
    }

    public function test_no_offer_in_safe_mode_or_superadmin_session(): void
    {
        $this->as('cq')->getJson('/api/v1/me/tour')->assertJsonPath('offer', 'dialog');
        // modo seguro e manutenção: a API pode nem responder, mas o cálculo da oferta nunca abre o tour
        $tour = app(TourService::class);
        foreach ([RuntimeState::SAFE, RuntimeState::MAINTENANCE] as $mode) {
            app(RuntimeState::class)->write(['mode' => $mode]);
            $this->assertSame('none', $tour->state($this->dev('cq'))['offer'], $mode);
        }
        app(RuntimeState::class)->write(['mode' => RuntimeState::NORMAL]);
        $this->as('cq')->getJson('/api/v1/me/tour')->assertJsonPath('offer', 'dialog');

        // sessão SuperAdmin (conta de emergência local)
        config(['bpm.auth.superadmin.enabled' => true, 'bpm.auth.superadmin.allowed_ips' => [], 'bpm.auth.entra.tenant_id' => null, 'bpm.auth.entra.audiences' => []]);
        $file = tempnam(sys_get_temp_dir(), 'sa');
        file_put_contents($file, "Emergencia-TMSA-2026!x\n");
        Artisan::call('bpm:superadmin', ['action' => 'set-password', '--username' => 'superadmin', '--password-file' => $file]);
        @unlink($file);
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $token = (string) $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->postJson('/api/v1/auth/superadmin/login', ['username' => 'superadmin', 'password' => 'Emergencia-TMSA-2026!x'])->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/v1/me/tour')->assertOk()->assertJsonPath('offer', 'none');
    }

    public function test_the_example_is_hidden_published_and_leaves_the_real_flow_untouched(): void
    {
        $real = FlowBlueprint::create(DemoFlows::homologacaoFornecedor(), $this->dev('designer'), false);
        app(PublishService::class)->publish($real->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
        $hash = $real->fresh()->publishedVersion->hash;
        $instancesBefore = ProcessInstance::count();

        $key = $this->example('cq');

        $catalog = ProcessCatalog::where('key', $key)->firstOrFail();
        $this->assertSame($this->dev('cq')->id, $catalog->tour_owner_id);
        $this->assertSame('Homologação de fornecedor (exemplo do tour)', $catalog->name);
        $this->assertSame(1, $catalog->publishedVersion->version);
        $this->assertSame('published', $catalog->publishedVersion->status);
        $this->assertNotNull($catalog->publishedVersion->engine_definition_id);
        $this->assertSame($hash, $real->fresh()->publishedVersion->hash, 'o HF real fica inalterado');
        $this->assertSame($instancesBefore, ProcessInstance::count());

        $keys = fn (string $user, string $url) => collect($this->as($user)->getJson($url)->assertOk()->json('data'))->pluck('key')->all();
        foreach (['cq', 'admin', 'designer'] as $user) {
            $this->assertNotContains($key, $keys($user, '/api/v1/catalog/processes'), "catálogo de $user");
            $this->assertNotContains($key, $keys($user, '/api/v1/catalog/instance-flows'));
        }
        $this->assertContains('homologacao_fornecedor', $keys('admin', '/api/v1/catalog/processes'));

        $this->as('cq')->getJson("/api/v1/flows/$key")->assertOk()->assertJsonPath('flow.tourExample', true);
        foreach (['admin', 'designer', 'gef'] as $other) {
            $this->as($other)->getJson("/api/v1/flows/$key")->assertNotFound();
        }
        $this->as('cq')->getJson('/api/v1/me/tour')->assertJsonPath('example.status', 'ready')->assertJsonPath('example.flowKey', $key)->assertJsonPath('example.canDesign', false);
        $this->as('designer')->postJson('/api/v1/me/tour/example')->assertStatus(202)->assertJsonPath('example.canDesign', true);
        $this->assertSame(2, ProcessCatalog::whereNotNull('tour_owner_id')->count(), 'um exemplo por pessoa');
        $this->assertSame($key, $this->as('cq')->postJson('/api/v1/me/tour/example')->assertOk()->json('example.flowKey'), 'idempotente');
    }

    public function test_the_owner_runs_the_example_in_every_stage_and_nobody_else_sees_it(): void
    {
        $key = $this->example('cq');
        $instanceId = $this->open($key);
        $instance = ProcessInstance::findOrFail($instanceId);

        $this->assertTrue($instance->is_test);
        $this->assertSame('HF-T0001', $instance->number);
        $this->assertSame(ProcessInstance::RUNNING, $instance->status);

        // Minhas tarefas e Acompanhar: só o dono, com o selo
        $tasks = $this->as('cq')->getJson('/api/v1/tasks?scope=mine')->assertOk()->json('data');
        $this->assertCount(1, $tasks);
        $this->assertSame('avaliar', $tasks[0]['stageKey']);
        $this->assertTrue($tasks[0]['tourExample']);
        $this->assertTrue($tasks[0]['canWork']);
        $this->assertSame('QUALIDADE', $tasks[0]['candidateGroup']);
        $this->assertCount(1, $this->as('cq')->getJson('/api/v1/tasks?scope=groups')->json('data'));
        $list = $this->as('cq')->getJson('/api/v1/process-instances')->assertOk()->json('data');
        $this->assertSame([[$instanceId, true]], array_map(fn ($i) => [$i['id'], $i['tourExample']], $list));
        $this->as('cq')->getJson("/api/v1/process-instances/$instanceId")->assertOk()->assertJsonPath('tourExample', true);

        // nenhuma outra pessoa a vê, nem quem é do grupo da etapa, nem administradores
        foreach (['qualidade', 'admin', 'gef', 'designer'] as $other) {
            $this->assertCount(0, $this->as($other)->getJson('/api/v1/tasks?scope=mine')->json('data'), "tarefas de $other");
            $this->assertCount(0, $this->as($other)->getJson('/api/v1/tasks?scope=groups')->json('data'));
            $this->assertCount(0, $this->as($other)->getJson('/api/v1/process-instances')->json('data'), "solicitações de $other");
            $this->as($other)->getJson("/api/v1/process-instances/$instanceId")->assertNotFound();
        }
        $task = TaskProjection::where('stage_key', 'avaliar')->firstOrFail();
        $this->as('qualidade')->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => ['aprovado' => 'sim', 'parecer' => 'ok']])->assertStatus(404);

        // contadores, métricas e relatórios só com dado real
        $this->as('admin')->getJson('/api/v1/process-instances/metrics')->assertOk();
        $this->assertSame(0, ProcessInstance::real()->count());
        $this->assertSame(0, $this->as('cq')->getJson('/api/v1/session/summary')->json('tasks.open') ?? 0);

        // o dono conclui "Avaliar documentação" sem ser do grupo Qualidade
        $this->assertFalse($this->dev('cq')->inGroup('QUALIDADE'));
        $this->engine->nextTasksOnComplete = [];
        $this->as('cq')->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => ['aprovado' => 'sim', 'parecer' => 'Documentos conferidos']])->assertStatus(202);
        $this->drainOutbox();
        $this->assertSame(TaskProjection::COMPLETED, $task->fresh()->status);
        $event = AuditEvent::where('action', 'task.completed')->where('entity_id', $task->id)->firstOrFail();
        $this->assertTrue($event->data['actedAsTester']);
        $this->assertTrue($event->data['tour']);
    }

    public function test_nothing_leaves_the_system_and_the_bell_is_only_the_owners(): void
    {
        $key = $this->example('cq');
        $instanceId = $this->open($key);
        $this->drainNotifications();

        $this->assertSame(0, NotificationMessage::where('process_instance_id', $instanceId)->whereNotIn('state', [NotificationMessage::SKIPPED])->count(), 'nenhum e-mail na fila');
        foreach (NotificationMessage::where('process_instance_id', $instanceId)->get() as $message) {
            $this->assertSame('tour_example', $message->error_code);
            $this->assertSame($this->dev('cq')->id, $message->recipient_user_id);
        }
        $this->assertSame(0, UserNotification::where('process_instance_id', $instanceId)->where('user_id', '!=', $this->dev('cq')->id)->count());
        $this->assertSame(0, UserNotification::where('process_instance_id', $instanceId)->whereNotNull('teams_state')->count(), 'nada vai ao Teams');
    }

    public function test_the_example_cannot_be_published_and_the_designer_edits_it_through_the_normal_routes(): void
    {
        $key = $this->example('publisher'); // quem desenha e publica
        $this->as('publisher')->postJson("/api/v1/definitions/$key/versions", ['sessionId' => self::EDIT_SESSION])->assertCreated();
        $this->takeEdit($key, 2, 'publisher');
        $this->as('publisher')->postJson("/api/v1/definitions/$key/versions/2/publish")->assertStatus(409)->assertJsonPath('code', 'tour_example_no_publish');
        $this->as('admin')->postJson("/api/v1/definitions/$key/versions/2/publish")->assertNotFound();
        $this->assertSame(1, ProcessCatalog::where('key', $key)->firstOrFail()->publishedVersion->version, 'a v1 da Parte 2 não muda');
    }

    public function test_removing_the_example_deletes_flow_and_requests_but_the_audit_stays_and_it_can_be_recreated(): void
    {
        $key = $this->example('cq');
        $instanceId = $this->open($key);
        $this->as('cq')->getJson('/api/v1/me/tour')->assertJsonPath('example.instanceNumber', 'HF-T0001')->assertJsonPath('example.instanceId', $instanceId);

        $this->as('qualidade')->deleteJson('/api/v1/me/tour/example')->assertNotFound(); // só o próprio
        $this->as('cq')->deleteJson('/api/v1/me/tour/example')->assertNoContent();

        $this->assertNull(ProcessCatalog::where('key', $key)->first());
        $this->assertSame(0, ProcessInstance::count());
        $this->assertSame(0, TaskProjection::count());
        $this->assertSame(0, DB::table('form_submission')->count());
        $this->assertSame(1, AuditEvent::where('action', 'tour.example_created')->count());
        $this->assertSame(1, AuditEvent::where('action', 'tour.example_removed')->count());
        $this->assertGreaterThan(0, AuditEvent::where('action', 'instance.created')->count(), 'a auditoria é append-only');
        $this->as('cq')->getJson('/api/v1/me/tour')->assertJsonPath('example.status', 'missing')->assertJsonPath('example.flowKey', null);
        $this->as('cq')->deleteJson('/api/v1/me/tour/example')->assertNotFound();

        // retomada segura: recria sem erro e a numeração própria recomeça
        $again = $this->example('cq');
        $this->assertSame('HF-T0001', ProcessInstance::findOrFail($this->open($again))->number);
    }

    public function test_finishing_the_tour_or_resetting_removes_the_example_and_cleanup_removes_unused_ones(): void
    {
        $this->example('cq');
        $this->as('cq')->putJson('/api/v1/me/tour/progress', ['part' => 3, 'step' => '3.1', 'completedParts' => [0, 1, 2]])->assertOk()->assertJsonPath('example.status', 'ready');
        $this->as('cq')->putJson('/api/v1/me/tour/progress', ['part' => 3, 'step' => '3.12', 'completedParts' => [0, 1, 2, 3], 'finished' => true])->assertOk()
            ->assertJsonPath('state', 'completed')->assertJsonPath('example', null)->assertJsonPath('offer', 'none');
        $this->assertSame(0, ProcessCatalog::whereNotNull('tour_owner_id')->count());
        $this->assertSame(1, AuditEvent::where('action', 'tour.example_removed')->count());

        $this->example('cq'); // "Refazer" depois de concluir recria sem erro
        $this->as('cq')->postJson('/api/v1/me/tour/reset')->assertOk()->assertJsonPath('example', null)->assertJsonPath('state', 'not_started');
        $this->assertSame(0, ProcessCatalog::whereNotNull('tour_owner_id')->count());

        $this->example('cq');
        $this->example('gef');
        TourProgress::where('user_id', $this->dev('cq')->id)->update(['example_used_at' => now()->subDays(15)]);
        TourProgress::where('user_id', $this->dev('gef')->id)->update(['example_used_at' => now()->subDays(13)]);
        $this->assertSame(1, app(TourExampleService::class)->cleanup());
        $this->assertSame([$this->dev('gef')->id], ProcessCatalog::whereNotNull('tour_owner_id')->pluck('tour_owner_id')->all());
        $this->as('cq')->getJson('/api/v1/me/tour')->assertJsonPath('example.status', 'missing');
    }

    public function test_only_the_owner_can_start_the_example(): void
    {
        $key = $this->example('cq');
        $this->engine->nextTasksOnStart = ['solicitar'];
        $this->as('gef')->withHeader('Idempotency-Key', 'k-'.Str::random(12))->postJson('/api/v1/process-instances', ['flowKey' => $key, 'data' => ['razaoSocial' => 'X', 'cnpj' => '1', 'categoriaFornecimento' => 'mp']])->assertNotFound();
        $this->assertSame(0, ProcessInstance::count());
    }

    public function test_the_owner_runs_the_whole_example_without_the_initiator_or_task_worker_roles(): void
    {
        $admin = $this->dev('admin');
        $this->assertFalse($admin->hasRole('initiator'));
        $this->assertFalse($admin->hasRole('task_worker'));
        $key = $this->example('admin');
        $instanceId = $this->open($key, 'admin');

        $task = collect($this->as('admin')->getJson('/api/v1/tasks?scope=mine')->assertOk()->json('data'))->firstWhere('stageKey', 'avaliar');
        $this->assertTrue($task['canWork']);
        $this->assertCount(1, $this->as('admin')->getJson('/api/v1/process-instances')->json('data'));
        $this->as('admin')->getJson("/api/v1/process-instances/$instanceId")->assertOk()->assertJsonPath('tourExample', true);
        $this->engine->nextTasksOnComplete = [];
        $this->as('admin')->postJson("/api/v1/tasks/{$task['id']}/complete", ['data' => ['aprovado' => 'nao', 'parecer' => 'Faltou certidão']])->assertStatus(202);

        // o papel não vale fora do exemplo: o mesmo perfil não abre fluxo real
        $real = FlowBlueprint::create(DemoFlows::homologacaoFornecedor(), $this->dev('designer'), false);
        app(PublishService::class)->publish($real->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
        $this->as('admin')->withHeader('Idempotency-Key', 'k-'.Str::random(12))->postJson('/api/v1/process-instances', ['flowKey' => 'homologacao_fornecedor', 'data' => []])->assertForbidden();
    }

    public function test_two_people_open_the_example_with_the_same_number_and_real_numbers_stay_unique(): void
    {
        $first = $this->open($this->example('cq'), 'cq');
        $second = $this->open($this->example('gef'), 'gef');
        $this->assertSame(['HF-T0001', 'HF-T0001'], [ProcessInstance::findOrFail($first)->number, ProcessInstance::findOrFail($second)->number]);
        $this->assertNotSame($first, $second);

        // "Refazer": remover e abrir de novo não colide com ninguém e volta ao número 1
        $this->as('cq')->deleteJson('/api/v1/me/tour/example')->assertNoContent();
        $again = $this->open($this->example('cq'), 'cq');
        $this->assertSame('HF-T0001', ProcessInstance::findOrFail($again)->number);
        $this->assertSame(2, ProcessInstance::where('number', 'HF-T0001')->count());

        // a numeração oficial continua única no banco
        $real = FlowBlueprint::create(DemoFlows::homologacaoFornecedor(), $this->dev('designer'), false);
        app(PublishService::class)->publish($real->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
        $realId = $this->open('homologacao_fornecedor', 'cq');
        $copy = ProcessInstance::findOrFail($realId)->replicate();
        $this->expectException(QueryException::class);
        $copy->save();
    }
}
