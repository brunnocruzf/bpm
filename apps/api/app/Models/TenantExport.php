<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Exportação de um tenant (tabela da plataforma). O pacote .zip fica em disco privado; o hash e a verificação do manifesto ficam aqui.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $profile delivery | restore
 * @property string $status queued | running | completed | failed
 * @property string|null $path
 * @property string|null $sha256
 * @property int|null $bytes
 * @property Carbon|null $verified_at
 */
class TenantExport extends Model
{
    use HasUuids;

    protected $table = 'tenant_export';

    protected $guarded = [];

    protected $casts = ['verified_at' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime'];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }
}
