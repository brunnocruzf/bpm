<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Usuário espelhado do IdP. Não há senha na tabela: a autenticação é feita pelo Entra ID, pelo acesso
 * de demonstração (usuários fictícios, nunca em produção), por conta local provisionada pelo administrador,
 * ou pelo SuperAdmin de emergência. Credenciais locais ficam separadas em local_credentials. Chave Entra: tenant + oid.
 * auth_source impede que um método autentique contas de outra origem.
 *
 * roles/groups são os valores efetivos: roles vêm do token e dos mapeamentos Graph; groups também incluem
 * associações manuais internas, armazenadas separadamente das memberships Entra.
 *
 * @property string $id
 * @property string $tenant_id tenant INTERNO do BPM (isolamento); não é o tid do Entra (entra_tid)
 * @property string $name
 * @property string|null $username
 * @property string|null $email
 * @property string|null $upn
 * @property string|null $area
 * @property string|null $department
 * @property string|null $registration_number matrícula (Entra: extensionAttribute1)
 * @property string|null $user_type
 * @property string|null $user_category
 * @property bool|null $account_enabled
 * @property array<int,string> $roles
 * @property array<int,string> $groups
 * @property array<int,string>|null $manual_groups
 * @property array<int,string>|null $excluded_groups
 * @property array<int,string>|null $manual_roles
 * @property array<int,string>|null $token_roles
 * @property array<int,string>|null $token_groups
 * @property array<int,string>|null $directory_roles
 * @property array<int,string>|null $directory_groups
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $directory_synced_at
 * @property Carbon|null $disabled_at
 * @property string|null $disabled_reason
 * @property bool|null $is_active
 * @property string|null $entra_oid
 * @property string|null $entra_tid
 * @property string|null $auth_source
 * @property string|null $manager_entra_oid
 * @property string|null $manager_user_id
 */
class User extends Model implements AuthenticatableContract
{
    use Authenticatable, HasFactory, HasUuids;
    use BelongsToTenant;

    public const SOURCE_ENTRA = 'entra';

    public const SOURCE_DEMO = 'demo';

    public const SOURCE_SUPERADMIN = 'superadmin';

    public const SOURCE_LOCAL = 'local';

    public const SOURCE_GOOGLE = 'google';

    public const SOURCE_SERVICE = 'service_account';

    /** Classificação administrativa da conta (não concede papéis nem grupos); distinta do userType do Entra. */
    public const CATEGORY_SUPPLIER = 'supplier';

    public const CATEGORY_CUSTOMER = 'customer';

    public const CATEGORY_INTERNAL = 'internal';

    public const CATEGORIES = [self::CATEGORY_SUPPLIER, self::CATEGORY_CUSTOMER, self::CATEGORY_INTERNAL];

    protected $fillable = [
        'entra_oid', 'entra_tid', 'idp_subject', 'idp_tenant', 'manager_entra_oid', 'manager_user_id', 'username', 'name', 'email', 'upn', 'area', 'department', 'registration_number', 'user_type', 'user_category', 'account_enabled',
        'roles', 'groups', 'manual_groups', 'excluded_groups', 'manual_roles', 'token_roles', 'token_groups', 'directory_roles', 'directory_groups', 'directory_synced_at',
        'is_active', 'disabled_reason', 'disabled_at', 'last_seen_at', 'auth_source',
    ];

    protected function casts(): array
    {
        return [
            'roles' => 'array',
            'groups' => 'array',
            'manual_groups' => 'array',
            'excluded_groups' => 'array',
            'manual_roles' => 'array',
            'token_roles' => 'array',
            'token_groups' => 'array',
            'directory_roles' => 'array',
            'directory_groups' => 'array',
            'is_active' => 'boolean',
            'account_enabled' => 'boolean',
            'last_seen_at' => 'datetime',
            'directory_synced_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }

    public function getRememberTokenName(): string
    {
        return '';
    }

    /** @return HasOne<LocalCredential, $this> */
    public function localCredential(): HasOne
    {
        return $this->hasOne(LocalCredential::class);
    }

    /** @return HasMany<LocalIdentityToken, $this> */
    public function invitationTokens(): HasMany
    {
        return $this->hasMany(LocalIdentityToken::class);
    }

    /** @return BelongsTo<User, $this> */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(self::class, 'manager_user_id');
    }

    /** @return HasMany<User, $this> */
    public function directReports(): HasMany
    {
        return $this->hasMany(self::class, 'manager_user_id');
    }

    public function hasRole(string ...$roleKeys): bool
    {
        $roles = $this->roles ?? [];
        foreach ($roleKeys as $key) {
            $value = config("bpm.roles.$key", $key);
            if (in_array($value, $roles, true)) {
                return true;
            }
        }

        return false;
    }

    public function inGroup(?string $group): bool
    {
        return $group !== null && in_array($group, $this->groups ?? [], true);
    }

    public function isAdmin(): bool
    {
        return $this->hasRole('admin');
    }

    /**
     * Papéis padrão de conta nova (config bpm.default_roles), gravados como manuais.
     *
     * @return array<int,string>
     */
    public static function defaultManualRoles(): array
    {
        return array_values(array_intersect((array) config('bpm.default_roles', []), array_values((array) config('bpm.roles'))));
    }

    /** Recalcula roles/groups efetivos a partir das origens (token + diretório). */
    public function recomputeEffectiveAccess(): void
    {
        $this->roles = $this->hasTrackedAccessSources()
            ? array_values(array_unique([...($this->token_roles ?? []), ...($this->directory_roles ?? []), ...($this->manual_roles ?? [])]))
            : array_values(array_unique([...($this->roles ?? []), ...($this->manual_roles ?? [])])); // sem origem rastreada (seed de desenvolvimento)
        $this->recomputeEffectiveGroups();
    }

    /**
     * Grupos/raias efetivos = token ∪ diretório ∪ manual, menos os bloqueados localmente (excluded_groups), que valem
     * sobre qualquer origem. Não altera papéis.
     */
    public function recomputeEffectiveGroups(): void
    {
        $excluded = $this->excluded_groups ?? [];
        if (! $this->hasTrackedAccessSources()) {
            if ($this->manual_groups) {
                $this->groups = array_values(array_unique([...($this->groups ?? []), ...$this->manual_groups]));
            }
            if ($excluded) {
                $this->groups = array_values(array_diff($this->groups ?? [], $excluded));
            }

            return;
        }
        $this->groups = array_values(array_diff(array_unique([...($this->token_groups ?? []), ...($this->directory_groups ?? []), ...($this->manual_groups ?? [])]), $excluded));
    }

    /** O acesso deste usuário é calculado de origens rastreadas (token, diretório, manual) ou veio de um seed legado. */
    public function hasTrackedAccessSources(): bool
    {
        return $this->token_roles !== null || $this->directory_roles !== null || $this->token_groups !== null || $this->directory_groups !== null;
    }
}
