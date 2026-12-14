<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Nome de host de um tenant. O hostname é guardado normalizado (HostNormalizer) e único sem diferenciar maiúsculas.
 * Liberar um domínio NÃO apaga a linha (status released + released_at): um host reassociado serviria o conteúdo de outro
 * cliente a quem tiver link ou cache antigo, então só volta a ser usado depois da quarentena.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $hostname
 * @property bool $is_primary
 * @property string $status pending | active | suspended | released
 * @property Carbon|null $verified_at
 * @property Carbon|null $released_at
 */
class TenantDomain extends Model
{
    use HasUuids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_RELEASED = 'released';

    /** Dias em que um domínio liberado não pode ser reassociado. */
    public const QUARANTINE_DAYS = 30;

    protected $table = 'tenant_domain';

    protected $guarded = [];

    protected $casts = ['is_primary' => 'boolean', 'verified_at' => 'datetime', 'released_at' => 'datetime'];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }
}
