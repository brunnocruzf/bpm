<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Versão publicada e imutável de uma regra de decisão.
 *
 * @property string $id
 * @property string $decision_table_id
 * @property int $version
 * @property string $name
 * @property string|null $description
 * @property list<array<string,mixed>> $inputs
 * @property array<string,mixed> $output
 * @property list<array<string,mixed>> $rows
 * @property array<string,mixed> $default_row
 * @property string|null $published_by_name
 * @property Carbon $published_at
 */
class DecisionTableVersion extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public $timestamps = false;

    protected $table = 'decision_table_version';

    protected $fillable = ['decision_table_id', 'version', 'name', 'description', 'inputs', 'output', 'rows', 'default_row', 'published_by', 'published_by_name', 'published_at'];

    protected function casts(): array
    {
        return ['inputs' => 'array', 'output' => 'array', 'rows' => 'array', 'default_row' => 'array', 'published_at' => 'datetime'];
    }

    /** @return BelongsTo<DecisionTable, $this> */
    public function table(): BelongsTo
    {
        return $this->belongsTo(DecisionTable::class, 'decision_table_id');
    }

    /** @return array{inputs:list<array<string,mixed>>,output:array<string,mixed>,rows:list<array<string,mixed>>,defaultRow:array<string,mixed>} */
    public function definition(): array
    {
        return ['inputs' => $this->inputs, 'output' => $this->output, 'rows' => $this->rows, 'defaultRow' => $this->default_row];
    }
}
