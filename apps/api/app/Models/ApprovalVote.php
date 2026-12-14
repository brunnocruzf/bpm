<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Voto de um aprovador (N11). Oculto até a decisão da rodada.
 *
 * @property string $id
 * @property string $approval_round_id
 * @property string $task_projection_id
 * @property int $position
 * @property string $user_id
 * @property string $user_name
 * @property string $vote
 * @property string|null $justification
 * @property Carbon $voted_at
 */
class ApprovalVote extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const APPROVE = 'approve';

    public const REJECT = 'reject';

    public $timestamps = false;

    protected $table = 'approval_vote';

    protected $fillable = ['approval_round_id', 'task_projection_id', 'position', 'user_id', 'user_name', 'vote', 'justification', 'voted_at'];

    protected function casts(): array
    {
        return ['voted_at' => 'datetime'];
    }
}
