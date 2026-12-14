<?php

namespace App\Ai;

use RuntimeException;

/** A resposta do provedor não vira proposta: `invalid` (referência, campo, operador ou grupo inexistente) ou `unsupported` (fora do suporte). */
class AiProposalRejected extends RuntimeException
{
    public function __construct(public readonly string $kind, string $message)
    {
        parent::__construct($message);
    }
}
