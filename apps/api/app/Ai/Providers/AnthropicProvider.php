<?php

namespace App\Ai\Providers;

/** Anthropic Messages API (chave em x-api-key; o corpo nunca leva a chave). */
final class AnthropicProvider extends HttpProvider
{
    public function __construct(string $apiKey, string $model)
    {
        parent::__construct('https://api.anthropic.com/v1/messages', $apiKey, $model);
    }

    protected function headers(): array
    {
        return ['x-api-key' => $this->apiKey, 'anthropic-version' => '2023-06-01'];
    }

    protected function body(string $system, string $user, int $maxTokens): array
    {
        return ['model' => $this->model, 'max_tokens' => $maxTokens, 'system' => $system, 'messages' => [['role' => 'user', 'content' => $user]]];
    }

    protected function textOf(array $json): string
    {
        return collect($json['content'] ?? [])->where('type', 'text')->pluck('text')->implode("\n");
    }
}
