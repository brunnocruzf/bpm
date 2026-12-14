<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\LegacyTenant;
use App\Tenancy\TenancyConfig;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Tenant do Entra autorizado a entrar em UM tenant do BPM. O tid nunca é chave de isolamento (isso é o tenant.id); aqui ele só diz de quem é
 * a identidade aceita neste host.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $kind
 * @property string $external_tenant_id
 * @property string|null $issuer
 * @property string|null $audience
 * @property string|null $client_id
 * @property string $authority_host
 * @property list<string>|null $email_domains
 * @property string $status
 */
class TenantIdentityProvider extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'tenant_identity_provider';

    protected $guarded = [];

    protected $casts = ['email_domains' => 'array'];

    /**
     * Segunda trava do login: com a multiempresa ligada, o tid do token precisa estar cadastrado e ativo para o tenant do host. O tenant legado
     * (e a multiempresa desligada) seguem só pela configuração do ambiente, como sempre.
     */
    public static function assertAllowed(string $tid): void
    {
        if (! TenancyConfig::fromConfig()->enabled || LegacyTenant::isCurrent()) {
            return;
        }
        $registered = self::query()->where('kind', 'entra')->where('status', 'active')->where('external_tenant_id', $tid)->exists();
        if (! $registered) {
            throw new RuntimeException('Tenant do Entra não cadastrado para este cliente.');
        }
    }
}
