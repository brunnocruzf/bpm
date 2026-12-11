<?php

namespace App\Ai\Providers;

use App\Ai\AiPrompt;
use App\Ai\AiProviderException;
use App\Ai\AiToolLoop;
use App\Integrations\IntegrationUnavailable;
use App\Integrations\Rest\TargetPolicy;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Base dos drivers de rede (ADR-0030): destino pela TargetPolicy e BPM_INTEGRATION_ALLOWED_HOSTS (ai.agent não é uma
 * conexão REST), sem seguir redirecionamentos e com chave só em cabeçalho (nunca na URL).
 */
abstract class HttpProvider implements AiProvider
{
    public function __construct(protected readonly string $url, protected readonly string $apiKey, protected readonly string $model) {}

    /** @return array<string,string> */
    abstract protected function headers(): array;

    /**
     * Corpo de uma volta com ferramentas, no formato do provedor.
     *
     * @param  list<array<string,mixed>>  $messages  neutras
     * @param  list<array<string,mixed>>  $tools
     * @return array<string,mixed>
     */
    abstract protected function toolBody(string $system, array $messages, array $tools, int $maxTokens): array;

    /** @return array{text:string, calls:list<array{id:string,name:string,input:array<string,mixed>}>} */
    abstract protected function parseTurn(array $json): array;

    abstract protected function textOf(array $json): string;

    /** @return array{inputTokens:int,outputTokens:int,cacheRead?:int,cacheWrite?:int}|null `null` quando o provedor não informou o uso */
    abstract protected function usageOf(array $json): ?array;

    /** @return array{inputTokens:int,outputTokens:int,cacheRead?:int,cacheWrite?:int}|null cache só quando o provedor informou */
    protected static function usage(mixed $input, mixed $output, mixed $cacheRead = null, mixed $cacheWrite = null): ?array
    {
        if (! is_numeric($input) || ! is_numeric($output)) {
            return null;
        }
        $usage = ['inputTokens' => max(0, (int) $input), 'outputTokens' => max(0, (int) $output)];
        if (is_numeric($cacheRead)) {
            $usage['cacheRead'] = max(0, (int) $cacheRead);
        }
        if (is_numeric($cacheWrite)) {
            $usage['cacheWrite'] = max(0, (int) $cacheWrite);
        }

        return $usage;
    }

    public function ping(): void
    {
        $this->call('Responda apenas: ok', [['role' => 'user', 'content' => 'ping']], 8, 15);
    }

    public function complete(string $prompt, array $context, ?array $previous = null, int $maxTokens = 4000, array $threadHistory = []): array
    {
        $user = AiPrompt::userMessage($prompt, $context, $previous);
        $messages = [...$threadHistory, ['role' => 'user', 'content' => $user]];
        $call = $this->call(AiPrompt::system(), $messages, $maxTokens, (int) config('bpm.ai.request_timeout_seconds'));
        if (($context['mode'] ?? 'ask') === 'explain') {
            return AiToolLoop::fromText($call['text']) + ['usage' => $call['usage'], 'model' => $this->model, 'latencyMs' => $call['latencyMs']];
        }
        $doc = self::extractJson($call['text']);

        return [
            'text' => is_string($doc['text'] ?? null) ? mb_substr($doc['text'], 0, 4000) : '',
            'operations' => is_array($doc['operations'] ?? null) ? array_values($doc['operations']) : [],
            'unsupported' => (bool) ($doc['unsupported'] ?? false),
            'usage' => $call['usage'],
            'model' => $this->model,
            'latencyMs' => $call['latencyMs'],
        ];
    }

    public function supportsTools(string $prompt = ''): bool
    {
        return true;
    }

