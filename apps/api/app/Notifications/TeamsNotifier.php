<?php

namespace App\Notifications;

use App\Integrations\IntegrationUnavailable;
use App\Integrations\Rest\RestCaller;
use App\Models\IntegrationConnection;
use App\Models\ProcessDefinitionVersion;
use App\Models\User;
use App\Models\UserNotification;
use App\Settings\SettingsRepository;
use App\Settings\Types\TeamsSettings;
use App\Support\AuditLogger;
use App\Support\Masker;
use Throwable;

/**
 * Canal opcional do Teams (N08): mensagem ao usuário pela conexão escolhida no catálogo de integrações.
 *
 * Contrato usado (Microsoft Graph, permissão de aplicativo TeamsActivity.Send): POST /users/{oid}/teamwork/sendActivityNotification,
 * com tópico de texto e link para o BPM. O tipo de atividade (BPM_TEAMS_ACTIVITY_TYPE) e os parâmetros `titulo` e `detalhe`
 * precisam existir no manifesto do aplicativo do Teams da organização. A mensagem leva só título, tipo e link: nunca dado de formulário.
 * Falha aqui nunca impede o e-mail nem o sino; fica no estado da notificação e na auditoria.
 */
class TeamsNotifier
{
    public const TRANSIENT = ['timeout', 'connection_failed', 'throttled', 'provider_error'];

    public function __construct(private readonly SettingsRepository $settings, private readonly RestCaller $caller) {}

    public function connection(): ?IntegrationConnection
    {
        $value = $this->settings->value(new TeamsSettings);

        return ! empty($value['enabled']) && ! empty($value['connectionId']) ? IntegrationConnection::find($value['connectionId']) : null;
    }

    public function enabled(): bool
    {
        return $this->connection() !== null;
    }

    /** @return 'sent'|'failed'|'retry' */
    public function deliver(UserNotification $n, bool $lastAttempt): string
    {
        $connection = $this->connection();
        $user = User::find($n->user_id);
        if (! $connection || ! $user || ! $user->entra_oid) {
            return $this->fail($n, $user && ! $user->entra_oid ? 'no_entra_account' : 'not_configured', $user && ! $user->entra_oid ? 'A pessoa não tem conta do Entra ID.' : 'Teams desligado ou conexão indisponível.');
        }
        try {
            $this->send($connection, $user, $n->title, (string) $n->subtitle, $this->link($n));
        } catch (IntegrationUnavailable $e) {
            if (in_array($e->reason, self::TRANSIENT, true) && ! $lastAttempt) {
                return 'retry';
            }

            return $this->fail($n, $e->reason, $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return $this->fail($n, 'error', Masker::error($e));
        }
        $n->update(['teams_state' => 'sent', 'teams_error' => null, 'teams_sent_at' => now('UTC')]);
        AuditLogger::record('notification.teams_sent', 'user_notification', $n->id, ['type' => $n->type], $n->process_instance_id);

        return 'sent';
    }

    /** Mensagem de teste, só para quem pediu. @return array{ok:bool,message:string} */
    public function sendTest(User $by): array
    {
        $connection = $this->connection();
        if (! $connection) {
            return ['ok' => false, 'message' => 'Ligue o Teams e escolha uma conexão antes de testar.'];
        }
        try {
            $this->send($connection, $by, 'Teste das notificações do BPM', 'Esta é uma mensagem de teste. Nenhuma tarefa foi criada.', $this->url('/'));
        } catch (IntegrationUnavailable $e) {
            AuditLogger::record('notification.teams_failed', 'integration_connection', $connection->id, ['code' => $e->reason, 'test' => true], null, $by);

            return ['ok' => false, 'message' => $e->getMessage()];
        }
        AuditLogger::record('notification.teams_test', 'integration_connection', $connection->id, [], null, $by);

        return ['ok' => true, 'message' => 'Mensagem de teste enviada para você no Teams.'];
    }

    private function send(IntegrationConnection $connection, User $user, string $title, string $detail, string $link): void
    {
        if (! $user->entra_oid || ! preg_match('/^[0-9a-f-]{36}$/i', (string) $user->entra_oid)) {
            throw new IntegrationUnavailable('Sua conta não está ligada ao Entra ID, então não dá para receber mensagens no Teams.', 'no_entra_account');
        }
        $this->caller->sendJson($connection, 'POST', '/users/'.$user->entra_oid.'/teamwork/sendActivityNotification', [
            'topic' => ['source' => 'text', 'value' => mb_substr($title, 0, 120), 'webUrl' => $link],
            'activityType' => (string) config('bpm.teams.activity_type', 'bpmNotification'),
            'previewText' => ['content' => mb_substr($detail !== '' ? $detail : $title, 0, 150)],
            'templateParameters' => [['name' => 'titulo', 'value' => $title], ['name' => 'detalhe', 'value' => $detail]],
        ]);
    }

    /** @return 'failed' */
    private function fail(UserNotification $n, string $code, string $message): string
    {
        $n->update(['teams_state' => 'failed', 'teams_error' => mb_substr($code.': '.$message, 0, 200)]);
        AuditLogger::record('notification.teams_failed', 'user_notification', $n->id, ['type' => $n->type, 'code' => $code], $n->process_instance_id, outcome: 'failure');

        return 'failed';
    }

    private function link(UserNotification $n): string
    {
        if ($n->definition_version_id !== null) {
            $version = ProcessDefinitionVersion::with('catalog')->find($n->definition_version_id);
            if ($version?->catalog?->isDocumentation()) {
                $revisions = in_array($n->type, ['docflow_review_requested', 'docflow_review_decided'], true);

                return $this->url('/doc-flows/'.$version->catalog->key.($revisions ? '?tab=revisoes' : ''));
            }
            if ($version?->catalog) {
                return $this->url('/flows/'.$version->catalog->key.'/edit');
            }
        }

        return $this->url($n->task_projection_id ? '/tasks/'.$n->task_projection_id : '/instances/'.$n->process_instance_id);
    }

    private function url(string $path): string
    {
        return rtrim((string) config('app.frontend_url', config('app.url')), '/').$path;
    }
}
