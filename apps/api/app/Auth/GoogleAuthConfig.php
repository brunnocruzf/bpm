<?php

namespace App\Auth;

use App\Models\AppSetting;
use App\Settings\Types\GoogleAuthSettings;
use App\Tenancy\TenantCache;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Configuração efetiva do login Google: a da tela (Configurações → Autenticação) só vale depois de validada e ativada;
 * até lá vale a do ambiente (BPM_GOOGLE_*). Quem escolhe QUAL provedor está em uso é IdentityProviderSettings.
 */
final class GoogleAuthConfig
{
    private const CACHE_KEY = 'bpm:google-auth:active';

    /** @return array{client_id:string,allowed_domains:list<string>,auto_provision:bool} */
    public static function effective(): array
    {
        $setting = self::activeSetting();
        if ($setting !== null) {
            return [
                'client_id' => (string) ($setting['clientId'] ?? ''),
                'allowed_domains' => array_values(array_filter((array) ($setting['allowedDomains'] ?? []), fn ($d) => is_string($d) && $d !== '')),
                'auto_provision' => (bool) ($setting['autoProvision'] ?? false),
            ];
        }

        return [
            'client_id' => trim((string) config('bpm.auth.google.client_id', '')),
            'allowed_domains' => array_values(array_filter((array) config('bpm.auth.google.allowed_domains', []), fn ($d) => is_string($d) && $d !== '')),
            'auto_provision' => (bool) config('bpm.auth.google.auto_provision', false),
        ];
    }

    /** 'settings' (tela ativada) ou 'environment'. */
    public static function source(): string
    {
        return self::activeSetting() !== null ? 'settings' : 'environment';
    }

    /** Há client ID e ao menos um domínio (da tela ativada ou do ambiente)? */
    public static function ready(): bool
    {
        $cfg = self::effective();

        return $cfg['client_id'] !== '' && $cfg['allowed_domains'] !== [];
    }

    /** @return array<string,mixed>|null valor da configuração ativada e validada, ou null */
    private static function activeSetting(): ?array
    {
        try {
            $data = Cache::remember(TenantCache::prefix().self::CACHE_KEY, 30, function () {
                $setting = AppSetting::where('key', GoogleAuthSettings::KEY)->first();

                return $setting && $setting->activated_at && $setting->status === AppSetting::CONFIGURED ? ($setting->value ?? []) : false;
            });
        } catch (Throwable) {
            return null; // banco indisponível: mantém a configuração do ambiente
        }

        return is_array($data) ? $data : null;
    }

    public static function forget(): void
    {
        Cache::forget(TenantCache::prefix().self::CACHE_KEY);
    }
}
