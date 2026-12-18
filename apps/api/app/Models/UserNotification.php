<?php

namespace App\Models;

use App\Events\UserNotificationCreated;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Notificação interna (sino). Só título, tipo e referência à solicitação ou tarefa.
 *
 * @property string $id
 * @property string $user_id
 * @property string $type
 * @property string $title
 * @property string|null $subtitle
 * @property string $process_instance_id
 * @property string|null $definition_version_id
 * @property string|null $task_projection_id
 * @property string|null $dedupe_key
 * @property Carbon|null $read_at
 * @property Carbon $expires_at
 * @property string|null $teams_state
 * @property string|null $teams_error
 * @property Carbon|null $teams_sent_at
 * @property Carbon|null $created_at
 */
class UserNotification extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'user_notification';

    protected $fillable = ['user_id', 'type', 'title', 'subtitle', 'process_instance_id', 'definition_version_id', 'task_projection_id', 'dedupe_key', 'read_at', 'expires_at', 'teams_state', 'teams_error', 'teams_sent_at'];

    /** Tempo real (ADR-0028): toda notificação criada avisa o navegador da pessoa. */
    protected $dispatchesEvents = ['created' => UserNotificationCreated::class];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'expires_at' => 'datetime', 'teams_sent_at' => 'datetime', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
