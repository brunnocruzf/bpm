<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Concessão de acesso de suporte de um operador da plataforma a UM tenant (break-glass). Só vale aprovada, dentro da validade e não revogada.
 *
 * @property string $id
 * @property string $tenant_id tenant ALVO
 * @property string $operator_id
 * @property string $operator_name
 * @property string $justification
 * @property int $minutes
 * @property string $status pending | approved | rejected | revoked
 * @property Carbon|null $starts_at
 * @property Carbon|null $expires_at
 * @property int $uses
 */
class TenantSupportAccess extends Model
{
    use HasUuids;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const REVOKED = 'revoked';

    protected $table = 'tenant_support_access';

    protected $guarded = [];

    protected $casts = ['starts_at' => 'datetime', 'expires_at' => 'datetime', 'decided_at' => 'datetime', 'last_used_at' => 'datetime'];

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function isActive(): bool
    {
        return $this->status === self::APPROVED && $this->starts_at !== null && $this->expires_at !== null && $this->starts_at->isPast() && $this->expires_at->isFuture();
    }

    /** Concessão ativa do operador para o tenant (a mais longa), ou null. */
    public static function activeFor(string $operatorId, string $tenantId): ?self
    {
        return self::query()->where('operator_id', $operatorId)->where('tenant_id', $tenantId)->where('status', self::APPROVED)
            ->where('starts_at', '<=', now())->where('expires_at', '>', now())->orderByDesc('expires_at')->first();
    }

    public function registerUse(): void
    {
        if ($this->last_used_at === null || $this->last_used_at->lt(now()->subMinute())) {
            $this->forceFill(['last_used_at' => now(), 'uses' => $this->uses + 1])->saveQuietly();
        }
    }
}
