<?php

namespace App\Tenancy;

use App\Models\Tenant;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Ponto único de verificação do modo de multiempresa, chamado no boot da aplicação.
 *
 * Desligada e sem BPM_TENANT_LEGACY_KEY (o padrão de hoje): nenhuma consulta ao banco, nenhum efeito.
 */
final class TenancyBoot
{
    private static bool $checked = false;

    public static function run(): void
    {
        if (self::$checked) {
            return;
        }
        self::$checked = true;

        $config = TenancyConfig::fromConfig();

        if ($ignored = $config->ignoredWhenDisabled()) {
            Log::warning('Multiempresa desligada: variáveis ignoradas.', ['variables' => $ignored]);
        }

        // Só a execução de `artisan migrate` pelo dono do banco (migrate.sh) dispensa G4 e G6: são verificações do ESTADO do banco
        // (tenant_id completo, RLS valendo para o papel) e a própria migration é o que as completa; o dono não passa por RLS sem FORCE.
        // Tráfego, filas e agendador nunca entram aqui.
        $migrating = self::migrationRun();
        $violations = BootGuard::violations(
            $config,
            $migrating || ($config->enabled && DataFoundation::ready()),
            $migrating || ($config->enabled && $config->strategy === 'shared+rls' && TenantRls::enforced()),
            ...self::tenantFacts($config),
        );

        // G8: cookie de sessão com domínio pai vazaria a sessão entre tenants (cada tenant tem o próprio host)
        if ($config->enabled && (string) config('session.domain') !== '') {
            $violations[] = 'G8: SESSION_DOMAIN preenchido; com multiempresa o cookie deve ficar no host de cada tenant (deixe vazio).';
        }

        if ($violations !== []) {
            throw new RuntimeException('Multiempresa recusada no boot: '.implode(' | ', $violations));
        }
    }

    /** `artisan migrate*` iniciado pelo migrate.sh (BPM_TENANCY_MIGRATING=1): nunca vale para requisição web, fila ou agendador. */
    public static function migrationRun(): bool
    {
        return PHP_SAPI === 'cli'
            && getenv('BPM_TENANCY_MIGRATING') === '1'
            && str_starts_with((string) ($_SERVER['argv'][1] ?? ''), 'migrate');
    }

    /** @return array{0: int|null, 1: bool|null} */
    private static function tenantFacts(TenancyConfig $config): array
    {
        // Só consulta quando a decisão depende do cadastro; banco indisponível ou migração pendente não derrubam o boot.
        if ($config->enabled || $config->legacyKey === '') {
            return [null, null];
        }
        try {
            if (! Schema::hasTable('tenant')) {
                return [null, null];
            }

            return [
                Tenant::query()->whereNotIn('status', [Tenant::STATUS_ARCHIVED, Tenant::STATUS_PROVISIONING])->count(),
                Tenant::query()->where('slug', $config->legacyKey)->exists(),
            ];
        } catch (Throwable) {
            return [null, null];
        }
    }

    /** Para testes: permite reavaliar o boot no mesmo processo. */
    public static function reset(): void
    {
        self::$checked = false;
        DataFoundation::reset();
    }
}
