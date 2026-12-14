<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Uma solicitação dentro de uma migração (N14): resultado e o que é preciso para desfazer.
 *
 * @property string $id
 * @property string $migration_id
 * @property string $process_instance_id
 * @property string $number
 * @property string $status
 * @property string|null $reason
 * @property list<array{id:string,oldStageVersionId:string}> $tasks
 * @property bool $had_draft
 * @property Carbon|null $processed_at
 */
class InstanceMigrationItem extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const PENDING = 'pending';

    public const MIGRATED = 'migrated';

    public const MIGRATED_DRAFT = 'migrated_draft';

    public const FAILED = 'failed';

    public const UNDONE = 'undone';

    public const UNDO_FAILED = 'undo_failed';

    public $timestamps = false;

    protected $table = 'instance_migration_item';

    protected $fillable = ['migration_id', 'process_instance_id', 'number', 'status', 'reason', 'tasks', 'had_draft', 'processed_at'];

    protected function casts(): array
    {
        return ['tasks' => 'array', 'had_draft' => 'boolean', 'processed_at' => 'datetime'];
    }
}
