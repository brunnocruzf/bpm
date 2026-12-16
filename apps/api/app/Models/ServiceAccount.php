<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use App\Tenancy\BelongsToTenant;

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property string $token_hash
 * @property list<string> $scopes
 * @property list<string> $flow_ids
 * @property list<string> $allowed_ips
 * @property Carbon $expires_at
 * @property Carbon|null $revoked_at
 */
class ServiceAccount extends Model
{
    use HasUuids;
    use BelongsToTenant;

    public const SCOPES = ['instances.start', 'instances.read', 'tasks.complete', 'attachments.write'];

    protected $table = 'service_account';

    protected $guarded = ['id'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'flow_ids' => 'array',
            'allowed_ips' => 'array',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function active(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }
}
