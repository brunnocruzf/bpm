<?php

namespace App\Notifications;

use App\Jobs\SendNotification;
use App\Models\BpmGroup;
use App\Models\DraftTest;
use App\Models\InstanceComment;
use App\Models\NotificationMessage;
use App\Models\ProcessInstance;
use App\Models\ReportJob;
use App\Models\ReportSchedule;
use App\Models\ReportScheduleRun;
use App\Models\TaskProjection;
use App\Models\User;
use App\Settings\SettingsRepository;
use App\Settings\Types\BrandingSettings;
use App\Settings\Types\EmailSettings;
use App\Support\AuditLogger;
use App\Support\Correlation;
use Illuminate\Support\Facades\Crypt;

/**
 * Enfileira notificações em notification_outbox (na transação local corrente) com chave de
 * idempotência; o envio é sempre assíncrono (fila "notifications"), nunca bloqueia a submissão.
 * Notificação não é mecanismo de autorização: o link leva ao sistema, que valida o acesso.
 */
class Notifier
{
    public function __construct(
        private readonly RecipientResolver $recipients,
        private readonly SettingsRepository $settings,
        private readonly InAppNotifier $inApp,
    ) {}

    /** E-mail de convite/reset: o conteúdo com token fica cifrado no outbox. */
    public function localIdentityLink(User $user, string $event, string $subject, string $url): NotificationMessage
    {
        $provider = $this->settings->value(app(EmailSettings::class))['provider'] ?? 'disabled';
        $canSend = $user->email !== null && $provider !== 'disabled';
        $message = NotificationMessage::create([
            'idempotency_key' => $event.':'.$user->id.':'.Correlation::id(),
            'event' => $event, 'recipient' => 'user:'.$user->id, 'recipient_user_id' => $user->id,
            'recipient_address' => $user->email, 'recipient_name' => $user->name,
            'subject' => mb_substr($subject, 0, 200),
            'body' => Crypt::encryptString("Use o link abaixo em até 60 minutos. Ele pode ser utilizado uma única vez.\n\n".$url),
            'state' => $canSend ? NotificationMessage::QUEUED : NotificationMessage::SKIPPED,
            'error_code' => $user->email ? ($canSend ? null : 'provider_disabled') : 'no_recipient',
            'available_at' => now(), 'correlation_id' => Correlation::id(), 'max_attempts' => 1,
        ]);
        AuditLogger::record($message->state === NotificationMessage::SKIPPED ? 'notification.skipped' : 'notification.queued', 'notification', $message->id,
            ['event' => $event, 'recipient' => $message->recipient, 'code' => $message->error_code]);
        if ($message->state === NotificationMessage::QUEUED) {
            SendNotification::dispatch($message->id)->onQueue('notifications')->afterCommit();
        }

        return $message;
    }

