<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $definition_version_id
 * @property string $user_id
 * @property string $session_id
 * @property string|null $previous_session_id
 * @property Carbon|null $released_at
 * @property Carbon $acquired_at
 * @property Carbon $last_activity_at
 * @property Carbon $expires_at
 */
class DraftEditLock extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'draft_edit_lock';

    protected $primaryKey = 'definition_version_id';

    protected $keyType = 'string';

    protected $fillable = ['definition_version_id', 'user_id', 'session_id', 'previous_session_id', 'released_at', 'acquired_at', 'last_activity_at', 'expires_at'];

    protected function casts(): array
    {
        return ['acquired_at' => 'datetime', 'last_activity_at' => 'datetime', 'expires_at' => 'datetime', 'released_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
