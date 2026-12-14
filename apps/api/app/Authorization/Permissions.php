<?php

namespace App\Authorization;

use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Permissões globais (Gates) derivadas dos papéis do usuário (config bpm.permissions).
 * Negar por padrão: permissão inexistente ou papel ausente = negado. Esconder links no
 * frontend é apenas conveniência; a decisão é sempre tomada aqui.
 */
final class Permissions
{
    public const SETTINGS_MANAGE = 'settings.manage';

    public const PROCESSES_MANAGE = 'processes.manage';

    public const AUDIT_READ = 'audit.read';

    public const AUDIT_EXPORT = 'audit.export';

    public const REPORTS_INSTANCE = 'reports.instance';

    public const REPORTS_OPERATIONAL = 'reports.operational';

    public const REPORTS_TEMPLATES = 'reports.templates';

    public const DATA_SENSITIVE = 'data.sensitive';

    /** Console de tenants e domínios (plataforma). Só a conta SuperAdmin: nenhum papel (nem os que vêm do Entra de um cliente) a concede. */
    public const PLATFORM_TENANTS_MANAGE = 'platform.tenants.manage';

    public static function register(): void
    {
        foreach (array_keys((array) config('bpm.permissions', [])) as $ability) {
            Gate::define($ability, fn (User $user) => self::allows($user, $ability));
        }
        Gate::define(self::PLATFORM_TENANTS_MANAGE, fn (User $user) => self::isPlatformAdmin($user));
    }

    public static function allows(?User $user, string $ability): bool
    {
        if (! $user || $user->is_active === false) {
            return false;
        }
        // a chave contém ponto (ex.: settings.manage): não usar notação de ponto do config()
        $roles = (array) (((array) config('bpm.permissions', []))[$ability] ?? []);

        return $roles !== [] && $user->hasRole(...$roles);
    }

    /** Conta SuperAdmin ativa (auth_source = superadmin). Não depende de papel: o papel poderia vir de um IdP de cliente. */
    public static function isPlatformAdmin(?User $user): bool
    {
        return $user !== null && $user->is_active !== false && $user->auth_source === User::SOURCE_SUPERADMIN;
    }

    /** @return array<string,bool> mapa para o frontend em camelCase (settingsManage, auditRead...) — apenas apresentação */
    public static function for(User $user): array
    {
        $out = [];
        foreach (array_keys((array) config('bpm.permissions', [])) as $ability) {
            $out[lcfirst(str_replace(' ', '', ucwords(str_replace('.', ' ', $ability))))] = self::allows($user, $ability);
        }

        $out['platformTenantsManage'] = self::isPlatformAdmin($user);

        return $out;
    }
}
