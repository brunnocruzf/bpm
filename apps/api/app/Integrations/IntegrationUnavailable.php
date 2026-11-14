<?php

namespace App\Integrations;

use RuntimeException;

/** Sistema externo indisponível, não configurado ou com resposta inválida. */
class IntegrationUnavailable extends RuntimeException
{
    /** @param int|null $httpStatus status HTTP da resposta recebida; nulo quando não houve resposta */
    public function __construct(string $message, public readonly string $reason = 'error', public readonly ?int $httpStatus = null)
    {
        parent::__construct($message);
    }
}
