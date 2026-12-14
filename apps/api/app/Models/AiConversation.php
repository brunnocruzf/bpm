<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Conversa do agente de BPMN (ADR-0030), visível só ao autor e no rascunho de origem.
 *
 * @property string $id
 * @property string $definition_version_id
 * @property string $user_id
 * @property string|null $thread_id
 * @property int $turn
 * @property string $mode
 * @property array<string,string>|null $focus
 * @property string|null $auto_apply_reason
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
 * @property string|null $model
 * @property string|null $prompt_version
 * @property int|null $input_tokens
 * @property int|null $output_tokens
 * @property int|null $latency_ms
 * @property int $attempts
 * @property bool $used_fallback o provedor reserva respondeu (B03)
 * @property string $origin `editor` ou `new_flow` (B08)
 * @property int $tool_calls consultas de ferramenta de leitura feitas no pedido (B10)
 * @property array<string,int>|null $tool_names nome da ferramenta => chamadas (sem argumentos nem resultados)
 * @property int|null $cache_read_tokens tokens lidos do cache de prompt (B13), null se o provedor não informou
 * @property int|null $cache_write_tokens tokens gravados no cache de prompt
 * @property bool $corrected a resposta foi corrigida pelo agente uma vez (B11)
 * @property array<string,mixed>|null $correction {reason, summary, succeeded} quando houve tentativa de correção
 * @property bool $context_compacted o rascunho foi compactado antes de ir ao provedor
 * @property bool $tools_fallback o pedido seguiu sem ferramentas porque o provedor as recusou (B10)
 */
class AiConversation extends Model
{
    use BelongsToTenant;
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
        'error_code', 'adjustment_of', 'regenerated_of', 'counted_at', 'expires_at', 'thread_id', 'turn', 'mode', 'focus', 'auto_apply_reason',
        'model', 'prompt_version', 'input_tokens', 'output_tokens', 'latency_ms', 'attempts', 'used_fallback', 'origin', 'tool_calls', 'tool_names', 'tools_fallback', 'cache_read_tokens', 'cache_write_tokens', 'context_compacted', 'corrected', 'correction',
    ];

    protected function casts(): array
    {
        return ['proposal' => 'array', 'stale_by' => 'array', 'applied' => 'array', 'counted_at' => 'datetime', 'expires_at' => 'datetime', 'base_revision' => 'integer', 'used_fallback' => 'boolean', 'tool_names' => 'array', 'tools_fallback' => 'boolean', 'context_compacted' => 'boolean', 'corrected' => 'boolean', 'correction' => 'array', 'turn' => 'integer', 'focus' => 'array'];
    }
}
