<?php

namespace App\Auth;

use App\Models\AppSetting;
use App\Settings\Types\IdentityProviderSettings;
use App\Tenancy\TenantCache;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * Métodos de login disponíveis (simultâneos — ADR-0015). Decisão de PLATAFORMA (env), nunca da tela:
 *  - entra:      sempre que houver configuração Entra (ativada em Configurações ou do ambiente);
 *  - demo:       visitante com usuários fictícios — somente fora de produção e nunca numa instância que
 *                aponta para a demonstração separada (BPM_DEMO_URL; ADR-0022);
 *  - superadmin: usuário e senha locais de emergência — desabilitado por padrão; em produção exige
 *                lista de IPs permitidos.
 *  - local: contas locais provisionadas por administradores, autenticadas por sessão HttpOnly.
 *  - google:     Google Workspace (ADR-0042/0039): só quando o provedor da organização é o Google. Entra e Google nunca
 *                coexistem; o provedor é escolhido em Configurações → Autenticação (BPM_IDENTITY_PROVIDER só é o padrão
 *                enquanto nada foi escolhido). O ID token do Google é trocado uma única vez por sessão opaca (GoogleUserAuth).
 * O SPA apenas reflete /public/auth-config; quem aceita ou recusa o token é o servidor. A tela de login
 * mostra só Entra e conta local; visitante (/demo) e SuperAdmin (/superadmin) têm endereço próprio.
 */
final class AuthMethods
{
    public const ENTRA = 'entra';

    public const DEMO = 'demo';

    public const SUPERADMIN = 'superadmin';

    public const LOCAL = 'local';

    public const GOOGLE = 'google';

    /** Provedor corporativo desligado: só conta local e SuperAdmin. */
    public const PROVIDER_NONE = 'none';

    private const PROVIDER_CACHE_KEY = 'bpm:identity-provider:chosen';

    /**
     * Provedor de identidade corporativa DESTA organização (ADR-0042/0039). Um só por vez: o estado "dois ligados" não é
     * representável. Vale a escolha gravada em Configurações → Autenticação; sem escolha, BPM_IDENTITY_PROVIDER do ambiente
     * (padrão entra). Valor desconhecido falha fechado (none).
     */
    public static function identityProvider(): string
    {
        return self::normalizeProvider(self::chosenProvider() ?? (string) config('bpm.auth.identity_provider', self::ENTRA));
    }

    /** Provedor do ambiente (BPM_IDENTITY_PROVIDER), ignorando a escolha da tela. */
    public static function environmentProvider(): string
    {
        return self::normalizeProvider((string) config('bpm.auth.identity_provider', self::ENTRA));
    }

    /** A organização já escolheu um provedor na tela (ou ainda vale o padrão do ambiente)? */
    public static function providerChosen(): bool
    {
        return self::chosenProvider() !== null;
    }

    private static function normalizeProvider(string $value): string
    {
        $value = mb_strtolower(trim($value));

        return in_array($value, [self::ENTRA, self::GOOGLE], true) ? $value : self::PROVIDER_NONE;
    }

    /** Escolha gravada na tela (entra|google|none) ou null. Cache curto; banco indisponível = sem escolha. */
    private static function chosenProvider(): ?string
    {
        try {
            $value = Cache::remember(TenantCache::prefix().self::PROVIDER_CACHE_KEY, 30, function () {
                $setting = AppSetting::where('key', IdentityProviderSettings::KEY)->first();
                $provider = (string) ($setting?->value['provider'] ?? '');

                return in_array($provider, IdentityProviderSettings::CHOICES, true) ? $provider : false;
            });
        } catch (Throwable) {
            return null;
        }

        return is_string($value) ? $value : null;
    }

    public static function forgetProvider(): void
    {
        Cache::forget(TenantCache::prefix().self::PROVIDER_CACHE_KEY);
    }

