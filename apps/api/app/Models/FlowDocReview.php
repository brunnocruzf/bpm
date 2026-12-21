<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Decisão registrada sobre uma revisão de documento de processo (aprovada, devolvida ou retirada).
 *
 * @property string $id
 * @property string $revision_id
 * @property string $action approved | returned | withdrawn
 * @property string|null $decided_by
 * @property string $decided_by_name
 * @property string|null $comment
 * @property Carbon $decided_at
 * @property Carbon|null $created_at
 */
class FlowDocReview extends Model
{
    use BelongsToTenant, HasUuids;

    public const UPDATED_AT = null;

    public const ACTION_APPROVED = 'approved';

    public const ACTION_RETURNED = 'returned';

    public const ACTION_WITHDRAWN = 'withdrawn';

    protected $table = 'flow_doc_review';

    protected $fillable = [
        'revision_id',
        'action',
        'decided_by',
        'decided_by_name',
        'comment',
        'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<FlowDocRevision, $this> */
    public function revision(): BelongsTo
    {
        return $this->belongsTo(FlowDocRevision::class, 'revision_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
