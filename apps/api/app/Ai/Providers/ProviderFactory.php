<?php

namespace App\Ai\Providers;

use App\Settings\Types\AiAgentSettings;
use App\Support\ApiProblem;

/**
 * Escolhe o driver pela configuração. Provedores reais ficam bloqueados (bpm.ai.real_providers) até a aprovação de DPO e
 * Segurança (ADR-0030): nenhuma chamada externa acontece antes disso, nem para teste de conexão.
 */
final class ProviderFactory
{
    /**
     * @param  array<string,mixed>  $config  valor efetivo de ai.agent (ou o bloco `fallback` dele)
     * @param  bool  $fallback  o simulador age como provedor reserva (marcadores #mock:primary_down e #mock:both_down)
     */
    public function make(array $config, bool $fallback = false): AiProvider
    {
        if (($config['provider'] ?? 'mock') === 'mock') {
            return new MockProvider($fallback);
        }
        if (! (bool) config('bpm.ai.real_providers')) {
            throw ApiProblem::conflict('Provedores reais do agente ainda não foram liberados nesta instalação (aprovação de DPO e Segurança pendente). Use o provedor de teste.', 'ai_provider_not_approved');
        }
        $key = AiAgentSettings::apiKey($config) ?? throw ApiProblem::conflict('Cadastre a chave de API do provedor.', 'ai_key_missing');

        return match ($config['provider']) {
            'anthropic' => new AnthropicProvider($key, (string) $config['model']),
            'openai_compatible' => new OpenAiCompatibleProvider((string) $config['baseUrl'], $key, (string) $config['model']),
            default => throw ApiProblem::conflict('Provedor desconhecido.', 'ai_provider_unknown'),
        };
    }
}
