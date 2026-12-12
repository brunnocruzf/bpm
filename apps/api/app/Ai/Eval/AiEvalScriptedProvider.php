<?php

namespace App\Ai\Eval;

use App\Ai\AiProviderException;
use App\Ai\Providers\AiProvider;

/**
 * Provedor roteirizado da avaliação offline (B10): pede, uma por volta, as ferramentas de `cannedToolCalls` e termina chamando
 * `propose` com a `cannedAnswer` do caso. Sem rede.
 */
final class AiEvalScriptedProvider implements AiProvider
{
    private int $turn = 0;

    /**
     * @param  list<array{name:string,args?:mixed,result?:mixed}>  $calls
     * @param  array<string,mixed>  $final  text, unsupported e operations
     */
    public function __construct(private readonly array $calls, private readonly array $final) {}

    public function supportsTools(string $prompt = ''): bool
    {
        return true;
    }

    public function converse(string $system, array $messages, array $tools, int $maxTokens, array $meta = []): array
    {
        $extra = ['usage' => ['inputTokens' => 100, 'outputTokens' => 10], 'model' => 'scripted', 'latencyMs' => 1];
        if (isset($this->calls[$this->turn])) {
            $call = $this->calls[$this->turn];
            $this->turn++;

            return ['text' => '', 'calls' => [['id' => 'e'.$this->turn, 'name' => (string) $call['name'], 'input' => is_array($call['args'] ?? null) ? $call['args'] : []]]] + $extra;
        }

        return ['text' => '', 'calls' => [['id' => 'final', 'name' => 'propose', 'input' => [
            'text' => (string) ($this->final['text'] ?? ''), 'unsupported' => (bool) ($this->final['unsupported'] ?? false), 'operations' => (array) ($this->final['operations'] ?? []),
        ]]]] + $extra;
    }

    public function complete(string $prompt, array $context, ?array $previous = null, int $maxTokens = 4000, array $threadHistory = []): array
    {
        throw new AiProviderException('provider_error', 'O provedor roteirizado só conversa com ferramentas.');
    }

    public function ping(): void {}
}
