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

    /**
     * Formato de chat completions compatível com a OpenAI (conforme o ticket B10): `tools` com type function; o modelo responde com
     * `tool_calls` (id, function.name, function.arguments em texto JSON); o resultado volta numa mensagem de papel `tool` com o
     * `tool_call_id`.
     */
    protected function toolBody(string $system, array $messages, array $tools, int $maxTokens): array
    {
        $wire = [['role' => 'system', 'content' => $system]];
        foreach ($messages as $m) {
            if ($m['role'] === 'user') {
                $wire[] = ['role' => 'user', 'content' => (string) $m['content']];
            } elseif ($m['role'] === 'tool') {
                $wire[] = ['role' => 'tool', 'tool_call_id' => (string) $m['callId'], 'content' => (string) $m['content']];
            } else {
                $calls = array_map(fn ($c) => ['id' => (string) $c['id'], 'type' => 'function', 'function' => ['name' => (string) $c['name'], 'arguments' => (string) json_encode($c['input'] === [] ? new \stdClass : $c['input'], JSON_UNESCAPED_UNICODE)]], (array) ($m['calls'] ?? []));
                $wire[] = array_filter(['role' => 'assistant', 'content' => trim((string) ($m['text'] ?? '')) === '' ? null : (string) $m['text'], 'tool_calls' => $calls === [] ? null : $calls], fn ($v, $k) => $k === 'content' || $v !== null, ARRAY_FILTER_USE_BOTH);
            }
        }

        return [
            'model' => $this->model, 'max_tokens' => $maxTokens, 'messages' => $wire,
            'tools' => array_map(fn ($t) => ['type' => 'function', 'function' => ['name' => $t['name'], 'description' => $t['description'], 'parameters' => $t['input_schema']]], $tools),
            'tool_choice' => 'auto',
        ];
    }

    protected function parseTurn(array $json): array
    {
        $calls = [];
        foreach ((array) ($json['choices'][0]['message']['tool_calls'] ?? []) as $c) {
            $arguments = json_decode((string) ($c['function']['arguments'] ?? ''), true);
            $calls[] = ['id' => (string) ($c['id'] ?? ''), 'name' => (string) ($c['function']['name'] ?? ''), 'input' => is_array($arguments) ? $arguments : []];
        }

        return ['text' => $this->textOf($json), 'calls' => $calls];
    }

    protected function textOf(array $json): string
    {
        return (string) ($json['choices'][0]['message']['content'] ?? '');
    }

    protected function usageOf(array $json): ?array
    {
        $prompt = $json['usage']['prompt_tokens'] ?? null;
        $cached = $json['usage']['prompt_tokens_details']['cached_tokens'] ?? null;
        // prompt_tokens inclui os tokens em cache; a entrada "normal" é a diferença. Sem o campo, nada de cache é registrado
        if (is_numeric($prompt) && is_numeric($cached)) {
            return self::usage(max(0, (int) $prompt - (int) $cached), $json['usage']['completion_tokens'] ?? null, $cached);
        }

        return self::usage($prompt, $json['usage']['completion_tokens'] ?? null);
    }
}