    /**
     * Etapa recebeu uma tarefa (criada pelo engine — já confirmada — ou reatribuída).
     * Envia somente se a etapa de DESTINO habilitou "Enviar e-mail ao responsável".
     *
     * @return list<NotificationMessage>
     */
    public function taskAssigned(TaskProjection $task, string $reason = 'created', ?string $causationId = null): array
    {
        $stage = $task->stage;
        $cfg = (array) ($stage?->configValue('notifyAssignee') ?? []);
        if (! $stage || empty($cfg['enabled'])) {
            return [];
        }
        if (in_array($reason, ['reassigned', 'passed'], true) && empty($cfg['onReassign'])) {
            return [];
        }
        $instance = $task->instance()->with('catalog')->first();
        if (! $instance) {
            return [];
        }
        $recipients = $this->recipients->forTask($task, (string) ($cfg['groupPolicy'] ?? 'members'), $reason === 'created' ? null : $task->assignee_id);
        // passagem pelo responsável (M13): cada passagem avisa de novo, mesmo quando a tarefa volta a quem já a teve
        $baseKey = match ($reason) {
            'passed' => "task.passed:{$causationId}",
            'returned' => "task.returned:{$task->id}", // tarefa nova da etapa reaberta (M09)
            default => "task.assigned:{$instance->id}:{$task->id}",
        };
        if ($recipients === []) {
            return [$this->enqueue([
                'idempotency_key' => "$baseKey:none",
                'event' => 'task.assigned', 'recipient' => 'none', 'recipient_address' => null, 'recipient_name' => null,
                'subject' => 'Sem destinatário elegível', 'body' => '', 'state' => NotificationMessage::SKIPPED,
                'error_code' => 'no_recipient', 'process_instance_id' => $instance->id, 'task_projection_id' => $task->id,
            ], $causationId)];
        }

        $group = $task->candidate_group ? (BpmGroup::where('key', $task->candidate_group)->value('name') ?? $task->candidate_group) : 'Responsável direto';
        $vars = [
            'organizacao' => $this->brand()['orgName'],
            'fluxo' => $instance->catalog->name,
            'protocolo' => $instance->number,
            'etapa' => $task->name,
            'grupo' => $group,
            'prazo' => $task->due_at ? $task->due_at->setTimezone((string) config('bpm.sequences.timezone'))->format('d/m/Y H:i') : 'não definido',
            'link' => $this->url("/tasks/{$task->id}"),
        ];
        $template = NotificationTemplate::validate($cfg['subject'] ?? null, $cfg['body'] ?? null);

        $out = [];
        foreach ($recipients as $r) {
            $vars['responsavel'] = $r['name'];
            $out[] = $this->enqueue([
                'idempotency_key' => "$baseKey:{$r['key']}",
                'event' => 'task.assigned',
                'recipient' => $r['key'],
                'recipient_user_id' => $r['userId'],
                'recipient_address' => $r['address'],
                'recipient_name' => $r['name'],
                'subject' => NotificationTemplate::render($template['subject'], $vars, true),
                'body' => NotificationTemplate::render($template['body'], $vars),
                'process_instance_id' => $instance->id,
                'task_projection_id' => $task->id,
                '_bell' => match ($reason) {
                    'reassigned' => 'task_reassigned', 'passed', 'returned' => false, default => null
                }, // passed e returned: o sino sai em taskPassed e taskReturned
            ], $causationId);
        }

        return $out;
    }

    /**
     * M09: etapa reaberta por devolução. O sino "Tarefa devolvida: {etapa}" vai sempre a quem a recebe (a pessoa que a
     * concluiu antes ou o grupo); o e-mail segue a etapa ("Enviar e-mail ao responsável").
     */
    public function taskReturned(TaskProjection $task, string $eventId): void
    {
        foreach ($this->recipients->forTask($task) as $r) {
            if ($r['userId'] ?? null) {
                $this->inApp->direct($r['userId'], 'task_returned', 'Tarefa devolvida: '.$task->name, $task->process_instance_id, $task->id, 'task.returned:'.$task->id);
            }
        }
        $this->taskAssigned($task, 'returned', $eventId);
    }

    /**
     * M13: o colega que recebe a tarefa sempre tem o sino (e o Teams, quando ligado) "Tarefa passada a você por {nome}";
     * o e-mail segue a etapa, como na reatribuição ("Enviar e-mail ao responsável" com "também ao reatribuir").
     */
    public function taskPassed(TaskProjection $task, User $from, string $eventId): void
    {
        $this->inApp->direct((string) $task->assignee_id, 'task_passed', 'Tarefa passada a você por '.$from->name.': '.$task->name,
            $task->process_instance_id, $task->id, 'task.passed:'.$eventId);
        $this->taskAssigned($task, 'passed', $eventId);
    }

    public function instanceCommentMentioned(ProcessInstance $instance, InstanceComment $comment, User $from, User $recipient): void
    {
        $this->enqueue([
            'idempotency_key' => 'instance.comment.mentioned:'.$comment->id.':'.$recipient->id,
            'event' => 'instance.comment_mentioned',
            'recipient' => 'user:'.$recipient->id,
            'recipient_user_id' => $recipient->id,
            'recipient_address' => $recipient->email,
            'recipient_name' => $recipient->name,
            'subject' => $from->name.' mencionou você',
            'body' => 'Você foi mencionado por '.$from->name.' na solicitação '.$instance->number.'. Consulte: '.$this->url('/instances/'.$instance->id),
            'process_instance_id' => $instance->id,
        ]);
    }

