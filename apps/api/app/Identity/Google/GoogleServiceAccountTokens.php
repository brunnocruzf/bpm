<?php

namespace App\Identity\Google;

use App\Tenancy\TenantCache;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Access token de uma conta de serviço com delegação em todo o domínio: o BPM assina um JWT (RS256) com a chave da conta de
 * serviço, informando o administrador a ser impersonado (sub) e os escopos SOMENTE LEITURA, e o troca por um access token em
 * oauth2.googleapis.com. A chave privada vem do SecretStore e nunca é logada. O host é fixo (sem entrada do usuário).
 */
class GoogleServiceAccountTokens
{
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    /** Escopos somente leitura do Admin SDK; nenhum de escrita. */
    public const SCOPES = [
        'https://www.googleapis.com/auth/admin.directory.user.readonly',
        'https://www.googleapis.com/auth/admin.directory.group.readonly',
        'https://www.googleapis.com/auth/admin.directory.group.member.readonly',
    ];

    /**
     * @throws GoogleDirectoryException
     */
    public function token(string $clientEmail, string $privateKeyPem, string $adminEmail): string
    {
        $key = TenantCache::prefix().'bpm:google-sa-token:'.hash('sha256', $clientEmail.'|'.$adminEmail.'|'.implode(' ', self::SCOPES).'|'.sha1($privateKeyPem));

        return Cache::remember($key, 3000, fn () => $this->fetch($clientEmail, $privateKeyPem, $adminEmail));
    }

    public static function forget(string $clientEmail, string $privateKeyPem, string $adminEmail): void
    {
        Cache::forget(TenantCache::prefix().'bpm:google-sa-token:'.hash('sha256', $clientEmail.'|'.$adminEmail.'|'.implode(' ', self::SCOPES).'|'.sha1($privateKeyPem)));
    }

    private function fetch(string $clientEmail, string $privateKeyPem, string $adminEmail): string
    {
        if ($clientEmail === '' || $privateKeyPem === '') {
            throw new GoogleDirectoryException('credential_missing', 'A chave da conta de serviço não está configurada.');
        }
        $now = time();
        try {
            $assertion = JWT::encode(['iss' => $clientEmail, 'sub' => $adminEmail, 'scope' => implode(' ', self::SCOPES), 'aud' => self::TOKEN_URL, 'iat' => $now, 'exp' => $now + 3600], $privateKeyPem, 'RS256');
        } catch (Throwable) {
            throw new GoogleDirectoryException('credential_invalid', 'A chave privada da conta de serviço é inválida.');
        }
        try {
            $response = Http::asForm()->timeout((int) config('bpm.directory.timeout', 30))->connectTimeout(8)
                ->post(self::TOKEN_URL, ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $assertion]);
        } catch (Throwable) {
            throw new GoogleDirectoryException('identity_unreachable', 'O servidor não conseguiu falar com oauth2.googleapis.com (rede ou DNS).', true);
        }
        if ($response->successful() && is_string($response->json('access_token'))) {
            return (string) $response->json('access_token');
        }

        $error = (string) $response->json('error');
        $description = mb_strtolower((string) $response->json('error_description'));
        throw match (true) {
            $error === 'unauthorized_client' => new GoogleDirectoryException('delegation_missing', 'O Google recusou a delegação: o ID do cliente da conta de serviço não está autorizado no Admin Console com os três escopos somente leitura.', false, $response->status()),
            $error === 'invalid_grant' && (str_contains($description, 'signature') || str_contains($description, 'jwt')) => new GoogleDirectoryException('credential_invalid', 'O Google recusou a assinatura da chave da conta de serviço (chave revogada, apagada ou de outra conta).', false, $response->status()),
            $error === 'invalid_grant' => new GoogleDirectoryException('admin_invalid', 'O Google não aceitou o administrador a impersonar (e-mail inexistente, suspenso ou sem privilégio de leitura do diretório).', false, $response->status()),
            $error === 'invalid_scope' => new GoogleDirectoryException('scope_missing', 'Um dos escopos pedidos não foi autorizado na delegação em todo o domínio.', false, $response->status()),
            $response->serverError() || $response->status() === 429 => new GoogleDirectoryException('throttled', 'O Google está indisponível ou limitando as chamadas. Tente novamente.', true, $response->status()),
            default => new GoogleDirectoryException('google_error', 'O Google recusou a troca da credencial ('.($error !== '' ? $error : 'HTTP '.$response->status()).').', false, $response->status()),
        };
    }
}
