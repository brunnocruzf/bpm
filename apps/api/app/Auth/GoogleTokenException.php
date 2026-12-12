<?php

namespace App\Auth;

use RuntimeException;

/** Recusa do ID token do Google com motivo estável (auditoria e diagnóstico; nunca inclui o token). */
final class GoogleTokenException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
    }
}