    /** Enfileira lembrete ou aviso de vencimento sem incluir dados do formulário. */
    public function taskDeadline(TaskProjection $task, string $kind): void
    {
        $instance = $task->instance()->with('catalog')->first();
        if (! $instance) {
            return;
        }
        // M15: aplicar a preferência de canal e de lembretes do destinatário neste ponto.
        $recipients = $this->recipients->forTask($task);
        $isOverdue = $kind === 'overdue';
        $vars = ['responsavel' => '', 'protocolo' => $instance->number, 'fluxo' => $instance->catalog->name, 'etapa' => $task->name,
            'prazo' => $task->due_at?->setTimezone((string) config('bpm.sequences.timezone'))->format('d/m/Y H:i') ?? 'data não disponível', 'link' => $this->url("/tasks/{$task->id}")];
        $subjectTemplate = ($isOverdue ? 'Prazo vencido: ' : 'Lembrete de prazo: ').'{{etapa}} — {{protocolo}}';
        $bodyTemplate = $isOverdue
            ? 'Olá, {{responsavel}}. O prazo da tarefa da solicitação {{protocolo}} ({{fluxo}}), na etapa {{etapa}}, venceu em {{prazo}}. Consulte a tarefa: {{link}}'
            : 'Olá, {{responsavel}}. A tarefa da solicitação {{protocolo}} ({{fluxo}}), na etapa {{etapa}}, vence em {{prazo}}. Consulte a tarefa: {{link}}';
        foreach ($recipients as $recipient) {
            $vars['responsavel'] = $recipient['name'];
            $this->enqueue([
                'idempotency_key' => "task.deadline:{$kind}:{$task->id}:v{$task->row_version}:{$recipient['key']}",
                'event' => $isOverdue ? 'task.overdue_notified' : 'task.reminder_sent',
                'recipient' => $recipient['key'], 'recipient_user_id' => $recipient['userId'],
                'recipient_address' => $recipient['address'], 'recipient_name' => $recipient['name'],
                'subject' => NotificationTemplate::render($subjectTemplate, $vars, true), 'body' => NotificationTemplate::render($bodyTemplate, $vars),
                'process_instance_id' => $instance->id, 'task_projection_id' => $task->id,
            ]);
        }
    }

    /** Aviso de escalonamento N03; nenhum dado do formulário entra no e-mail. */
    public function taskEscalation(TaskProjection $task, int $level, ?string $groupKey = null, ?User $user = null): void
    {
        $task->loadMissing('instance.catalog', 'stage', 'assignee.manager');
        $instance = $task->instance;
        if (! $instance) {
            return;
        }
        $link = $this->url("/tasks/{$task->id}");
        $subject = "Escalonamento do prazo: {$task->name} — {$instance->number}";
        $deliver = function (string $recipient, ?string $name, ?string $address, ?string $userId) use ($task, $instance, $level, $subject, $link): void {
            $active = $address !== null && $address !== '';
            $body = 'Olá, '.($name ?: 'equipe').". O prazo da tarefa da solicitação {$instance->number} ({$instance->catalog->name}), na etapa {$task->name}, venceu. Este aviso foi enviado conforme a regra de escalonamento. Consulte a tarefa: {$link}";
            $this->enqueue([
                'idempotency_key' => "task.escalation:{$task->id}:{$level}:{$recipient}", 'event' => 'task.escalated',
                'recipient' => $recipient, 'recipient_user_id' => $userId, 'recipient_address' => $address,
                'recipient_name' => $name, 'subject' => $subject, 'body' => $body,
                'state' => $active ? NotificationMessage::QUEUED : NotificationMessage::SKIPPED,
                'error_code' => $active ? null : 'no_recipient', 'process_instance_id' => $instance->id, 'task_projection_id' => $task->id,
            ]);
        };
        if ($user) {
            $deliver('user:'.$user->id, $user->name, $user->email, $user->id);
        } elseif ($groupKey) {
            $this->toGroup($groupKey, 'task.escalated', $subject,
                "Olá, equipe. O prazo da tarefa da solicitação {$instance->number} ({$instance->catalog->name}), na etapa {$task->name}, venceu. Este aviso foi enviado conforme a regra de escalonamento. Consulte a tarefa: {$link}",
                $instance->id, "task.escalation:{$task->id}:{$level}:group:{$groupKey}");
        }
    }

    /** @param list<string> $groups */
    public function stageCompleted(TaskProjection $task, array $groups): void
    {
        $instance = $task->instance;
        foreach ($groups as $group) {
            $this->toGroup(
                $group,
                'stage.completed',
                "[{$this->brand()['orgName']}] {$instance->number}: etapa \"{$task->name}\" concluída",
                "A etapa \"{$task->name}\" da solicitação {$instance->number} ({$instance->catalog->name}) foi concluída.\n\nAcompanhe (login necessário): ".$this->url("/instances/{$instance->id}"),
                $instance->id,
                "stage.completed:{$task->id}:group:$group",
            );
        }
    }

