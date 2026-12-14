<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\LegacyTenant;
use App\Tenancy\TenancyConfig;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Política de integrações do tenant: hosts permitidos (dentro do teto global) e legal entity do AX. O tenant legado e a multiempresa desligada
 * seguem só pelo teto global (BPM_INTEGRATION_ALLOWED_HOSTS), como sempre; um tenant novo sem linha não alcança nenhum host declarado.
 *
 * @property string $id
 * @property string $tenant_id
 * @property list<string>|null $allowed_hosts
 * @property string|null $ax_data_area_id
 */
class TenantIntegration extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'tenant_integration';

    protected $guarded = [];

    protected $casts = ['allowed_hosts' => 'array'];

    /** O host declarado pela plataforma também é permitido ao tenant do contexto? */
    public static function hostAllowed(string $host): bool
    {
        if (! TenancyConfig::fromConfig()->enabled || LegacyTenant::isCurrent()) {
            return true;
        }
        $row = self::query()->first();

        return $row !== null && in_array(rtrim(strtolower($host), '.'), (array) ($row->allowed_hosts ?? []), true);
    }

    /** Legal entity do AX do tenant (null = não configurada: nenhuma consulta ao AX sai sem ela com a multiempresa ligada). */
    public static function dataAreaId(): ?string
    {
        return self::query()->value('ax_data_area_id');
    }
}
