<?php

namespace Tests\Unit;

use App\Tenancy\BootGuard;
use App\Tenancy\HostNormalizer;
use App\Tenancy\TenancyConfig;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TenancyConfigTest extends TestCase
{
    public function test_default_is_disabled_legacy_mode(): void
    {
        $config = TenancyConfig::fromArray([]);

        $this->assertFalse($config->enabled);
        $this->assertSame('shared', $config->strategy);
        $this->assertTrue($config->trustsAnyProxy());
        $this->assertSame([], BootGuard::violations($config, false, false, null, null));
    }

    /** @return array<string, array{0: mixed, 1: bool}> */
    public static function validFlags(): array
    {
        return ['true' => ['true', true], 'TRUE' => ['TRUE', true], '1' => ['1', true], 'false' => ['false', false], '0' => ['0', false], 'vazio' => ['', false], 'bool' => [true, true]];
    }

    #[DataProvider('validFlags')]
    public function test_strict_flag_accepts_only_true_false_1_0(mixed $raw, bool $expected): void
    {
        $this->assertSame($expected, TenancyConfig::fromArray(['enabled' => $raw])->enabled);
    }

    /** @return array<string, array{0: string}> */
    public static function ambiguousFlags(): array
    {
        return ['on' => ['on'], 'yes' => ['yes'], 'sim' => ['sim'], 'enabled' => ['enabled'], '2' => ['2']];
    }

    #[DataProvider('ambiguousFlags')]
    public function test_ambiguous_flag_values_refuse_the_boot(string $raw): void
    {
        $this->expectException(InvalidArgumentException::class);

        TenancyConfig::fromArray(['enabled' => $raw]);
    }

    public function test_unknown_strategy_and_resolution_mode_are_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TenancyConfig::fromArray(['strategy' => 'schema-per-tenant']);
    }

    public function test_only_host_resolution_is_supported(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TenancyConfig::fromArray(['resolution_mode' => 'header']);
    }

    public function test_enabled_is_refused_until_the_data_foundation_exists(): void
    {
        $config = TenancyConfig::fromArray(['enabled' => 'true', 'base_domain' => 'tmsa.ind.br', 'trusted_proxies' => '10.0.0.0/8']);

        $violations = BootGuard::violations($config, false, false, null, null);

        $this->assertCount(1, $violations);
        $this->assertStringStartsWith('G4', $violations[0]);
        $this->assertSame([], BootGuard::violations($config, true, false, null, null));
    }

    public function test_enabled_requires_base_domain_explicit_proxies_and_rls_for_shared_rls(): void
    {
        $config = TenancyConfig::fromArray(['enabled' => '1', 'strategy' => 'shared+rls']);

        $codes = array_map(fn (string $v) => substr($v, 0, 2), BootGuard::violations($config, true, false, null, null));

        $this->assertSame(['G5', 'G6', 'G7'], $codes);
    }

    public function test_disabled_with_several_tenants_or_unknown_legacy_key_is_refused(): void
    {
        $config = TenancyConfig::fromArray(['enabled' => 'false', 'legacy_key' => 'tmsa']);

        $this->assertStringStartsWith('G2', BootGuard::violations($config, false, false, 2, true)[0]);
        $this->assertStringStartsWith('G3', BootGuard::violations($config, false, false, 1, false)[0]);
        $this->assertSame([], BootGuard::violations($config, false, false, 1, true));
        // sem BPM_TENANT_LEGACY_KEY o modo legado implícito de hoje não é avaliado
        $this->assertSame([], BootGuard::violations(TenancyConfig::fromArray([]), false, false, 5, false));
    }

    public function test_variables_ignored_while_disabled_are_reported(): void
    {
        $this->assertSame(['BPM_TENANT_BASE_DOMAIN'], TenancyConfig::fromArray(['base_domain' => 'tmsa.ind.br'])->ignoredWhenDisabled());
        $this->assertSame([], TenancyConfig::fromArray(['enabled' => 'true', 'base_domain' => 'tmsa.ind.br'])->ignoredWhenDisabled());
    }

    /** @return array<string, array{0: string|null, 1: string|null}> */
    public static function hosts(): array
    {
        return [
            'minúsculas' => ['BPM.Tmsa.Ind.BR', 'bpm.tmsa.ind.br'],
            'porta' => ['bpm.tmsa.ind.br:8443', 'bpm.tmsa.ind.br'],
            'ponto final' => ['bpm.tmsa.ind.br.', 'bpm.tmsa.ind.br'],
            'idn' => ['bpm-ação.tmsa.ind.br', 'xn--bpm-ao-7ta5a.tmsa.ind.br'],
            'nulo' => [null, null],
            'vazio' => ['', null],
            'ipv6' => ['[::1]:80', null],
            'duas portas' => ['a.b:80:90', null],
            'porta inválida' => ['a.b:abc', null],
            'barra' => ['a.b/evil', null],
            'arroba' => ['user@a.b', null],
            'espaço' => ['a b.com', null],
            'rótulo vazio' => ['a..b', null],
            'hífen na ponta' => ['-a.b', null],
        ];
    }

    #[DataProvider('hosts')]
    public function test_host_is_normalized_or_refused(?string $raw, ?string $expected): void
    {
        $this->assertSame($expected, HostNormalizer::normalize($raw));
    }

    public function test_suffix_lookalike_is_a_different_host(): void
    {
        // a resolução compara por igualdade: o sufixo malicioso é outro host, nunca "o mesmo domínio"
        $this->assertNotSame('bpm.tmsa.ind.br', HostNormalizer::normalize('bpm.tmsa.ind.br.atacante.com'));
    }
}
