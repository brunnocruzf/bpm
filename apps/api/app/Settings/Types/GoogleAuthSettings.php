<?php

namespace App\Settings\Types;

use App\Auth\AuthMethods;
use App\Models\AppSetting;
use App\Models\User;
use App\Settings\SettingType;
use App\Support\ApiProblem;

/**
 * Login Google Workspace (ADR-0043). Somente parâmetros NÃO secretos: o client ID do Google Identity Services e os
 * domínios do Workspace aceitos. Não há client secret (o botão devolve um ID token por callback). Só vale depois de
 * validada (descoberta OIDC + teste de login real) e ativada, como o login Entra.
 */
class GoogleAuthSettings extends SettingType
{
    public const KEY = 'google.auth';

    private const CLIENT_ID = '/^[0-9]+-[a-z0-9_-]+\.apps\.googleusercontent\.com$/i';

    private const DOMAIN = '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Google Workspace — login da aplicação';
    }

    public function requiresActivation(): bool
    {
        return true;
    }

    public function defaults(): array
    {
        return [
            'clientId' => '',
            'allowedDomains' => [],
            'autoProvision' => false,
            'checklist' => [
                'project' => false,
                'consentInternal' => false,
                'scopesBasic' => false,
                'webClient' => false,
                'origins' => false,
            ],
        ];
    }

    public function normalize(array $input, array $current, User $by): array
    {
        if (AuthMethods::providerChosen() && AuthMethods::identityProvider() === AuthMethods::GOOGLE) {
            // editar derruba a ativação (volta o ambiente) e deixaria o login em uso sem configuração
            throw ApiProblem::conflict('O Google Workspace é o provedor em uso. Escolha outro provedor para alterar esta configuração.', 'provider_in_use');
        }
        $errors = [];
        $value = $current;

        if (array_key_exists('clientId', $input)) {
            $id = strtolower(trim((string) $input['clientId']));
            if ($id !== '' && ! preg_match(self::CLIENT_ID, $id)) {
                $errors['clientId'][] = 'O ID do cliente termina em .apps.googleusercontent.com (Google Cloud → Credenciais).';
            }
            $value['clientId'] = $id;
        }
        if (array_key_exists('allowedDomains', $input)) {
            $list = array_values(array_unique(array_filter(array_map(fn ($d) => strtolower(trim((string) $d)), (array) $input['allowedDomains']))));
            foreach ($list as $d) {
                if (! preg_match(self::DOMAIN, $d)) {
                    $errors['allowedDomains'][] = "Domínio inválido: $d (use só o domínio, como suaempresa.com.br).";
                }
            }
            if (count($list) > 10) {
                $errors['allowedDomains'][] = 'No máximo 10 domínios.';
            }
            $value['allowedDomains'] = $list;
        }
        if (array_key_exists('autoProvision', $input)) {
            $value['autoProvision'] = filter_var($input['autoProvision'], FILTER_VALIDATE_BOOLEAN);
        }
        if (isset($input['checklist']) && is_array($input['checklist'])) {
            foreach (array_keys($this->defaults()['checklist']) as $item) {
                if (array_key_exists($item, $input['checklist'])) {
                    $value['checklist'][$item] = (bool) $input['checklist'][$item];
                }
            }
        }
        if ($errors) {
            throw ApiProblem::validation($errors);
        }

        return $value;
    }

    public function statusAfterSave(array $value): array
    {
        $missing = $this->missing($value);
        if ($missing) {
            return [AppSetting::INCOMPLETE, 'Faltam: '.implode(', ', $missing).'.'];
        }

        return [AppSetting::TEST_PENDING, 'Execute a validação (descoberta OIDC) e o teste de login.'];
    }

    /** @return list<string> */
    public function missing(array $value): array
    {
        $missing = [];
        if (empty($value['clientId'])) {
            $missing[] = 'ID do cliente';
        }
        if (empty($value['allowedDomains'])) {
            $missing[] = 'domínio do Workspace';
        }

        return $missing;
    }
}