    /** @param list<string> $groups */
    public function instanceEnded(ProcessInstance $instance, array $groups): void
    {
        $subject = "[{$this->brand()['orgName']}] {$instance->number} encerrada";
        $body = "A solicitação {$instance->number} ({$instance->catalog->name}) foi encerrada.\n\nConsulte (login necessário): ".$this->url("/instances/{$instance->id}");
        foreach ($groups as $group) {
            $this->toGroup($group, 'instance.ended', $subject, $body, $instance->id, "instance.ended:{$instance->id}:group:$group");
        }
        if ($instance->cancelled_by !== null) {
            return; // cancelada no BPM: o solicitante já recebeu o e-mail do cancelamento, com o motivo
        }
        $requester = User::find($instance->requester_id);
        $active = $requester && $requester->is_active !== false && $requester->email;
        $this->enqueue([
            'idempotency_key' => "instance.ended:{$instance->id}:user:{$instance->requester_id}",
            'event' => 'instance.ended', 'recipient' => 'user:'.$instance->requester_id, 'recipient_user_id' => $instance->requester_id,
            'recipient_address' => $active ? $requester->email : null, 'recipient_name' => $requester?->name,
            'subject' => $subject, 'body' => $body, 'state' => $active ? NotificationMessage::QUEUED : NotificationMessage::SKIPPED,
            'error_code' => $active ? null : 'no_recipient', 'process_instance_id' => $instance->id,
        ]);
    }

    /**
     * Solicitação cancelada (N01): avisa o solicitante e os responsáveis das etapas que estavam abertas, menos quem cancelou.
     *
     * @param  list<string>  $openTaskIds
     */
    public function instanceCancelled(ProcessInstance $instance, array $openTaskIds): void
    {
        $instance->loadMissing('catalog');
        $by = User::find($instance->cancelled_by);
        $subject = "[{$this->brand()['orgName']}] {$instance->number} cancelada";
        $body = "A solicitação {$instance->number} ({$instance->catalog->name}) foi cancelada por ".($by->name ?? 'um usuário').".\n\n"
            ."Motivo: {$instance->cancel_reason}\n\nAs etapas em aberto foram encerradas e não precisam mais ser feitas.\n\n"
            .'Consulte (login necessário): '.$this->url("/instances/{$instance->id}");

        $recipients = [];
        $requester = User::find($instance->requester_id);
        if ($requester) {
            $recipients['user:'.$requester->id] = ['key' => 'user:'.$requester->id, 'userId' => $requester->id, 'address' => $requester->is_active !== false ? $requester->email : null, 'name' => $requester->name];
        }
        foreach (TaskProjection::whereIn('id', $openTaskIds)->get() as $task) {
            foreach ($this->recipients->forTask($task) as $r) {
                $recipients[$r['key']] ??= $r;
            }
        }
        unset($recipients['user:'.$instance->cancelled_by]);

        foreach ($recipients as $r) {
            $this->enqueue([
                'idempotency_key' => "instance.cancelled:{$instance->id}:{$r['key']}",
                'event' => 'instance.cancelled', 'recipient' => $r['key'], 'recipient_user_id' => $r['userId'] ?? null,
                'recipient_address' => $r['address'], 'recipient_name' => $r['name'],
                'subject' => mb_substr($subject, 0, 200), 'body' => $body,
                'state' => $r['address'] ? NotificationMessage::QUEUED : NotificationMessage::SKIPPED,
                'error_code' => $r['address'] ? null : 'no_recipient', 'process_instance_id' => $instance->id,
            ]);
        }
    }

    public function toGroup(string $groupKey, string $event, string $subject, string $body, ?string $instanceId, ?string $key = null): void
    {
        $group = BpmGroup::where('key', $groupKey)->first();
        $this->enqueue([
            'idempotency_key' => $key,
            'event' => $event,
            'recipient' => 'group:'.$groupKey,
            'recipient_address' => $group?->email,
            'recipient_name' => $group?->name,
            'subject' => mb_substr($subject, 0, 200),
            'body' => $body,
            'state' => $group?->email ? NotificationMessage::QUEUED : NotificationMessage::SKIPPED,
            'error_code' => $group?->email ? null : 'no_recipient',
            'process_instance_id' => $instanceId,
        ]);
    }

