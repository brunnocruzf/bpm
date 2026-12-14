<?php

namespace Tests\Feature;

use App\Engine\EngineCommandProcessor;
use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Models\EngineCommand;
use App\Models\NotificationMessage;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskProjection;
use App\Models\UserNotification;
use App\Notifications\InAppNotifier;
use App\Notifications\Notifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** Avisos que antes aconteciam em silêncio: menção a si mesmo, comentário, integração parada, fluxo chamado e migração. */
class NotificationsCompleteTest extends TestCase
{
    use RefreshDatabase;

    private ProcessInstance $instance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $engine = FakeFlowable::install();
        $catalog = B::create([
            'key' => 'avisos', 'name' => 'Avisos', 'category' => 'Teste', 'prefix' => 'AVI',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('item', 'Item')]]],
                ['key' => 'analisar', 'name' => 'Analisar', 'type' => S::USER_TASK, 'lane' => 'GEF', 'form' => ['components' => [F::text('parecer', 'Parecer')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'analisar'], ['analisar', 'fim']],
        ], $this->dev('designer'));
        app(PublishService::class)->publish($catalog->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
        $engine->nextTasksOnStart = ['abrir'];
        $engine->nextTasksOnComplete = ['analisar'];
        $this->as('cq')->withHeader('Idempotency-Key', 'k-'.Str::random(12))->postJson('/api/v1/process-instances', ['flowKey' => 'avisos', 'data' => ['item' => 'Parafuso SEGREDO']])->assertStatus(202);
        $this->drainOutbox();
        $this->instance = ProcessInstance::firstOrFail();
    }

    private function comment(string $as, string $body, array $mentions = [])
    {
        return $this->as($as)->postJson("/api/v1/process-instances/{$this->instance->id}/comments", ['body' => $body, 'mentionedUserIds' => $mentions]);
    }

    /** @return list<string> */
    private function bell(string $type): array
    {
        return UserNotification::where('type', $type)->pluck('user_id')->all();
    }

    public function test_mentioning_yourself_rings_the_bell_without_email(): void
    {
        $cq = $this->dev('cq');

        $this->comment('cq', 'Lembrete para mim', [$cq->id])->assertCreated();

        $this->assertSame([$cq->id], $this->bell('instance_comment_mentioned'));
        $this->assertSame('Você se mencionou em '.$this->instance->number, UserNotification::where('type', 'instance_comment_mentioned')->value('title'));
        $this->assertSame(0, NotificationMessage::where('event', 'instance.comment_mentioned')->count());
    }

    public function test_mentioning_someone_else_sends_email_and_bell_once(): void
    {
        $admin = $this->dev('admin');

        $this->comment('cq', 'Veja isto, @Ana', [$admin->id])->assertCreated();

        $this->assertSame([$admin->id], $this->bell('instance_comment_mentioned'));
        $mail = NotificationMessage::where('event', 'instance.comment_mentioned')->sole();
        $this->assertSame($admin->id, $mail->recipient_user_id);
        $this->assertStringNotContainsString('SEGREDO', $mail->subject.$mail->body);
    }

    public function test_a_comment_without_mention_rings_the_requester_and_whoever_holds_the_task_but_not_the_group(): void
    {
        $gef = $this->dev('gef');
        $task = TaskProjection::where('stage_key', 'analisar')->sole();
        // tarefa só de grupo: o solicitante recebe, o grupo não
        $this->comment('admin', 'Comentário 1')->assertCreated();
        $this->assertSame([$this->dev('cq')->id], $this->bell('instance_commented'));

        // com a tarefa assumida por uma pessoa, ela passa a receber; o autor nunca
        $this->as('gef')->postJson("/api/v1/tasks/{$task->id}/claim")->assertOk();
        $this->comment('admin', 'Comentário 2')->assertCreated();
        $ids = UserNotification::where('type', 'instance_commented')->where('title', 'Ana Administradora comentou em '.$this->instance->number)->pluck('user_id')->all();
        $this->assertEqualsCanonicalizing([$this->dev('cq')->id, $this->dev('cq')->id, $gef->id], $ids);

        // quem escreve não se avisa; quem foi mencionado recebe só o aviso de menção
        $this->comment('gef', 'Comentário 3', [$this->dev('cq')->id])->assertCreated();
        $this->assertSame([$this->dev('cq')->id], $this->bell('instance_comment_mentioned'));
        $this->assertNotContains($gef->id, UserNotification::where('title', 'like', '%Gabriel%comentou%')->pluck('user_id')->all());
        $this->assertSame(0, NotificationMessage::where('event', 'instance.commented')->count(), 'comentário sem menção é só sino');
        $this->assertSame(0, NotificationMessage::where('subject', 'like', '%comentou%')->count());
    }

    public function test_hiding_a_comment_tells_its_author_by_bell(): void
    {
        $id = $this->comment('cq', 'Texto')->assertCreated()->json('comment.id');

        $this->as('admin')->postJson("/api/v1/process-instances/{$this->instance->id}/comments/$id/hide", ['reason' => 'Contém dado pessoal.'])->assertOk();

        $this->assertSame([$this->dev('cq')->id], $this->bell('comment_hidden'));
        $this->assertSame('Seu comentário em '.$this->instance->number.' foi ocultado', UserNotification::where('type', 'comment_hidden')->value('title'));
        $this->assertStringNotContainsString('pessoal', (string) UserNotification::where('type', 'comment_hidden')->value('title'));
    }

    public function test_stuck_integration_reaches_admins_and_the_publisher_and_the_requester_by_bell_only(): void
    {
        $notifier = app(Notifier::class);

        $notifier->integrationStuck($this->instance, 'Consultar AX', 'command:abc');
        $notifier->integrationStuck($this->instance, 'Consultar AX', 'command:abc'); // mesma chave: nada novo

        $title = 'Integração falhou em '.$this->instance->number.': Consultar AX';
        $team = [$this->dev('admin')->id, $this->dev('gestor')->id, $this->dev('publisher')->id];
        $this->assertEqualsCanonicalizing(array_filter($team, fn ($id) => in_array($id, $this->bell('integration_failed'), true)), $this->bell('integration_failed'));
        $this->assertContains($this->dev('admin')->id, $this->bell('integration_failed'));
        $this->assertContains($this->dev('publisher')->id, $this->bell('integration_failed'));
        $this->assertCount(count($this->bell('integration_failed')), array_unique($this->bell('integration_failed')));
        $mails = NotificationMessage::where('event', 'integration.failed')->get();
        $this->assertEqualsCanonicalizing($this->bell('integration_failed'), $mails->pluck('recipient_user_id')->all());
        $this->assertSame([$title], $mails->pluck('subject')->unique()->values()->all());
        $this->assertStringNotContainsString('SEGREDO', $mails->pluck('body')->implode(' '));

        // o solicitante só recebe o sino, sem detalhe técnico e sem e-mail
        $this->assertSame([$this->dev('cq')->id], $this->bell('instance_waiting_fix'));
        $this->assertSame('Sua solicitação '.$this->instance->number.' está aguardando uma correção', UserNotification::where('type', 'instance_waiting_fix')->value('title'));
        $this->assertNotContains($this->dev('cq')->id, $mails->pluck('recipient_user_id')->all());
    }

    public function test_a_failed_or_stuck_engine_command_warns_once_per_command(): void
    {
        $processor = app(EngineCommandProcessor::class);
        $command = fn (int $attempts) => EngineCommand::create([
            'idempotency_key' => 'k-'.Str::random(10), 'command' => EngineCommand::COMPLETE, 'process_instance_id' => $this->instance->id,
            'payload' => [], 'state' => EngineCommand::SENDING, 'attempts' => $attempts, 'available_at' => now(), 'correlation_id' => (string) Str::uuid(),
        ]);
        $call = fn (string $method, array $args) => (new \ReflectionMethod($processor, $method))->invoke($processor, ...$args);

        $first = $command(1);
        $call('markAmbiguous', [$first, new \RuntimeException('timeout')]); // 1ª tentativa: ainda pode se resolver sozinha
        $this->assertSame(0, UserNotification::where('type', 'integration_failed')->count());

        $third = $command(3);
        $call('markAmbiguous', [$third, new \RuntimeException('timeout')]);
        $call('markAmbiguous', [$third->fresh(), new \RuntimeException('timeout')]); // repetida: mesma chave
        $failed = $command(10);
        $call('fail', [$failed, 'Limite de tentativas']);

        $this->assertSame(2, NotificationMessage::where('event', 'integration.failed')->where('recipient_user_id', $this->dev('admin')->id)->count(), 'um aviso por comando');
        $this->assertSame(2, UserNotification::where('type', 'instance_waiting_fix')->where('user_id', $this->dev('cq')->id)->count());
        $this->assertStringNotContainsString('Limite de tentativas', NotificationMessage::where('event', 'integration.failed')->pluck('body')->implode(' '), 'sem detalhe técnico no texto');
    }

    public function test_a_test_instance_never_rings_the_bell(): void
    {
        $this->instance->forceFill(['is_test' => true])->saveQuietly();

        app(Notifier::class)->integrationStuck($this->instance, 'Consultar AX', 'command:t');
        $this->comment('cq', 'x')->assertStatus(404);

        $this->assertSame(0, UserNotification::count());
    }

    public function test_called_flow_failure_reaches_the_mother_requester_and_process_admins(): void
    {
        $notifier = app(Notifier::class);

        $notifier->callFlowFailed($this->instance, 'Chamar homologação', 'link:1');
        $notifier->callFlowFailed($this->instance, 'Chamar homologação', 'link:1');

        $recipients = $this->bell('call_flow_failed');
        $this->assertEqualsCanonicalizing([$this->dev('cq')->id, $this->dev('gestor')->id], array_values(array_intersect($recipients, [$this->dev('cq')->id, $this->dev('gestor')->id])));
        $this->assertNotContains($this->dev('gef')->id, $recipients);
        $this->assertSame('Fluxo chamado não terminou: Chamar homologação', UserNotification::where('type', 'call_flow_failed')->value('title'));
        $this->assertEqualsCanonicalizing($recipients, NotificationMessage::where('event', 'call_flow.failed')->pluck('recipient_user_id')->all());
    }

    public function test_every_bell_type_fits_the_column(): void
    {
        // o sino da menção falhava no PostgreSQL por passar de 24 caracteres; o SQLite não impõe o limite, então o teste confere
        // todos os tipos do InAppNotifier contra o tamanho declarado da coluna
        $types = [...array_values(InAppNotifier::TYPES), ...InAppNotifier::DIRECT_TYPES];
        $column = collect(Schema::getColumns('user_notification'))->firstWhere('name', 'type');
        $limit = preg_match('/((d+))/', (string) $column['type'], $m) === 1 ? (int) $m[1] : 40;
        foreach ($types as $type) {
            $this->assertLessThanOrEqual(40, strlen($type), $type);
            $this->assertLessThanOrEqual($limit, strlen($type), "$type não cabe na coluna type($limit)");
        }
        $this->assertContains('instance_comment_mentioned', $types);
    }

    public function test_the_notifier_skips_inactive_people_and_records_a_skipped_email_when_there_is_no_address(): void
    {
        $gef = $this->dev('gef');
        $gef->forceFill(['email' => null])->saveQuietly();
        $inactive = $this->dev('sup');
        $inactive->forceFill(['is_active' => false])->saveQuietly();

        app(Notifier::class)->notifyUsers([$gef->id, $inactive->id], 'integration_failed', 'Teste', $this->instance->id, null, 'chave:1', ['event' => 'integration.failed', 'subject' => 'S', 'body' => 'B']);

        $this->assertSame([$gef->id], $this->bell('integration_failed'));
        $mail = NotificationMessage::where('recipient_user_id', $gef->id)->sole();
        $this->assertSame([NotificationMessage::SKIPPED, 'no_recipient'], [$mail->state, $mail->error_code]);
        $this->assertSame(0, NotificationMessage::where('recipient_user_id', $inactive->id)->count());
    }
}
