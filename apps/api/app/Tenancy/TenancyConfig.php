<?php

namespace App\Tenancy;

use InvalidArgumentException;

/**
 * Configuração de multiempresa lida do ambiente (roadmap multi-tenant, seção 7).
 *
 * Só backend: nenhuma variável VITE_* participa. Valores estritos: qualquer coisa fora de true/false/1/0 recusa o boot
 * (nada de "on", "yes" ou "sim"). Padrão desligado: o comportamento atual (uma instância por organização, ADR-0019) não muda.
 */
final class TenancyConfig
{
    public const STRATEGIES = ['shared', 'shared+rls', 'hybrid'];

    public const RESOLUTION_MODES = ['host'];

    public function __construct(
        public readonly bool $enabled,
        public readonly string $strategy,
        public readonly string $resolutionMode,
        public readonly string $baseDomain,
        public readonly string $legacyKey,
        public readonly string $trustedProxies,
    ) {}

    /** @param array<string, mixed> $raw valores crus de config('bpm.tenancy') */
    public static function fromArray(array $raw): self
    {
        $enabled = self::strictBool($raw['enabled'] ?? false);
        $strategy = strtolower(trim((string) ($raw['strategy'] ?? 'shared')));
        $mode = strtolower(trim((string) ($raw['resolution_mode'] ?? 'host')));

        if (! in_array($strategy, self::STRATEGIES, true)) {
            throw new InvalidArgumentException('BPM_TENANCY_STRATEGY inválida: use shared, shared+rls ou hybrid.');
        }
        if (! in_array($mode, self::RESOLUTION_MODES, true)) {
            throw new InvalidArgumentException('BPM_TENANT_RESOLUTION_MODE inválido: só "host" é suportado.');
        }

        return new self(
            $enabled,
            $strategy,
            $mode,
            strtolower(trim((string) ($raw['base_domain'] ?? ''), " \t\n\r\0\x0B.")),
            strtolower(trim((string) ($raw['legacy_key'] ?? ''))),
            trim((string) ($raw['trusted_proxies'] ?? '*')),
        );
    }

    public static function fromConfig(): self
    {
        return self::fromArray((array) config('bpm.tenancy', []));
    }

    /** Aceita somente true/false/1/0 (sem diferenciar maiúsculas). Qualquer outro valor é ambíguo para uma chave de segurança. */
    public static function strictBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $normalized = strtolower(trim((string) $value));
        if ($normalized === '') {
            return false;
        }
        if (in_array($normalized, ['true', '1'], true)) {
            return true;
        }
        if (in_array($normalized, ['false', '0'], true)) {
            return false;
        }

        throw new InvalidArgumentException('BPM_MULTI_TENANT_ENABLED inválida: use somente true, false, 1 ou 0.');
    }

    /** true quando os proxies confiáveis são "qualquer um" (sem lista explícita). */
    public function trustsAnyProxy(): bool
    {
        return $this->trustedProxies === '*' || $this->trustedProxies === '**';
    }

    /** Variáveis do modo ligado preenchidas com a chave desligada: o boot avisa para não dar falsa sensação de configuração ativa. */
    public function ignoredWhenDisabled(): array
    {
        if ($this->enabled) {
            return [];
        }
        $ignored = [];
        if ($this->baseDomain !== '') {
            $ignored[] = 'BPM_TENANT_BASE_DOMAIN';
        }

        return $ignored;
    }
}
