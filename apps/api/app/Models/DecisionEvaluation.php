<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Decisão de uma regra numa solicitação: guarda a versão e a linha que decidiram (N13).
 *
 * @property string $id
 * @property string $process_instance_id
 * @property string $stage_version_id
 * @property string $stage_key
 * @property string $kind
 * @property string $decision_table_id
 * @property int $version
 * @property string $table_name
 * @property string|null $row_id
 * @property int|null $row_number
 * @property string $result
 * @property array<string,mixed> $inputs
 * @property Carbon $created_at
 * @property Carbon|null $applied_at
 */
class DecisionEvaluation extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const ASSIGNMENT = 'assignment';

    public const GATEWAY = 'gateway';

    public $timestamps = false;

    protected $table = 'decision_evaluation';

    protected $fillable = [
        'process_instance_id', 'stage_version_id', 'stage_key', 'kind', 'decision_table_id', 'version', 'table_name',
        'row_id', 'row_number', 'result', 'inputs', 'created_at', 'applied_at',
    ];

    protected function casts(): array
    {
        return ['inputs' => 'array', 'created_at' => 'datetime', 'applied_at' => 'datetime'];
    }
}