    /**
     * M16: relatório agendado pronto. Só o link (quem abre entra com a própria conta); nada do conteúdo vai no e-mail.
     */
    public function scheduledReport(ReportJob $job, ReportScheduleRun $run, User $user): NotificationMessage
    {
        $schedule = $run->schedule;
        $tz = (string) config('bpm.sequences.timezone');
        $from = $run->period_from->format('d/m');
        $to = $run->period_to->format('d/m/Y');
        $label = ReportSchedule::PERIODS[$schedule->period] ?? '';
        $subject = '['.$this->brand()['orgName'].'] '.$schedule->name.' — '.($schedule->period === 'previous_week' ? 'semana de ' : '')."$from a $to";
        $body = "O relatório {$schedule->name}, com o período {$run->period_from->format('d/m/Y')} a $to ($label), está pronto.\n\n"
            ."Por segurança, o arquivo não vai anexado: abra pelo link e entre com a sua conta. Você vê só o que tem permissão de ver.\n\n"
            .'Abrir relatório: '.$this->url("/reports?job={$job->id}")
            .($job->expires_at ? "\nO arquivo fica disponível até ".$job->expires_at->setTimezone($tz)->format('d/m/Y H:i').'.' : '')
            ."\n\nVocê recebe este e-mail porque {$schedule->created_by_name} incluiu você neste agendamento.";

        return $this->enqueue([
            'idempotency_key' => "report.scheduled:{$job->id}", 'event' => 'report.scheduled', 'recipient' => 'user:'.$user->id,
            'recipient_user_id' => $user->id, 'recipient_address' => $user->email, 'recipient_name' => $user->name,
            'subject' => mb_substr($subject, 0, 200), 'body' => $body,
            'state' => $user->email ? NotificationMessage::QUEUED : NotificationMessage::SKIPPED, 'error_code' => $user->email ? null : 'no_recipient',
        ]);
    }

    /** Alerta operacional para administradores ativos (credencial inválida, trava de segurança...). */
    public function adminAlert(string $key, string $subject, string $body): void
    {
        $admins = User::where('is_active', true)->whereNotNull('email')->get()->filter(fn (User $u) => $u->isAdmin());
        foreach ($admins as $admin) {
            $this->enqueue([
                'idempotency_key' => "alert:$key:user:{$admin->id}", 'event' => 'admin.alert', 'recipient' => 'user:'.$admin->id,
                'recipient_user_id' => $admin->id, 'recipient_address' => $admin->email, 'recipient_name' => $admin->name,
                'subject' => mb_substr($subject, 0, 200), 'body' => $body,
            ]);
        }
    }

    /** E-mail de teste para o endereço informado pelo administrador (ambiente de teste). */
    public function testEmail(string $address, User $by, string $subject, string $body): NotificationMessage
    {
        $message = $this->enqueue([
            'idempotency_key' => 'test:'.Correlation::id().':'.substr(hash('sha256', strtolower($address)), 0, 16),
            'event' => 'email.test', 'recipient' => 'test', 'recipient_address' => strtolower($address), 'recipient_name' => null,
            'subject' => mb_substr($subject, 0, 200), 'body' => $body, 'max_attempts' => 1,
        ]);
        AuditLogger::record('notification.test_sent', 'notification', $message->id, ['provider' => $this->settings->value(app(EmailSettings::class))['provider']], null, $by);

        return $message;
    }

    /** @param array<string,mixed> $attrs */
    private function enqueue(array $attrs, ?string $causationId = null): NotificationMessage
    {
        $key = $attrs['idempotency_key'] ?? null;
        if ($key && ($existing = NotificationMessage::where('idempotency_key', $key)->first())) {
            return $existing; // mesma instância + tarefa + destinatário + tipo: não duplica
        }
        $bell = $attrs['_bell'] ?? null; // tipo explícito da notificação interna (N08); não é coluna do outbox
        unset($attrs['_bell']);
        if (! empty($attrs['process_instance_id']) && ProcessInstance::whereKey($attrs['process_instance_id'])->where('is_test', true)->exists()) {
            $attrs = $this->toTester($attrs);
        }
        $message = NotificationMessage::create([
            'channel' => 'mail',
            'state' => NotificationMessage::QUEUED,
            'available_at' => now(),
            'correlation_id' => Correlation::id(),
            'causation_id' => $causationId,
            'max_attempts' => (int) config('bpm.mail.max_attempts', 6),
            ...$attrs,
        ]);
        AuditLogger::record($message->state === NotificationMessage::SKIPPED ? 'notification.skipped' : 'notification.queued', 'notification', $message->id,
            ['event' => $message->event, 'recipient' => $message->recipient, 'code' => $message->error_code], $message->process_instance_id,
            context: ['task_id' => $message->task_projection_id, 'idempotency_key' => $key, 'outbox_id' => $message->id, 'causation_id' => $causationId]);
        if ($message->state === NotificationMessage::QUEUED) {
            SendNotification::dispatch($message->id)->onQueue('notifications')->afterCommit();
        }
        // sino e Teams: mesmos destinatários, mesmo ponto; o e-mail não depende deles
        if ($bell !== false) {
            $this->inApp->fromMessage($message, $bell);
        }

        return $message;
    }

