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
    /** Fase 2 (tenant_id obrigatório em todo o domínio) e RLS ainda não existem: ligar a chave é recusado. */
    public const DATA_FOUNDATION_READY = false;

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

        $violations = BootGuard::violations(
            $config,
            self::DATA_FOUNDATION_READY,
            $config->enabled && $config->strategy === 'shared+rls' && TenantRls::enforced(),
            ...self::tenantFacts($config),
        );

        if ($violations !== []) {
            throw new RuntimeException('Multiempresa recusada no boot: '.implode(' | ', $violations));
        }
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
    }
}
