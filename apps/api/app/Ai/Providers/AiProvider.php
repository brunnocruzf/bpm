<?php

namespace App\Ai\Providers;

use App\Ai\AiProviderException;

/**
 * Driver de um provedor do agente (ADR-0030). Recebe só o pedido e a definição do rascunho; devolve texto e operações
 * estruturadas, nunca algo executável. A validação das operações é do servidor, depois daqui.
 */
interface AiProvider
{
    /**
     * @param  array<string,mixed>  $context  definição do rascunho (etapas, rotas, grupos e campos)
     * @param  array<string,mixed>|null  $previous  proposta anterior, quando o pedido é um ajuste
     * @return array{text:string, operations:list<array<string,mixed>>, unsupported?:bool}
     *
     * @throws AiProviderException
     */
    public function complete(string $prompt, array $context, ?array $previous = null): array;

    /**
     * Chamada mínima, sem dado de fluxo.
     *
     * @throws AiProviderException
     */
    public function ping(): void;
}
