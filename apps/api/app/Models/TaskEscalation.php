<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** @property int $level @property string $action @property array<string,mixed> $details @property Carbon $triggered_at */
class TaskEscalation extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'task_escalation';

    protected $fillable = ['task_projection_id', 'level', 'action', 'details', 'triggered_at'];

    protected function casts(): array
    {
        return ['level' => 'integer', 'details' => 'array', 'triggered_at' => 'datetime'];
    }

    /** @return BelongsTo<TaskProjection, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(TaskProjection::class, 'task_projection_id');
    }
}
