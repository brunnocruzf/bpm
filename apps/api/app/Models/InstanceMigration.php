<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Migração em lote das solicitações em andamento para uma versão nova do fluxo (N14).
 *
 * @property string $id
 * @property string $catalog_id
 * @property string $from_version_id
 * @property string $to_version_id
 * @property int $from_version
 * @property int $to_version
 * @property string $status
 * @property string|null $requested_by
 * @property string|null $requested_by_name
 * @property Carbon $created_at
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $undone_at
 */
class InstanceMigration extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const PENDING = 'pending';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const UNDOING = 'undoing';

    public const UNDONE = 'undone';

    public $timestamps = false;

    protected $table = 'instance_migration';

    protected $fillable = ['catalog_id', 'from_version_id', 'to_version_id', 'from_version', 'to_version', 'status', 'requested_by', 'requested_by_name', 'created_at', 'started_at', 'finished_at', 'undone_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime', 'undone_at' => 'datetime'];
    }

    /** @return HasMany<InstanceMigrationItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(InstanceMigrationItem::class, 'migration_id')->orderBy('number');
    }
}
