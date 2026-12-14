<?php

namespace App\Settings;

use InvalidArgumentException;

/**
 * Dono de cada configuração (decisão D3, ADR-0048): da PLATAFORMA (uma só para a instância inteira) ou do CLIENTE (uma por tenant).
 * Toda chave nova precisa estar aqui: o teste SettingScopeTest falha para tipo de configuração sem dono, e a configuração do cliente
 * nunca é herdada da plataforma (um tenant novo nasce com os padrões neutros do tipo).
 */
final class SettingScope
{
    public const PLATFORM = 'platform';

    public const TENANT = 'tenant';

    /** @var array<string, self::PLATFORM|self::TENANT> */
    public const SCOPES = [
        // plataforma: o agente de backup e o agendador são da instância (o backup leva todos os tenants) e rodam sem contexto de tenant
        'backups' => self::PLATFORM,
        // cliente
        'ai.agent' => self::TENANT,
        'attachments.storage' => self::TENANT,
        'audit.retention' => self::TENANT,
        'branding' => self::TENANT,
        'catalog.categories' => self::TENANT,
        'email' => self::TENANT,
        'entra.auth' => self::TENANT,
        'entra.directory' => self::TENANT,
        'flows.publishing' => self::TENANT,
        'forms.packages' => self::TENANT,
        'google.auth' => self::TENANT,
        'google.directory' => self::TENANT,
        'identity.provider' => self::TENANT,
        'notifications.teams' => self::TENANT,
        'reports' => self::TENANT,
    ];

    public static function of(string $key): string
    {
        return self::SCOPES[$key] ?? throw new InvalidArgumentException("Configuração \"{$key}\" sem dono (plataforma ou cliente): classifique em App\Settings\SettingScope.");
    }

    public static function isPlatform(string $key): bool
    {
        return self::of($key) === self::PLATFORM;
    }
}
