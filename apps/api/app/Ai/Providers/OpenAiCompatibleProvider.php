<?php

namespace App\Ai\Providers;

/** Servidor compatível com a API de chat da OpenAI (inclui servidores próprios); o endereço vem da configuração. */
final class OpenAiCompatibleProvider extends HttpProvider
{
    public function __construct(string $baseUrl, string $apiKey, string $model)
    {
        parent::__construct(rtrim($baseUrl, '/').'/chat/completions', $apiKey, $model);
    }

    protected function headers(): array
    {
        return ['Authorization' => 'Bearer '.$this->apiKey];
    }

    protected function body(string $system, string $user, int $maxTokens): array
    {
        return ['model' => $this->model, 'max_tokens' => $maxTokens, 'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]]];
    }

    protected function textOf(array $json): string
    {
        return (string) ($json['choices'][0]['message']['content'] ?? '');
    }
}
