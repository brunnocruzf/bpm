<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Regra de decisão (N13). O rascunho fica em $draft; cada publicação gera uma DecisionTableVersion imutável.
 *
 * @property string $id
 * @property string $name
 * @property string|null $description
 * @property int|null $published_version
 * @property int|null $draft_version
 * @property array<string,mixed>|null $draft
 * @property int $lock_version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class DecisionTable extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'decision_table';

    protected $fillable = ['name', 'description', 'published_version', 'draft_version', 'draft', 'lock_version', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['draft' => 'array'];
    }

    /** @return HasMany<DecisionTableVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(DecisionTableVersion::class)->orderBy('version');
    }

    public function publishedVersion(): ?DecisionTableVersion
    {
        return $this->published_version === null ? null : DecisionTableVersion::where('decision_table_id', $this->id)->where('version', $this->published_version)->first();
    }
}
