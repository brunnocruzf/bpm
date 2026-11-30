<?php

namespace App\Ai\Providers;

use App\Ai\AiProviderException;
use App\Integrations\IntegrationUnavailable;
use App\Integrations\Rest\TargetPolicy;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Base dos drivers de rede (ADR-0030): destino pela TargetPolicy e BPM_INTEGRATION_ALLOWED_HOSTS (ai.agent não é uma
 * conexão REST), sem seguir redirecionamentos, chave só em cabeçalho (nunca na URL) e corpo só com o pedido e a definição.
 */
abstract class HttpProvider implements AiProvider
{
    public function __construct(protected readonly string $url, protected readonly string $apiKey, protected readonly string $model) {}

    /** @return array<string,string> */
    abstract protected function headers(): array;

    /** @return array<string,mixed> */
    abstract protected function body(string $system, string $user, int $maxTokens): array;

    abstract protected function textOf(array $json): string;

    public function ping(): void
    {
        $this->call('Responda apenas: ok', 'ping', 8, 15);
    }

    public function complete(string $prompt, array $context, ?array $previous = null): array
    {
        $user = "Pedido:\n".$prompt."\n\nDefinição atual do rascunho (JSON):\n".json_encode($context, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if ($previous) {
            $user .= "\n\nProposta anterior a ajustar (JSON):\n".json_encode($previous, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        $doc = self::extractJson($this->call(self::SYSTEM, $user, 4000, (int) config('bpm.ai.request_timeout_seconds')));

        return [
            'text' => is_string($doc['text'] ?? null) ? mb_substr($doc['text'], 0, 4000) : '',
            'operations' => is_array($doc['operations'] ?? null) ? array_values($doc['operations']) : [],
            'unsupported' => (bool) ($doc['unsupported'] ?? false),
        ];
    }

    private function call(string $system, string $user, int $maxTokens, int $timeout): string
    {
        try {
            TargetPolicy::assertAllowed($this->url);
        } catch (IntegrationUnavailable $e) {
            throw new AiProviderException($e->reason === 'target_blocked' ? 'target_blocked' : 'provider_error', $e->getMessage());
        }
        try {
            /** @var PendingRequest $http */
            $http = Http::withHeaders($this->headers())->withoutRedirecting()->timeout($timeout)->acceptJson();
            $response = $http->post($this->url, $this->body($system, $user, $maxTokens));
        } catch (ConnectionException $e) {
            throw new AiProviderException(str_contains(strtolower($e->getMessage()), 'timed out') ? 'timeout' : 'provider_error', 'Sem resposta do provedor.');
        }
        $this->assertOk($response);

        return $this->textOf((array) $response->json());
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

    /** @return array<string,mixed> */
    private static function extractJson(string $text): array
    {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        $doc = $start !== false && $end !== false ? json_decode(substr($text, $start, $end - $start + 1), true) : null;
        if (! is_array($doc)) {
            throw new AiProviderException('provider_error', 'Resposta do provedor fora do formato.');
        }

        return $doc;
    }

    private const SYSTEM = <<<'TXT'
Você ajuda a montar fluxos BPMN. Responda SOMENTE com um objeto JSON: {"text": string, "unsupported": boolean, "operations": [...]}.
Operações permitidas (campo "op"): add_stage {ref:"new:N", name, type: user_task|exclusive_gateway|parallel_gateway|end, after: chave existente ou ref, assignment?: {mode: group|requester|requester_manager, group?: CHAVE_DO_GRUPO}},
set_route {from, to, label?, condition?: {match: all|any, rules:[{field, operator, value}]}, default?: boolean}, remove_route {from, to},
set_assignee {stage, mode: group|requester|requester_manager, group?}, add_form_field {stage, field:{key,label,type: textfield|textarea|number|email|checkbox|datetime,required}},
update_form_field {stage, key, label?, description?, placeholder?, required?} (altera só texto e obrigatoriedade de um campo que JÁ existe; "key" é a chave existente do campo e NUNCA muda),
rename_stage {stage, name?, description?} (renomeia uma etapa existente; a chave da etapa não muda), note {text}.
Para achar um campo pelo nome que a pessoa usa, procure o rótulo ("label") em stages[].fields[] e use a "key" desse campo. Pedido para mudar a chave de um campo: não proponha; explique em "text" que só o rótulo muda e proponha update_form_field com label.
Não há operação para remover campo nem etapa. Exemplo: {"text":"Troco o rótulo.","unsupported":false,"operations":[{"op":"update_form_field","stage":"etapa_1","key":"codigo_fornecedor","label":"ID do fornecedor"}]}
Use apenas chaves de etapas, campos e grupos que existem na definição; nunca invente grupos. Se o pedido estiver fora disso (publicar, criar grupos, integrações), use unsupported=true e explique em "text".
TXT;
}
