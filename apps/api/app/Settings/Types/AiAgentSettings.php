<?php

namespace App\Settings\Types;

use App\Models\User;
use App\Settings\SecretStore;
use App\Settings\SettingType;
use App\Support\ApiProblem;

/**
 * Agente de BPMN (ADR-0030, F1): provedor, modelo, limites e a guarda das conversas. A chave de API é somente escrita
 * (SecretStore, referência db:/file:) e nunca sai em resposta, log ou auditoria. O teste de conexão vale só para os
 * valores salvos: provedor, endereço, modelo e chave entram na impressão digital; mudou algum, o teste deixa de valer.
 */
class AiAgentSettings extends SettingType
{
    public const KEY = 'ai.agent';

    public const PROVIDERS = ['anthropic', 'openai_compatible', 'mock'];

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Agente de BPMN (IA)';
    }

    public function defaults(): array
    {
        return [
            'enabled' => false, 'provider' => 'anthropic', 'baseUrl' => null, 'model' => 'claude-sonnet-5-5',
            'requestsPerUserPerDay' => 30, 'maxPromptCharacters' => 2000, 'retentionDays' => 30,
            'secretRef' => null, 'keyRevision' => 0, 'secretUpdatedByName' => null, 'test' => null,
        ];
    }

    /** @param array<string,mixed> $value */
    public static function fingerprint(array $value): string
    {
        return hash('sha256', implode('|', [$value['provider'] ?? '', $value['baseUrl'] ?? '', $value['model'] ?? '', (int) ($value['keyRevision'] ?? 0)]));
    }

    /** @param array<string,mixed> $value */
    public static function testIsCurrent(array $value): bool
    {
        $test = $value['test'] ?? null;

        return is_array($test) && ($test['fingerprint'] ?? null) === self::fingerprint($value);
    }

    public function normalize(array $input, array $current, User $by): array
    {
        $errors = [];
        $enabled = $input['enabled'] ?? null;
        if (! is_bool($enabled)) {
            $errors['enabled'] = ['Informe se o agente fica ligado.'];
        }
        $provider = $input['provider'] ?? null;
        if (! is_string($provider) || ! in_array($provider, self::PROVIDERS, true)) {
            $errors['provider'] = ['Escolha um provedor da lista.'];
        }
        $model = is_string($input['model'] ?? null) ? trim($input['model']) : '';
        if ($model === '' || mb_strlen($model) > 120) {
            $errors['model'] = ['Informe o modelo (até 120 caracteres).'];
        }
        $baseUrl = $input['baseUrl'] ?? null;
        if ($provider === 'openai_compatible') {
            if (! is_string($baseUrl) || ! filter_var($baseUrl, FILTER_VALIDATE_URL) || ! preg_match('#^https?://#i', $baseUrl) || mb_strlen($baseUrl) > 500) {
                $errors['baseUrl'] = ['Informe o endereço do serviço (https://...).'];
            }
        } else {
            $baseUrl = null;
        }
        $limits = [];
        foreach ([['requestsPerUserPerDay', 1, 500], ['maxPromptCharacters', 1, 20000], ['retentionDays', 1, 365]] as [$name, $min, $max]) {
            $v = $input[$name] ?? $current[$name];
            if (! is_int($v) || $v < $min || $v > $max) {
                $errors[$name] = ["Informe um número inteiro de $min a $max."];
            }
            $limits[$name] = $v;
        }
        $apiKey = $input['apiKey'] ?? null;
        if ($apiKey !== null && (! is_string($apiKey) || mb_strlen($apiKey) > 4096)) {
            $errors['apiKey'] = ['Chave inválida.'];
        }
        if ($errors) {
            throw ApiProblem::validation($errors);
        }

        $value = [
            ...$current, 'enabled' => $enabled, 'provider' => $provider, 'baseUrl' => $baseUrl, 'model' => $model, ...$limits,
        ];
        if (is_string($apiKey) && trim($apiKey) !== '') {
            $value['secretRef'] = app(SecretStore::class)->put(self::KEY, trim($apiKey), $by, $current['secretRef'] ?? null);
            $value['keyRevision'] = (int) ($current['keyRevision'] ?? 0) + 1;
            $value['secretUpdatedByName'] = $by->name;
        }
        if ($provider !== 'mock' && $enabled && empty($value['secretRef'])) {
            throw ApiProblem::validation(['apiKey' => ['Cadastre a chave de API antes de ligar o agente.']]);
        }
        if ($enabled && ! self::testIsCurrent($value)) {
            throw ApiProblem::validation(['enabled' => ['Teste a conexão com os valores salvos antes de ligar o agente.']]);
        }

        return $value;
    }

    public function statusAfterSave(array $value): array
    {
        return empty($value['enabled']) ? ['disabled', null] : ['configured', null];
    }

    public function redactedForHistory(array $value): array
    {
        return array_diff_key($value, array_flip(['secretRef', 'test']));
    }

    public function present(array $value): array
    {
        return array_diff_key($value, array_flip(['secretRef', 'test']));
    }

    /**
     * Forma pública do contrato (AiAgentConfig).
     *
     * @param  array<string,mixed>  $value
     * @return array<string,mixed>
     */
    public static function config(array $value, int $version, bool $demo): array
    {
        $secrets = app(SecretStore::class);
        $meta = $secrets->describe($value['secretRef'] ?? null);
        $test = $value['test'] ?? null;

        return [
            'enabled' => (bool) $value['enabled'], 'provider' => $value['provider'], 'baseUrl' => $value['baseUrl'], 'model' => $value['model'],
            'requestsPerUserPerDay' => $value['requestsPerUserPerDay'], 'maxPromptCharacters' => $value['maxPromptCharacters'], 'retentionDays' => $value['retentionDays'],
            'demo' => $demo,
            'secret' => [
                'configured' => $meta['configured'], 'source' => $meta['source'], 'updatedAt' => $meta['updatedAt'],
                'updatedByName' => $meta['configured'] ? ($value['secretUpdatedByName'] ?? null) : null,
            ],
            'lastConnectionTest' => is_array($test) ? ['current' => self::testIsCurrent($value)] + array_diff_key($test, ['fingerprint' => 1]) : null,
            'version' => $version,
        ];
    }

    /** Valor da chave (somente para o driver do provedor). */
    public static function apiKey(array $value): ?string
    {
        return app(SecretStore::class)->get($value['secretRef'] ?? null);
    }
}
