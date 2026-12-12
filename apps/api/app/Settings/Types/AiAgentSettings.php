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

    public const CURRENCIES = ['BRL', 'USD'];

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
            'applyMode' => 'confirm',
            'inputPricePerMillion' => null, 'outputPricePerMillion' => null, 'cacheReadPricePerMillion' => null, 'cacheWritePricePerMillion' => null, 'currency' => 'BRL',
            'fallback' => self::fallbackDefaults(),
            'secretRef' => null, 'keyRevision' => 0, 'secretUpdatedByName' => null, 'test' => null,
        ];
    }

    /** @return array<string,mixed> provedor reserva (B03): nasce desligado, com chave e teste próprios */
    public static function fallbackDefaults(): array
    {
        return ['enabled' => false, 'provider' => 'anthropic', 'baseUrl' => null, 'model' => 'claude-sonnet-5-5', 'secretRef' => null, 'keyRevision' => 0, 'secretUpdatedByName' => null, 'test' => null];
    }

    /** Falhas do provedor em que a reserva entra em ação; credencial inválida e destino bloqueado nunca (esconderiam erro de configuração do principal). */
    public const FALLBACK_CODES = ['provider_error', 'timeout', 'throttled'];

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
        // preço opcional (B01): só alimenta o custo estimado das métricas; não entra na impressão digital do teste de conexão
        $prices = [];
        foreach (['inputPricePerMillion', 'outputPricePerMillion', 'cacheReadPricePerMillion', 'cacheWritePricePerMillion'] as $name) {
            $v = array_key_exists($name, $input) ? $input[$name] : ($current[$name] ?? null);
            if ($v !== null && (! (is_int($v) || is_float($v)) || $v < 0 || $v > 1000000)) {
                $errors[$name] = ['Informe um valor de 0 a 1.000.000 ou deixe em branco.'];
            }
            $prices[$name] = $v === null ? null : round((float) $v, 4);
        }
        $currency = $input['currency'] ?? ($current['currency'] ?? 'BRL');
        if (! is_string($currency) || ! in_array($currency, self::CURRENCIES, true)) {
            $errors['currency'] = ['Escolha BRL ou USD.'];
        }
        $applyMode = array_key_exists('applyMode', $input) ? $input['applyMode'] : ($current['applyMode'] ?? 'confirm');
        if (! in_array($applyMode, ['confirm', 'auto_low_risk'], true)) {
            $errors['applyMode'] = ['Escolha como aplicar as mudanças propostas pelo agente.'];
        }
        $fallback = $this->normalizeFallback($input, (array) ($current['fallback'] ?? []), $by, $errors);
        $apiKey = $input['apiKey'] ?? null;
        if ($apiKey !== null && (! is_string($apiKey) || mb_strlen($apiKey) > 4096)) {
            $errors['apiKey'] = ['Chave inválida.'];
        }
        if ($errors) {
            throw ApiProblem::validation($errors);
        }

        $value = [
            ...$current, 'enabled' => $enabled, 'provider' => $provider, 'baseUrl' => $baseUrl, 'model' => $model, ...$limits, ...$prices, 'currency' => $currency, 'fallback' => $fallback,
            'applyMode' => $applyMode,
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

    /**
     * Provedor reserva (B03). Sem a chave `fallback` no pedido, nada muda. Mesmas validações do principal; a chave é só escrita
     * e fica numa referência própria; mudar provedor, endereço, modelo ou chave da reserva invalida o teste dela.
     *
     * @param  array<string,mixed>  $input
     * @param  array<string,mixed>  $current
     * @param  array<string,list<string>>  $errors
     * @return array<string,mixed>
     */
    private function normalizeFallback(array $input, array $current, User $by, array &$errors): array
    {
        $current = array_replace(self::fallbackDefaults(), $current);
        if (! array_key_exists('fallback', $input)) {
            return $current;
        }
        $in = $input['fallback'];
        if (! is_array($in)) {
            $errors['fallback'] = ['Informe a configuração do provedor reserva.'];

            return $current;
        }
        $enabled = $in['enabled'] ?? $current['enabled'];
        if (! is_bool($enabled)) {
            $errors['fallback.enabled'] = ['Informe se a reserva fica ligada.'];
        }
        $provider = $in['provider'] ?? $current['provider'];
        if (! is_string($provider) || ! in_array($provider, self::PROVIDERS, true)) {
            $errors['fallback.provider'] = ['Escolha um provedor da lista.'];
        }
        $model = is_string($in['model'] ?? $current['model']) ? trim((string) ($in['model'] ?? $current['model'])) : '';
        if ($model === '' || mb_strlen($model) > 120) {
            $errors['fallback.model'] = ['Informe o modelo (até 120 caracteres).'];
        }
        $baseUrl = array_key_exists('baseUrl', $in) ? $in['baseUrl'] : $current['baseUrl'];
        if ($provider === 'openai_compatible') {
            if (! is_string($baseUrl) || ! filter_var($baseUrl, FILTER_VALIDATE_URL) || ! preg_match('#^https?://#i', $baseUrl) || mb_strlen($baseUrl) > 500) {
                $errors['fallback.baseUrl'] = ['Informe o endereço do serviço (https://...).'];
            }
        } else {
            $baseUrl = null;
        }
        $apiKey = $in['apiKey'] ?? null;
        if ($apiKey !== null && (! is_string($apiKey) || mb_strlen($apiKey) > 4096)) {
            $errors['fallback.apiKey'] = ['Chave inválida.'];
        }
        if ($errors) {
            return $current;
        }
        $value = [...$current, 'enabled' => $enabled, 'provider' => $provider, 'baseUrl' => $baseUrl, 'model' => $model];
        if (is_string($apiKey) && trim($apiKey) !== '') {
            $value['secretRef'] = app(SecretStore::class)->put(self::KEY.'.fallback', trim($apiKey), $by, $current['secretRef'] ?? null);
            $value['keyRevision'] = (int) ($current['keyRevision'] ?? 0) + 1;
            $value['secretUpdatedByName'] = $by->name;
        }
        if ($enabled && $provider !== 'mock' && empty($value['secretRef'])) {
            throw ApiProblem::validation(['fallback.apiKey' => ['Cadastre a chave de API da reserva antes de ligá-la.']]);
        }
        if ($enabled && ! self::testIsCurrent($value)) {
            throw ApiProblem::validation(['fallback.enabled' => ['Teste a conexão da reserva com os valores salvos antes de ligá-la.']]);
        }

        return $value;
    }

    /** @param array<string,mixed> $value */
    private static function withoutSecrets(array $value): array
    {
        $value = array_diff_key($value, array_flip(['secretRef', 'test']));
        if (isset($value['fallback']) && is_array($value['fallback'])) {
            $value['fallback'] = array_diff_key($value['fallback'], array_flip(['secretRef', 'test']));
        }

        return $value;
    }

    public function statusAfterSave(array $value): array
    {
        return empty($value['enabled']) ? ['disabled', null] : ['configured', null];
    }

    public function redactedForHistory(array $value): array
    {
        return self::withoutSecrets($value);
    }

    public function present(array $value): array
    {
        return self::withoutSecrets($value);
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
            'applyMode' => $value['applyMode'] ?? 'confirm',
            'inputPricePerMillion' => $value['inputPricePerMillion'] ?? null, 'outputPricePerMillion' => $value['outputPricePerMillion'] ?? null,
            'cacheReadPricePerMillion' => $value['cacheReadPricePerMillion'] ?? null, 'cacheWritePricePerMillion' => $value['cacheWritePricePerMillion'] ?? null, 'currency' => $value['currency'] ?? 'BRL',
            'fallback' => self::fallbackConfig($value['fallback'] ?? []),
            'demo' => $demo,
            'secret' => [
                'configured' => $meta['configured'], 'source' => $meta['source'], 'updatedAt' => $meta['updatedAt'],
                'updatedByName' => $meta['configured'] ? ($value['secretUpdatedByName'] ?? null) : null,
            ],
            'lastConnectionTest' => is_array($test) ? ['current' => self::testIsCurrent($value)] + array_diff_key($test, ['fingerprint' => 1]) : null,
            'version' => $version,
        ];
    }

    /**
     * Forma pública da reserva: nunca a chave, só metadados do segredo.
     *
     * @param  array<string,mixed>  $fallback
     * @return array<string,mixed>
     */
    public static function fallbackConfig(array $fallback): array
    {
        $fallback = array_replace(self::fallbackDefaults(), $fallback);
        $meta = app(SecretStore::class)->describe($fallback['secretRef'] ?? null);
        $test = $fallback['test'] ?? null;

        return [
            'enabled' => (bool) $fallback['enabled'], 'provider' => $fallback['provider'], 'baseUrl' => $fallback['baseUrl'], 'model' => $fallback['model'],
            'secret' => ['configured' => $meta['configured'], 'source' => $meta['source'], 'updatedAt' => $meta['updatedAt'], 'updatedByName' => $meta['configured'] ? ($fallback['secretUpdatedByName'] ?? null) : null],
            'secretConfigured' => $meta['configured'],
            'lastConnectionTest' => is_array($test) ? ['current' => self::testIsCurrent($fallback)] + array_diff_key($test, ['fingerprint' => 1]) : null,
        ];
    }

    /** Valor da chave (somente para o driver do provedor). */
    public static function apiKey(array $value): ?string
    {
        return app(SecretStore::class)->get($value['secretRef'] ?? null);
    }
}
