<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Progresso do tour guiado de uma pessoa (ADR-0031). Só ids e contadores: nunca texto digitado.
 *
 * @property string $user_id
 * @property string $state
 * @property int|null $part
 * @property string|null $step
 * @property list<int> $completed_parts
 * @property int $snooze_count
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $dismissed_at
 * @property Carbon|null $example_used_at
 */
class TourProgress extends Model
{
    use BelongsToTenant;

    public const NOT_STARTED = 'not_started';

    public const IN_PROGRESS = 'in_progress';

    public const COMPLETED = 'completed';

    public const DISMISSED = 'dismissed';

    public const MAX_SNOOZES = 2;

    protected $table = 'tour_progress';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['user_id', 'state', 'part', 'step', 'completed_parts', 'snooze_count', 'started_at', 'completed_at', 'dismissed_at', 'example_used_at'];

    protected $attributes = ['state' => self::NOT_STARTED, 'completed_parts' => '[]', 'snooze_count' => 0];

    protected function casts(): array
    {
        return ['completed_parts' => 'array', 'part' => 'integer', 'snooze_count' => 'integer', 'started_at' => 'datetime', 'completed_at' => 'datetime', 'dismissed_at' => 'datetime', 'example_used_at' => 'datetime'];
    }
}
