<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Rodada de aprovação múltipla de uma solicitação numa etapa (N11).
 *
 * @property string $id
 * @property string $process_instance_id
 * @property string $stage_version_id
 * @property string $stage_key
 * @property string $stage_name
 * @property string $status
 * @property string $mode
 * @property array{type:string,min?:int,rejectEndsNow?:bool} $rule
 * @property bool $show_who
 * @property string $decision_field
 * @property list<string> $approvers
 * @property int $total
 * @property int $approvals
 * @property int $rejections
 * @property string|null $result
 * @property Carbon $created_at
 * @property Carbon|null $decided_at
 */
class ApprovalRound extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const PENDING = 'pending';

    public const OPEN = 'open';

    public const DECIDED = 'decided';

    public $timestamps = false;

    protected $table = 'approval_round';

    protected $fillable = [
        'process_instance_id', 'stage_version_id', 'stage_key', 'stage_name', 'status', 'mode', 'rule', 'show_who', 'decision_field',
        'approvers', 'total', 'approvals', 'rejections', 'result', 'created_at', 'decided_at',
    ];

    protected function casts(): array
    {
        return ['rule' => 'array', 'approvers' => 'array', 'show_who' => 'boolean', 'created_at' => 'datetime', 'decided_at' => 'datetime'];
    }

    /** @return HasMany<ApprovalVote, $this> */
    public function votes(): HasMany
    {
        return $this->hasMany(ApprovalVote::class)->orderBy('voted_at');
    }

    /** @return HasMany<TaskProjection, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(TaskProjection::class)->orderBy('approval_position');
    }

    public function isDecided(): bool
    {
        return $this->status === self::DECIDED;
    }
}
