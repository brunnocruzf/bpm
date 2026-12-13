<?php

namespace App\Settings\Types;

use App\Auth\AuthMethods;
use App\Auth\EntraAuthConfig;
use App\Auth\GoogleAuthConfig;
use App\Models\AppSetting;
use App\Models\User;
use App\Settings\SettingType;
use App\Support\ApiProblem;

/**
 * Provedor de identidade corporativa DESTA organização (ADR-0039): entra | google | none. É a escolha feita em
 * Configurações → Autenticação; sem escolha gravada vale BPM_IDENTITY_PROVIDER do ambiente (padrão entra). A gravação
 * passa por um endpoint próprio, que só aceita o provedor depois de validado e ativado (nunca por este normalize).
 */
class IdentityProviderSettings extends SettingType
{
    public const KEY = 'identity.provider';

    public const CHOICES = [AuthMethods::ENTRA, AuthMethods::GOOGLE, AuthMethods::PROVIDER_NONE];

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Autenticação — provedor de identidade';
    }

    public function defaults(): array
    {
        return ['provider' => ''];
    }

    /**
     * Para a tela: o provedor em vigor, se a organização já escolheu e se cada opção está pronta (validada e ativada, ou
     * configurada no ambiente). Só leitura; nada aqui é gravado.
     */
    public function present(array $value): array
    {
        return [
            ...$value,
            'effective' => AuthMethods::identityProvider(),
            'chosen' => AuthMethods::providerChosen(),
            'environment' => AuthMethods::environmentProvider(),
            'ready' => [
                AuthMethods::ENTRA => AuthMethods::entraConfigured(app(EntraAuthConfig::class)),
                AuthMethods::GOOGLE => GoogleAuthConfig::ready(),
                AuthMethods::PROVIDER_NONE => true,
            ],
        ];
    }

    public function normalize(array $input, array $current, User $by): array
    {
        $provider = strtolower(trim((string) ($input['provider'] ?? '')));
        if (! in_array($provider, self::CHOICES, true)) {
            throw ApiProblem::validation(['provider' => ['Escolha Microsoft Entra ID, Google Workspace ou nenhum.']]);
        }

        return ['provider' => $provider];
    }

    public function statusAfterSave(array $value): array
    {
        return match ($value['provider'] ?? '') {
            AuthMethods::ENTRA => [AppSetting::CONFIGURED, 'Microsoft Entra ID.'],
            AuthMethods::GOOGLE => [AppSetting::CONFIGURED, 'Google Workspace.'],
            AuthMethods::PROVIDER_NONE => [AppSetting::CONFIGURED, 'Nenhum provedor corporativo: somente conta local e SuperAdmin.'],
            default => [AppSetting::INCOMPLETE, 'Nenhum provedor escolhido: vale o padrão do ambiente.'],
        };
    }
}