    /** @return array<string,mixed> */
    private function brand(): array
    {
        return $this->settings->value(app(BrandingSettings::class));
    }

    /**
     * "o grupo GEF (3 pessoas)", o nome da pessoa ou "quem for responsável pela etapa".
     *
     * @param  array<string,mixed>  $original
     */
    public static function recipientLabel(array $original): string
    {
        $recipient = (string) ($original['recipient'] ?? '');
        if (str_starts_with($recipient, 'group:')) {
            $key = substr($recipient, 6);
            $group = BpmGroup::where('key', $key)->first();
            $members = User::where('is_active', '!=', false)->get(['groups'])->filter(fn (User $u) => in_array($key, (array) $u->groups, true))->count();

            return 'o grupo '.($group->name ?? $key).($members ? ' ('.$members.' '.($members === 1 ? 'pessoa' : 'pessoas').')' : '');
        }

        return $original['name'] ?? 'quem for responsável pela etapa';
    }

    /**
     * "Testar rascunho": o e-mail nunca vai aos destinatários reais. Vai só ao testador, com "[TESTE] " no assunto e os
     * links apontando para a tela do teste; quem receberia na vida real fica em test_original para a linha do tempo.
     *
     * @param  array<string,mixed>  $attrs
     * @return array<string,mixed>
     */
    private function toTester(array $attrs): array
    {
        $test = DraftTest::with('user', 'catalog')->where('process_instance_id', $attrs['process_instance_id'])->first();
        $tester = $test?->user;
        $original = [
            'recipient' => $attrs['recipient'] ?? null, 'address' => $attrs['recipient_address'] ?? null,
            'name' => $attrs['recipient_name'] ?? null, 'subject' => $attrs['subject'] ?? null,
            'state' => $attrs['state'] ?? null, 'errorCode' => $attrs['error_code'] ?? null,
        ];
        // o texto que a pessoa lê: nunca o destino técnico ("group:GEF")
        $original['label'] = self::recipientLabel($original);
        $wouldGo = $original['address'] && $original['state'] !== NotificationMessage::SKIPPED
            ? 'Na vida real ele iria para: '.$original['label'].' <'.$original['address'].'>.'
            : 'Na vida real ele não iria para ninguém: '.(str_starts_with((string) $original['recipient'], 'group:') ? $original['label'].' não tem e-mail cadastrado.' : 'a etapa não tem responsável com e-mail.');
        $original['summary'] = $wouldGo;
        $link = $test ? $this->url('/flows/'.$test->catalog->key.'/tests/'.$test->id) : null;
        $body = (string) ($attrs['body'] ?? '');
        if ($link) {
            $body = (string) preg_replace('~'.preg_quote($this->url(''), '~').'/(tasks|instances)/[0-9a-f-]{36}~i', $link, $body);
        }
        $active = $tester && $tester->is_active !== false && $tester->email;

        return [
            ...$attrs,
            'idempotency_key' => isset($attrs['idempotency_key']) ? 'test:'.$attrs['idempotency_key'] : null,
            'recipient' => $tester ? 'user:'.$tester->id : 'tester',
            'recipient_user_id' => $tester?->id,
            'recipient_address' => $active ? $tester->email : null,
            'recipient_name' => $tester?->name,
            'subject' => mb_substr(str_starts_with((string) ($attrs['subject'] ?? ''), '[TESTE]') ? (string) $attrs['subject'] : '[TESTE] '.($attrs['subject'] ?? ''), 0, 200),
            'body' => 'Este e-mail é de um teste de rascunho. '.$wouldGo."\n\n".$body,
            'state' => $active ? NotificationMessage::QUEUED : NotificationMessage::SKIPPED,
            'error_code' => $active ? null : 'no_recipient',
            'test_original' => $original,
        ];
    }

    private function url(string $path): string
    {
        return rtrim((string) config('app.frontend_url', config('app.url')), '/').$path;
    }
}
