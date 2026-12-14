<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Tenant técnico (roadmap multi-tenant). O id (UUID v7) é a ÚNICA chave de isolamento: imutável e nunca reciclado.
 * O slug é só leitura humana e subdomínio (mutável) e jamais chave de isolamento. Não confundir com
 * directory_group.entra_tenant_id e users.entra_tid, que são o tenant EXTERNO do Entra.
 *
 * @property string $id
 * @property string $slug
 * @property string $name
 * @property string $status provisioning | active | suspended | decommissioning | archived
 * @property string $strategy shared | dedicated
 * @property string|null $connection_ref
 */
class Tenant extends Model
{
    use HasUuids;

    public const STATUS_PROVISIONING = 'provisioning';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_DECOMMISSIONING = 'decommissioning';

    public const STATUS_ARCHIVED = 'archived';

    /** Subdomínios que nunca viram tenant (roadmap, seção 8). */
    public const RESERVED_SLUGS = ['www', 'api', 'mail', 'admin', 'apidax', 'apidaxhmg', 'n8n', 'demo', 'superadmin'];

    protected $table = 'tenant';

    protected $guarded = [];

    /** @return HasMany<TenantDomain, $this> */
    public function domains(): HasMany
    {
        return $this->hasMany(TenantDomain::class, 'tenant_id');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public static function isReservedSlug(string $slug): bool
    {
        return in_array(strtolower($slug), self::RESERVED_SLUGS, true);
    }
}