    public function converse(string $system, array $messages, array $tools, int $maxTokens, array $meta = []): array
    {
        [$response, $latencyMs] = $this->post($this->toolBody($system, $messages, $tools, $maxTokens), (int) config('bpm.ai.request_timeout_seconds'), true);
        $json = (array) $response->json();
        $turn = $this->parseTurn($json);
        if (trim($turn['text']) === '' && $turn['calls'] === []) {
            throw new AiProviderException('tools_unsupported', 'Resposta vazia numa chamada com ferramentas.');
        }

        return $turn + ['usage' => $this->usageOf($json), 'model' => $this->model, 'latencyMs' => $latencyMs];
    }

    /**
     * @param  array<string,mixed>  $body
     * @return array{0:Response,1:int} resposta e latência (ms)
     */
    private function post(array $body, int $timeout, bool $withTools = false): array
    {
        try {
            TargetPolicy::assertAllowed($this->url);
        } catch (IntegrationUnavailable $e) {
            throw new AiProviderException($e->reason === 'target_blocked' ? 'target_blocked' : 'provider_error', $e->getMessage());
        }
        $started = hrtime(true);
        try {
            /** @var PendingRequest $http */
            $http = Http::withHeaders($this->headers())->withoutRedirecting()->timeout($timeout)->acceptJson();
            $response = $http->post($this->url, $body);
        } catch (ConnectionException $e) {
            throw new AiProviderException(str_contains(strtolower($e->getMessage()), 'timed out') ? 'timeout' : 'provider_error', 'Sem resposta do provedor.');
        }
        $latencyMs = (int) round((hrtime(true) - $started) / 1_000_000);
        // 400/422 com ferramentas: o provedor ou o modelo não aceita o parâmetro; o serviço repete sem ferramentas
        if ($withTools && in_array($response->status(), [400, 422], true)) {
            throw new AiProviderException('tools_unsupported', 'O provedor recusou as ferramentas.');
        }
        $this->assertOk($response);

        return [$response, $latencyMs];
    }

    /**
     * @param  list<array<string,mixed>>  $messages
     * @return array{text:string,usage:array{inputTokens:int,outputTokens:int}|null,latencyMs:int}
     */
    private function call(string $system, array $messages, int $maxTokens, int $timeout): array
    {
        $body = $this->toolBody($system, $messages, [], $maxTokens);
        unset($body['tools'], $body['tool_choice']);
        [$response, $latencyMs] = $this->post($body, $timeout);
        $json = (array) $response->json();

        return ['text' => $this->textOf($json), 'usage' => $this->usageOf($json), 'latencyMs' => $latencyMs];
    }

    private function assertOk(Response $response): void
    {
        $status = $response->status();
        if ($status >= 200 && $status < 300) {
            return;
        }
        throw new AiProviderException(match (true) {
            $status === 401 || $status === 403 => 'credential_invalid',
            $status === 429 => 'throttled',
            $status === 408 || $status === 504 => 'timeout',
            default => 'provider_error',
        }, 'O provedor respondeu com erro '.$status.'.');
    }

    /** O texto começa um objeto JSON que nunca fecha (resposta cortada no limite de tokens), com chaves e aspas contadas fora de texto. */
    public static function isCut(string $json): bool
    {
        $depth = 0;
        $inString = false;
        $escaped = false;
        foreach (str_split($json) as $c) {
            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($c === '\\') {
                    $escaped = true;
                } elseif ($c === '"') {
                    $inString = false;
                }

                continue;
            }
            if ($c === '"') {
                $inString = true;
            } elseif ($c === '{' || $c === '[') {
                $depth++;
            } elseif ($c === '}' || $c === ']') {
                $depth--;
            }
        }

        return $inString || $depth > 0;
    }

    /** @return array<string,mixed> */
    private static function extractJson(string $text): array
    {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        $doc = $start !== false && $end !== false ? json_decode(substr($text, $start, $end - $start + 1), true) : null;
        if (! is_array($doc) && $start !== false && self::isCut(substr($text, $start))) {
            throw new AiProviderException('incomplete_response', 'A resposta veio incompleta.');
        }
        if (! is_array($doc)) {
            throw new AiProviderException('provider_error', 'Resposta do provedor fora do formato.');
        }

        return $doc;
    }
}
