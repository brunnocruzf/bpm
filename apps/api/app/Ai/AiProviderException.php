<?php

namespace App\Ai;

use RuntimeException;

/** Falha ao falar com o provedor do agente (ADR-0030). `$errorCode` é um dos códigos do contrato. */
class AiProviderException extends RuntimeException
{
    public const CODES = ['credential_invalid', 'target_blocked', 'timeout', 'throttled', 'provider_error'];

    public function __construct(public readonly string $errorCode, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $errorCode);
    }
}
