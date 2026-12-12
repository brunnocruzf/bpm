<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Rascunho do formulário de abertura (M08): um por usuário e por fluxo, sempre na versão publicada em que foi salvo.
 *
 * @property string $id
 * @property string $user_id
 * @property string $catalog_id
 * @property string $definition_version_id
 * @property array<string,mixed> $data
 * @property Carbon $saved_at
 * @property Carbon $expires_at
 */
class StartDraft extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'start_draft';

    protected $fillable = ['user_id', 'catalog_id', 'definition_version_id', 'data', 'saved_at', 'expires_at'];

    protected function casts(): array
    {
        return ['data' => 'array', 'saved_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    /** @return BelongsTo<ProcessDefinitionVersion, $this> */
    public function definitionVersion(): BelongsTo
    {
        return $this->belongsTo(ProcessDefinitionVersion::class, 'definition_version_id');
    }
}
