<?php

namespace App\Ai\Providers;

use App\Ai\AiProviderException;
use App\Ai\AiToolLoop;

/**
 * Driver de um provedor do agente (ADR-0030). Recebe o pedido, a definição atual e o histórico textual do fio; devolve texto e operações
 * estruturadas, nunca algo executável. A validação das operações é do servidor, depois daqui.
 */
interface AiProvider
{
    /**
     * @param  array<string,mixed>  $context  definição do rascunho (etapas, rotas, grupos e campos)
     * @param  array<string,mixed>|null  $previous  proposta anterior, quando o pedido é um ajuste
     * @param  int  $maxTokens  teto de tokens da resposta (4.000 no editor; maior só para fluxo novo, B08)
     * @param  list<array<string,mixed>>  $threadHistory  mensagens de texto anteriores
     * @return array{text:string, operations:list<array<string,mixed>>, unsupported?:bool, usage?:array{inputTokens:int,outputTokens:int}|null, model?:string, latencyMs?:int}
     *
     * @throws AiProviderException
     */
    public function complete(string $prompt, array $context, ?array $previous = null, int $maxTokens = 4000, array $threadHistory = []): array;

    /** O driver aceita ferramentas (B10)? O simulador só aceita num pedido com o marcador de teste de ferramentas. */
    public function supportsTools(string $prompt = ''): bool;

    /**
     * Uma volta da conversa com ferramentas (B10). `$messages` são neutras (ver {@see AiToolLoop}); cada driver traduz para o
     * formato do provedor. Devolve `calls` não vazio quando o modelo pede ferramenta (inclusive `propose`, a saída estruturada) e
     * `calls` vazio quando só respondeu texto.
     *
     * @param  list<array<string,mixed>>  $messages
     * @param  list<array{name:string,description:string,input_schema:array<string,mixed>}>  $tools
     * @param  array<string,mixed>  $meta  pedido e contexto (só o simulador usa)
     * @return array<string,mixed> text (string), calls (lista de {id, name, input}), usage ({inputTokens, outputTokens} ou null), model e latencyMs
     *
     * @throws AiProviderException `tools_unsupported` quando o provedor recusa ferramentas ou devolve resposta vazia
     */
    public function converse(string $system, array $messages, array $tools, int $maxTokens, array $meta = []): array;

    /**
     * Chamada mínima, sem dado de fluxo.
     *
     * @throws AiProviderException
     */
    public function ping(): void;
}
