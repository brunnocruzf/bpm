<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Cenário de teste (M04): execução de "Testar rascunho" guardada no fluxo.
 *
 * @property string $id
 * @property string $catalog_id
 * @property string $name
 * @property array{stageKey:string,data:array<string,mixed>} $start
 * @property list<array<string,mixed>> $steps
 * @property array{path:list<array<string,mixed>>,result:?string,finalStatus:string} $expected
 * @property int|null $source_version
 * @property string|null $created_by
 * @property string|null $created_by_name
 * @property Carbon|null $created_at
 */
class DraftTestScenario extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'draft_test_scenario';

    protected $fillable = ['catalog_id', 'name', 'start', 'steps', 'expected', 'source_version', 'created_by', 'created_by_name'];

    protected function casts(): array
    {
        return ['start' => 'array', 'steps' => 'array', 'expected' => 'array'];
    }

    /** @return BelongsTo<ProcessCatalog, $this> */
    public function catalog(): BelongsTo
    {
        return $this->belongsTo(ProcessCatalog::class, 'catalog_id');
    }

    /** @return HasMany<DraftTestScenarioRun, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(DraftTestScenarioRun::class, 'scenario_id');
    }
}
