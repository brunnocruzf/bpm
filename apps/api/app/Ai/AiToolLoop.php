<?php

namespace App\Ai;

use App\Ai\Providers\AiProvider;
use App\Ai\Providers\HttpProvider;

/**
 * Laço do agente com ferramentas (ADR-0030, B10). O provedor pede ferramentas de leitura, o servidor executa e devolve o resultado,
 * até o modelo chamar `propose` (a saída estruturada) ou o teto de {@see AiTools::MAX_CALLS} chamadas / de tempo. Passou do teto, o
 * pedido segue só com `propose`. O documento de operações não muda de forma: só chega por outro caminho, e o `AiProposalValidator`
 * continua sendo a barreira.
 *
 * Mensagens neutras (cada driver traduz para o formato do provedor):
 *  - `{role:'user', content:string}`
 *  - `{role:'assistant', text:string, calls:[{id,name,input}]}`
 *  - `{role:'tool', callId:string, name:string, content:string}`
 */
final class AiToolLoop
{
    /** Voltas ao provedor: as chamadas de ferramenta mais a proposta, com folga para um modelo teimoso. */
    private const MAX_TURNS = AiTools::MAX_CALLS + 4;

    public function __construct(private readonly AiTools $tools) {}

    /**
     * @param  array<string,mixed>  $context  definição do rascunho (AiContextBuilder::build)
     * @param  array<string,mixed>|null  $previous
     * @param  (callable(string,mixed,array<string,mixed>):array{ok:bool,data?:mixed,error?:string})|null  $executor  padrão: ferramentas reais
     * @param  list<array<string,mixed>>  $threadHistory
     * @return array{text:string,operations:list<array<string,mixed>>,unsupported:bool,usage:?array{inputTokens:int,outputTokens:int},model:?string,latencyMs:int,toolCalls:int,toolNames:array<string,int>}
     *
     * @throws AiProviderException
     */
    public function run(AiProvider $provider, string $prompt, array $context, ?array $previous, int $maxTokens, ?callable $executor = null, ?array $sentContext = null, array $threadHistory = []): array
    {
        $execute = $executor ?? fn (string $name, mixed $args, array $ctx) => $this->tools->execute($name, $args, $ctx);
        $system = AiPrompt::system().AiPrompt::toolsAddendum();
        $messages = [...$threadHistory, ['role' => 'user', 'content' => AiPrompt::userMessage($prompt, $sentContext ?? $context, $previous)]];
        $meta = ['prompt' => $prompt, 'context' => $context];
        $deadline = microtime(true) + max(60, (int) config('bpm.ai.request_timeout_seconds'));
        $calls = 0;
        $names = [];
        $usage = null;
        $latency = 0;
        $model = null;

        for ($turn = 0; $turn < self::MAX_TURNS; $turn++) {
            $canRead = $calls < AiTools::MAX_CALLS && microtime(true) < $deadline;
            $answer = $provider->converse($system, $messages, $canRead ? [...AiTools::definitions(), AiPrompt::proposeTool()] : [AiPrompt::proposeTool()], $maxTokens, $meta);
            $latency += (int) ($answer['latencyMs'] ?? 0);
            $model = is_string($answer['model'] ?? null) ? $answer['model'] : $model;
            if (is_array($answer['usage'] ?? null)) {
                $usage = self::addUsage($usage, $answer['usage']);
            }
            $requested = (array) ($answer['calls'] ?? []);
            foreach ($requested as $call) {
                if (($call['name'] ?? null) === 'propose') {
                    return $this->final(self::proposal((array) ($call['input'] ?? [])), $usage, $model, $latency, $calls, $names);
                }
            }
            if ($requested === []) {
                // sem ferramenta: o texto é a resposta (JSON no texto, como no caminho antigo, ou só texto)
                return $this->final(self::fromText((string) ($answer['text'] ?? '')), $usage, $model, $latency, $calls, $names);
            }
            $messages[] = ['role' => 'assistant', 'text' => (string) ($answer['text'] ?? ''), 'calls' => $requested];
            foreach ($requested as $call) {
                $name = (string) ($call['name'] ?? '');
                if ($calls >= AiTools::MAX_CALLS || microtime(true) >= $deadline) {
                    $result = ['ok' => false, 'error' => 'Limite de consultas atingido: proponha agora com o que já sabe.'];
                } else {
                    $calls++;
                    $names[$name] = ($names[$name] ?? 0) + 1;
                    $result = $execute($name, $call['input'] ?? [], $context);
                }
                $messages[] = ['role' => 'tool', 'callId' => (string) ($call['id'] ?? ''), 'name' => $name, 'content' => AiTools::render($result)];
            }
        }

        throw new AiProviderException('provider_error', 'O provedor não concluiu a proposta.');
    }

    /**
     * Soma o uso de uma volta ao acumulado do pedido; o cache só aparece se algum provedor o informou.
     *
     * @param  array<string,int>|null  $total
     * @param  array<string,int>  $add
     * @return array<string,int>
     */
    private static function addUsage(?array $total, array $add): array
    {
        $out = ['inputTokens' => (int) ($total['inputTokens'] ?? 0) + (int) $add['inputTokens'], 'outputTokens' => (int) ($total['outputTokens'] ?? 0) + (int) $add['outputTokens']];
        foreach (['cacheRead', 'cacheWrite'] as $key) {
            if (isset($total[$key]) || isset($add[$key])) {
                $out[$key] = (int) ($total[$key] ?? 0) + (int) ($add[$key] ?? 0);
            }
        }

        return $out;
    }

    /**
     * @param  array<string,mixed>  $input  argumentos de `propose`
     * @return array{text:string,operations:list<array<string,mixed>>,unsupported:bool}
     */
    public static function proposal(array $input): array
    {
        return [
            'text' => is_string($input['text'] ?? null) ? mb_substr($input['text'], 0, 4000) : '',
            'operations' => is_array($input['operations'] ?? null) ? array_values($input['operations']) : [],
            'unsupported' => (bool) ($input['unsupported'] ?? false),
        ];
    }

    /** @return array{text:string,operations:list<array<string,mixed>>,unsupported:bool} */
    public static function fromText(string $text): array
    {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        $doc = $start !== false && $end !== false ? json_decode(substr($text, $start, $end - $start + 1), true) : null;

        if (is_array($doc)) {
            return self::proposal($doc); // JSON no texto: o mesmo caminho de antes
        }
        if ($start !== false) {
            // começou um objeto que não fecha ou não é JSON: as mesmas falhas do caminho antigo
            $cut = HttpProvider::isCut(substr($text, $start));
            throw new AiProviderException($cut ? 'incomplete_response' : 'provider_error', $cut ? 'A resposta veio incompleta.' : 'Resposta do provedor fora do formato.');
        }

        // só texto: resposta sem proposta
        return ['text' => mb_substr(trim($text), 0, 4000), 'operations' => [], 'unsupported' => false];
    }

    /**
     * @param  array{text:string,operations:list<array<string,mixed>>,unsupported:bool}  $proposal
     * @param  array{inputTokens:int,outputTokens:int}|null  $usage
     * @param  array<string,int>  $names
     * @return array{text:string,operations:list<array<string,mixed>>,unsupported:bool,usage:?array{inputTokens:int,outputTokens:int},model:?string,latencyMs:int,toolCalls:int,toolNames:array<string,int>}
     */
    private function final(array $proposal, ?array $usage, ?string $model, int $latency, int $calls, array $names): array
    {
        return $proposal + ['usage' => $usage, 'model' => $model, 'latencyMs' => $latency, 'toolCalls' => $calls, 'toolNames' => $names];
    }
}
