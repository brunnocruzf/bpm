<?php

namespace App\Notifications;

use App\Jobs\SendTeamsNotification;
use App\Models\NotificationMessage;
use App\Models\ProcessInstance;
use App\Models\TaskProjection;
use App\Models\User;
use App\Models\UserNotification;
use App\Runtime\StageVisibility;
use Throwable;

/**
 * Notificação interna (sino) e Teams, criadas no mesmo ponto em que o Notifier cria o e-mail, com os mesmos destinatários.
 * Guarda só título, tipo e referência (nada de dados do formulário) e expira em BPM_NOTIFICATION_CENTER_DAYS (90).
 *
 * M15 (preferência por canal e de lembretes de cada pessoa) ainda não existe: quando existir, é aqui que se decide, por pessoa,
 * se a notificação vira sino, Teams ou os dois. Hoje vale para todos, e o Teams é uma chave da organização.
 */
class InAppNotifier
{
    public const TYPES = [
        'task.assigned' => 'task_assigned',
        'task.reminder_sent' => 'task_reminder',
        'task.overdue_notified' => 'task_overdue',
        'task.escalated' => 'task_escalated',
        'instance.cancelled' => 'instance_cancelled',
        'instance.ended' => 'instance_ended',
        'instance.comment_mentioned' => 'instance_comment_mentioned',
    ];

    /** Tipos que não vêm de um e-mail (títulos próprios). A coluna `type` aceita 40 caracteres: um teste confere todos. */
    public const DIRECT_TYPES = [
        'task_reassigned', 'task_passed', 'task_returned', 'instance_commented', 'approval_decided', 'approval_cancelled', 'comment_hidden',
        'integration_failed', 'instance_waiting_fix', 'call_flow_failed',
        'docflow_review_requested', 'docflow_review_decided',
    ];

    public function __construct(private readonly TeamsNotifier $teams) {}

