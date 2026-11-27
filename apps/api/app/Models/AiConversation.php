<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Conversa do agente de BPMN (ADR-0030), visível só ao autor e no rascunho de origem.
 *
 * @property string $id
 * @property string $definition_version_id
 * @property string $user_id
 * @property string $status
 * @property string $provider
 * @property string $prompt
 * @property string|null $response_text
 * @property array<string,mixed>|null $proposal
 * @property int $base_revision
 * @property array<string,mixed>|null $stale_by
 * @property array<string,mixed>|null $applied
 * @property string|null $error_code
 * @property string|null $adjustment_of
 * @property string|null $regenerated_of
 * @property Carbon|null $counted_at
 * @property Carbon $expires_at
 */
class AiConversation extends Model
{
    use HasUuids;

    public const PREPARING = 'preparing';

    public const TEXT_ONLY = 'text_only';

    public const PROPOSAL = 'proposal';

    public const STALE = 'stale';

    public const UNSUPPORTED = 'unsupported';

    public const INVALID = 'invalid';

    public const PROVIDER_UNAVAILABLE = 'provider_unavailable';

    public const LIMIT_REACHED = 'limit_reached';

    public const APPLIED = 'applied';

    public const DISCARDED = 'discarded';

    public const CANCELLED = 'cancelled';

    protected $table = 'ai_conversation';

    protected $fillable = [
        'definition_version_id', 'user_id', 'status', 'provider', 'prompt', 'response_text', 'proposal', 'base_revision', 'stale_by', 'applied',
        'error_code', 'adjustment_of', 'regenerated_of', 'counted_at', 'expires_at',
    ];

    protected function casts(): array
    {
        return ['proposal' => 'array', 'stale_by' => 'array', 'applied' => 'array', 'counted_at' => 'datetime', 'expires_at' => 'datetime', 'base_revision' => 'integer'];
    }
}
