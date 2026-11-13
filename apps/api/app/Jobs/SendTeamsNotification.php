<?php

namespace App\Jobs;

use App\Models\UserNotification;
use App\Notifications\TeamsNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Envia uma notificação ao Teams (N08). Independente do e-mail e do sino: falhar aqui não afeta os outros canais. */
class SendTeamsNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $notificationId) {}

    public function handle(TeamsNotifier $teams): void
    {
        $n = UserNotification::find($this->notificationId);
        if (! $n || $n->teams_state !== 'queued') {
            return;
        }
        if ($teams->deliver($n, $this->attempts() >= $this->tries) === 'retry') {
            $this->release(30 * $this->attempts());
        }
    }
}
