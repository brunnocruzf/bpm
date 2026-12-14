<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Teste de rascunho ("Testar rascunho"): execução real e isolada da cópia oculta do rascunho.
 *
 * @property string $id
 * @property string $catalog_id
 * @property string $draft_version_id
 * @property string $snapshot_version_id
 * @property string $user_id
 * @property string|null $process_instance_id
 * @property string $status
 * @property string $draft_hash
 * @property bool $reused_deployment
 * @property array<string,mixed>|null $error
 * @property list<array<string,mixed>>|null $simulations respostas e falhas simuladas e tempos avançados
 * @property Carbon|null $started_at
 * @property Carbon|null $ended_at
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 */
class DraftTest extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const PREPARING = 'preparing';

    public const READY = 'ready';

    public const PROCESSING = 'processing';

    public const RUNNING = 'running';

    public const PAUSED_AX = 'paused_ax';

    public const WAITING_TIMER = 'waiting_timer';

    public const COMPLETED = 'completed';

    public const STOPPED = 'stopped';

    public const FAILED = 'failed';

    /** Estados finais: não contam no limite de testes em andamento. */
    public const FINAL = [self::COMPLETED, self::STOPPED, self::FAILED];

    protected $table = 'draft_test';

    protected $fillable = [
        'catalog_id', 'draft_version_id', 'snapshot_version_id', 'user_id', 'process_instance_id', 'status', 'draft_hash',
        'reused_deployment', 'error', 'simulations', 'started_at', 'ended_at', 'expires_at',
    ];

    protected function casts(): array
    {
        return ['reused_deployment' => 'boolean', 'error' => 'array', 'simulations' => 'array', 'started_at' => 'datetime', 'ended_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    /** @return BelongsTo<ProcessCatalog, $this> */
    public function catalog(): BelongsTo
    {
        return $this->belongsTo(ProcessCatalog::class, 'catalog_id');
    }

    /** @return BelongsTo<ProcessDefinitionVersion, $this> */
    public function draftVersion(): BelongsTo
    {
        return $this->belongsTo(ProcessDefinitionVersion::class, 'draft_version_id');
    }

    /** @return BelongsTo<ProcessDefinitionVersion, $this> */
    public function snapshot(): BelongsTo
    {
        return $this->belongsTo(ProcessDefinitionVersion::class, 'snapshot_version_id');
    }

    /** @return BelongsTo<ProcessInstance, $this> */
    public function instance(): BelongsTo
    {
        return $this->belongsTo(ProcessInstance::class, 'process_instance_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function isFinal(): bool
    {
        return in_array($this->status, self::FINAL, true);
    }
}