    /**
     * A falha aqui nunca impede o e-mail: o chamador só ignora o resultado.
     *
     * @param  string|null  $type  tipo explícito (ex.: task_reassigned); senão deriva do evento do e-mail
     */
    public function fromMessage(NotificationMessage $message, ?string $type = null): ?UserNotification
    {
        try {
            return $this->create($message, $type);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Sino (e Teams) com título próprio, sem depender de um e-mail: a tarefa passada por um colega (M13)
     * avisa no sino mesmo com o e-mail da etapa desligado.
     */
    public function direct(string $userId, string $type, string $title, string $instanceId, ?string $taskId, string $dedupeKey): ?UserNotification
    {
        try {
            return $this->store($userId, $type, $instanceId, $taskId, $dedupeKey, $title);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Sino (e Teams) ligado a um documento de processo (N37): usa `definition_version_id`
     * sem exigir solicitação; a visibilidade é revalidada na central de notificações.
     */
    public function directForDocFlow(string $userId, string $type, string $title, string $subtitle, string $definitionVersionId, string $dedupeKey): ?UserNotification
    {
        try {
            $user = User::find($userId);
            if (! $user || $user->is_active === false || $user->account_enabled === false) {
                return null;
            }
            $key = 'n:'.$user->id.':'.(strlen($dedupeKey) > 150 ? hash('sha256', $dedupeKey) : $dedupeKey);
            if ($existing = UserNotification::where('dedupe_key', $key)->first()) {
                return $existing;
            }
            $notification = UserNotification::create([
                'user_id' => $user->id,
                'type' => $type,
                'title' => mb_substr($title, 0, 200),
                'subtitle' => mb_strimwidth($subtitle, 0, 300, '…', 'UTF-8'),
                'process_instance_id' => null,
                'task_projection_id' => null,
                'definition_version_id' => $definitionVersionId,
                'dedupe_key' => $key,
                'expires_at' => now('UTC')->addDays(max(1, (int) config('bpm.notifications.center_days', 90))),
                'teams_state' => $this->teams->enabled() ? 'queued' : null,
            ]);
            if ($notification->teams_state === 'queued') {
                SendTeamsNotification::dispatch($notification->id)->onQueue('notifications')->afterCommit();
            }

            return $notification;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private function create(NotificationMessage $message, ?string $type): ?UserNotification
    {
        $type ??= self::TYPES[$message->event] ?? null;
        if (! $type || ! $message->recipient_user_id || ! $message->process_instance_id || $message->test_original !== null) {
            return null; // sem pessoa, sem referência ou e-mail de teste de rascunho
        }

        return $this->store($message->recipient_user_id, $type, $message->process_instance_id, $message->task_projection_id, (string) ($message->idempotency_key ?: $message->id));
    }

    private function store(string $userId, string $type, string $instanceId, ?string $taskId, string $raw, ?string $title = null): ?UserNotification
    {
        $user = User::find($userId);
        if (! $user || $user->is_active === false) {
            return null;
        }
        $instance = ProcessInstance::with('catalog')->find($instanceId);
        $task = $taskId ? TaskProjection::find($taskId) : null;
        // teste de rascunho: nada de sino; exemplo do tour (ADR-0031): só o sino do dono, sem Teams
        $tour = $instance?->catalog?->isTourExample() ?? false;
        if (! $instance || ($instance->is_test && ! $tour)) {
            return null;
        }
        if ($task && ! StageVisibility::isVisible($user, $instance, $task->stage_key)) {
            return null; // ADR-0029: etapa restrita não vira sino nem Teams para quem não a vê
        }
        $key = 'n:'.$user->id.':'.(strlen($raw) > 150 ? hash('sha256', $raw) : $raw);
        if ($existing = UserNotification::where('dedupe_key', $key)->first()) {
            return $existing;
        }
        $stage = $task->name ?? '';
        $notification = UserNotification::create([
            'user_id' => $user->id, 'type' => $type, 'title' => mb_substr($title ?? $this->title($type, $stage), 0, 200),
            'subtitle' => mb_substr($instance->number.' · '.($instance->catalog->name ?? ''), 0, 300),
            'process_instance_id' => $instance->id, 'task_projection_id' => $task?->id, 'dedupe_key' => $key,
            'expires_at' => now('UTC')->addDays(max(1, (int) config('bpm.notifications.center_days', 90))),
            'teams_state' => $this->teams->enabled() && ! $tour ? 'queued' : null,
        ]);
        if ($notification->teams_state === 'queued') {
            SendTeamsNotification::dispatch($notification->id)->onQueue('notifications')->afterCommit();
        }

        return $notification;
    }

    private function title(string $type, string $stage): string
    {
        return match ($type) {
            'task_assigned' => 'Nova tarefa: '.$stage,
            'task_reassigned' => 'Tarefa atribuída a você: '.$stage,
            'task_reminder' => 'Lembrete de prazo: '.$stage,
            'task_overdue' => 'Prazo vencido: '.$stage,
            'task_escalated' => 'Tarefa escalonada por prazo: '.$stage,
            'instance_cancelled' => 'Solicitação cancelada',
            'instance_ended' => 'Solicitação encerrada',
            'instance_comment_mentioned' => 'Mencionou você',
            'instance_commented' => 'Novo comentário',
            'approval_decided' => 'Aprovação concluída: '.$stage,
            'approval_cancelled' => 'Decisão já tomada: '.$stage,
            'comment_hidden' => 'Seu comentário foi ocultado',
            'integration_failed' => 'Integração falhou: '.$stage,
            'instance_waiting_fix' => 'Solicitação aguardando uma correção',
            'call_flow_failed' => 'Fluxo chamado não terminou: '.$stage,
            'migration_finished' => 'Migração de versão',
            'draft_taken' => 'Edição do rascunho assumida',
            'docflow_review_requested' => 'Revisão aguardando aprovação',
            'docflow_review_decided' => 'Decisão sobre sua revisão',
            default => 'Notificação',
        };
    }
}