    /** Falha cedo (boot) em combinações inseguras. */
    public static function assertSafeConfiguration(): void
    {
        // Login Google sem lista de domínios aceitaria qualquer conta Google (inclusive @gmail.com): nunca sobe.
        // Só o ambiente conta aqui (o boot não consulta o banco); a tela exige domínio para validar e ativar.
        if (self::environmentProvider() === self::GOOGLE && trim((string) config('bpm.auth.google.client_id', '')) !== '' && ! array_filter((array) config('bpm.auth.google.allowed_domains', []))) {
            throw new RuntimeException('BPM_IDENTITY_PROVIDER=google exige BPM_GOOGLE_ALLOWED_DOMAINS (domínios do Workspace aceitos no login).');
        }
        if (! app()->environment('production')) {
            return;
        }
        if (config('bpm.auth.driver') === 'dev' || (bool) config('bpm.auth.demo.enabled')) {
            throw new RuntimeException('BPM_AUTH_DRIVER=dev / BPM_DEMO_LOGIN_ENABLED é proibido em produção (use BPM_DEMO_URL para apontar para o ambiente de demonstração).');
        }
        if ((bool) config('bpm.auth.superadmin.enabled') && ! self::allowedIps()) {
            throw new RuntimeException('BPM_SUPERADMIN_LOGIN_ENABLED em produção exige BPM_SUPERADMIN_ALLOWED_IPS.');
        }
    }

    /**
     * Quem define BPM_DEMO_URL declara que a demonstração é OUTRA instância (dados isolados; ADR-0022): aqui o
     * visitante nunca vale, mesmo com BPM_AUTH_DRIVER=dev esquecido. Um valor inválido também desliga (falha fechada).
     */
    public static function demoEnabled(): bool
    {
        return ! app()->environment('production')
            && trim((string) config('bpm.auth.demo.url', '')) === ''
            && (config('bpm.auth.driver') === 'dev' || (bool) config('bpm.auth.demo.enabled'));
    }

    /** Instância dedicada à demonstração (chave de organização reservada "demo"): o SPA abre em /demo. */
    public static function demoInstance(): bool
    {
        return config('bpm.organization.key') === 'demo' && self::demoEnabled();
    }

    /** Link externo para um ambiente de demonstração separado (somente http/https). */
    public static function demoUrl(): ?string
    {
        $url = trim((string) config('bpm.auth.demo.url', ''));

        return $url !== '' && filter_var($url, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $url) ? $url : null;
    }

    /** SuperAdmin habilitado E permitido para o IP da requisição. */
    public static function superAdminEnabled(?Request $request = null): bool
    {
        if (! (bool) config('bpm.auth.superadmin.enabled')) {
            return false;
        }
        $allowed = self::allowedIps();
        if (! $allowed) {
            return true;
        }
        $ip = $request?->ip();

        return $ip !== null && IpUtils::checkIp($ip, $allowed);
    }

    /** Login Google ligado: é o provedor da organização + client ID + ao menos um domínio aceito (tela ativada ou ambiente). */
    public static function googleEnabled(): bool
    {
        return self::identityProvider() === self::GOOGLE && GoogleAuthConfig::ready();
    }

    /** @return list<string> */
    public static function googleAllowedDomains(): array
    {
        return GoogleAuthConfig::effective()['allowed_domains'];
    }

    public static function entraEnabled(EntraAuthConfig $config): bool
    {
        return self::identityProvider() === self::ENTRA && self::entraConfigured($config);
    }

    /** Há parâmetros do Entra utilizáveis (configuração ativada na tela ou variáveis do ambiente)? Independe do provedor escolhido. */
    public static function entraConfigured(EntraAuthConfig $config): bool
    {
        if ($config->spaConfig() !== null) {
            return true;
        }
        $env = (array) config('bpm.auth.entra');

        return ! empty($env['tenant_id']) && ! empty($env['audiences']);
    }

    /** @return list<string> */
    private static function allowedIps(): array
    {
        return array_values(array_filter((array) config('bpm.auth.superadmin.allowed_ips', []), fn ($v) => is_string($v) && $v !== ''));
    }
}
