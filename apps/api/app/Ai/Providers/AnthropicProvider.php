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

    /** Tamanho mínimo (tokens estimados) do prompt estático para marcar o ponto de cache: o maior mínimo documentado entre os modelos (a confirmar por modelo; ver ADR-0030). */
    public const MIN_CACHEABLE_TOKENS = 2048;

    /**
     * O prompt do sistema vai como lista de blocos de texto; o bloco estático ganha `cache_control` efêmero (um ponto de cache do prefixo
     * ferramentas + sistema). Sem o marcador quando o cache está desligado (`BPM_AI_PROMPT_CACHE`) ou o prompt é menor que o mínimo.
     *
     * @return string|list<array<string,mixed>>
     */
    private function systemBlocks(string $system): string|array
    {
        if (! (bool) config('bpm.ai.prompt_cache', true) || (int) ceil(strlen($system) / 3.5) < self::MIN_CACHEABLE_TOKENS) {
            return $system;
        }

        return [['type' => 'text', 'text' => $system, 'cache_control' => ['type' => 'ephemeral']]];
    }

    /**
     * Formato da API de Mensagens da Anthropic (conforme o ticket B10): `tools` com name, description e input_schema; o modelo responde
     * com blocos `text` e `tool_use` (id, name, input); o resultado volta numa mensagem de usuário com blocos `tool_result`
     * (tool_use_id, content). Os resultados de uma mesma volta vão juntos numa só mensagem de usuário.
     */
    protected function toolBody(string $system, array $messages, array $tools, int $maxTokens): array
    {
        $wire = [];
        $count = count($messages);
        for ($i = 0; $i < $count; $i++) {
            $m = $messages[$i];
            if ($m['role'] === 'tool') {
                $results = [];
                while ($i < $count && $messages[$i]['role'] === 'tool') {
                    $results[] = ['type' => 'tool_result', 'tool_use_id' => (string) $messages[$i]['callId'], 'content' => (string) $messages[$i]['content']];
                    $i++;
                }
                $i--;
                $wire[] = ['role' => 'user', 'content' => $results];

                continue;
            }
            if ($m['role'] === 'user') {
                $wire[] = ['role' => 'user', 'content' => (string) $m['content']];

                continue;
            }
            $blocks = trim((string) ($m['text'] ?? '')) !== '' ? [['type' => 'text', 'text' => (string) $m['text']]] : [];
            foreach ((array) ($m['calls'] ?? []) as $c) {
                $blocks[] = ['type' => 'tool_use', 'id' => (string) $c['id'], 'name' => (string) $c['name'], 'input' => $c['input'] === [] ? new \stdClass : $c['input']];
            }
            $wire[] = ['role' => 'assistant', 'content' => $blocks];
        }

        return [
            'model' => $this->model, 'max_tokens' => $maxTokens, 'system' => $this->systemBlocks($system), 'messages' => $wire,
            'tools' => array_map(fn ($t) => ['name' => $t['name'], 'description' => $t['description'], 'input_schema' => $t['input_schema']], $tools),
            'tool_choice' => ['type' => 'auto'],
        ];
    }

    protected function parseTurn(array $json): array
    {
        $calls = [];
        foreach ((array) ($json['content'] ?? []) as $block) {
            if (($block['type'] ?? null) === 'tool_use') {
                $calls[] = ['id' => (string) ($block['id'] ?? ''), 'name' => (string) ($block['name'] ?? ''), 'input' => is_array($block['input'] ?? null) ? $block['input'] : []];
            }
        }

        return ['text' => $this->textOf($json), 'calls' => $calls];
    }

    protected function textOf(array $json): string
    {
        return collect($json['content'] ?? [])->where('type', 'text')->pluck('text')->implode("\n");
    }

    protected function usageOf(array $json): ?array
    {
        return self::usage($json['usage']['input_tokens'] ?? null, $json['usage']['output_tokens'] ?? null, $json['usage']['cache_read_input_tokens'] ?? null, $json['usage']['cache_creation_input_tokens'] ?? null);
    }
}
