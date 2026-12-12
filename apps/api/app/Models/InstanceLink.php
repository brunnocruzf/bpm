<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Ligação entre a solicitação mãe e a filha aberta por uma etapa "Chamar fluxo" (N12).
 *
 * @property string $id
 * @property string $parent_instance_id
 * @property string|null $child_instance_id
 * @property string $stage_version_id
 * @property string $stage_key
 * @property string $stage_name
 * @property string $job_key
 * @property string $child_flow_key
 * @property int $child_version
 * @property bool $wait
 * @property string $status
 * @property bool $outputs_applied
 * @property Carbon $created_at
 * @property Carbon|null $finished_at
 */
class InstanceLink extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const RUNNING = 'running';

    public const FINISHED = 'finished';

    public const CANCELLED = 'cancelled';

    public $timestamps = false;

    protected $table = 'instance_link';

    protected $fillable = [
        'parent_instance_id', 'child_instance_id', 'stage_version_id', 'stage_key', 'stage_name', 'job_key', 'child_flow_key', 'child_version',
        'wait', 'status', 'outputs_applied', 'created_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return ['wait' => 'boolean', 'outputs_applied' => 'boolean', 'created_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
