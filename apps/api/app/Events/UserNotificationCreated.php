<?php

namespace App\Events;

use App\Models\UserNotification;
use App\Tenancy\TenantChannel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Avisa o navegador da pessoa que chegou uma notificação nova no sino (ADR-0028).
 *
 * O evento leva só o identificador: título, destino e contagem continuam vindo de GET me/notifications, que confere
 * o acesso à solicitação. A notificação nunca é mecanismo de autorização, nem no canal em tempo real.
 *
 * Disparado pelo próprio modelo (UserNotification::$dispatchesEvents) para valer em qualquer ponto que crie o sino.
 * Vai pela fila "notifications" e só depois do commit: uma falha de rede no Reverb não desfaz nem atrasa o sino.
 */
class UserNotificationCreated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    public readonly string $userId;

    public readonly string $notificationId;

    public function __construct(UserNotification $notification)
    {
        $this->userId = $notification->user_id;
        $this->notificationId = $notification->id;
    }

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel(TenantChannel::user($this->userId))];
    }

    public function broadcastAs(): string
    {
        return 'notification.created';
    }

    /** @return array{id: string} */
    public function broadcastWith(): array
    {
        return ['id' => $this->notificationId];
    }

    public function broadcastQueue(): string
    {
        return 'notifications';
    }

    /** Sem tempo real configurado nada vai para a fila (a tela continua na consulta periódica). */
    public function broadcastWhen(): bool
    {
        return (bool) config('bpm.realtime.enabled') && config('broadcasting.default') !== 'null';
    }
}
