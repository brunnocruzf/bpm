<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Reexecução de um cenário contra um rascunho (M04).
 *
 * @property string $id
 * @property string $scenario_id
 * @property string $draft_version_id
 * @property string $user_id
 * @property string|null $draft_test_id
 * @property string $status
 * @property int $cursor
 * @property int $ticks
 * @property bool $started
 * @property list<array<string,mixed>>|null $actual
 * @property array<string,mixed>|null $diff
 * @property string|null $message
 * @property Carbon|null $started_at
 * @property Carbon|null $ended_at
 */
class DraftTestScenarioRun extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const PASSED = 'passed';

    public const FAILED = 'failed';

    public const OUTDATED = 'outdated';

    public const ERROR = 'error';

    public const ACTIVE = [self::QUEUED, self::RUNNING];

    protected $table = 'draft_test_scenario_run';

    protected $fillable = ['scenario_id', 'draft_version_id', 'user_id', 'draft_test_id', 'status', 'cursor', 'ticks', 'started', 'actual', 'diff', 'message', 'started_at', 'ended_at'];

    protected function casts(): array
    {
        return ['actual' => 'array', 'diff' => 'array', 'started' => 'boolean', 'started_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    /** @return BelongsTo<DraftTestScenario, $this> */
    public function scenario(): BelongsTo
    {
        return $this->belongsTo(DraftTestScenario::class, 'scenario_id');
    }

    /** @return BelongsTo<ProcessDefinitionVersion, $this> */
    public function draftVersion(): BelongsTo
    {
        return $this->belongsTo(ProcessDefinitionVersion::class, 'draft_version_id');
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }
}
