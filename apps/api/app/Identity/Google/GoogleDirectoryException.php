<?php

namespace App\Identity\Google;

use RuntimeException;

/**
 * Erro da integração com o Google Workspace (Admin SDK Directory API) com código estável e mensagem legível, sem token
 * nem dados pessoais. Códigos: credential_invalid, credential_missing, delegation_missing, admin_invalid, scope_missing,
 * not_authorized, not_found, throttled, timeout, identity_unreachable, google_error, mock_forbidden.
 */
class GoogleDirectoryException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly bool $transient = false,
        public readonly ?int $status = null,
    ) {
        parent::__construct($message);
    }
}
