<?php

namespace App\Auth;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Validações reais da configuração do login Google (Configurações → Autenticação), no molde do EntraLoginValidator:
 * descoberta OIDC do Google e teste de login com um ID token obtido pelo próprio botão do Google. Nada aqui grava
 * o token; o resultado vai para o log de validações sem dados pessoais (só o domínio do Workspace).
 */
class GoogleLoginValidator
{
    private const DISCOVERY = 'https://accounts.google.com/.well-known/openid-configuration';

    public function __construct(private readonly GoogleIdTokenValidator $tokens) {}

    /**
     * @param  array<string,mixed>  $cfg  valor da configuração (clientId, allowedDomains)
     * @return array<string,mixed>
     */
    public function discover(array $cfg): array
    {
        $started = microtime(true);
        $checks = [];
        $checks[] = ['name' => 'ID do cliente', 'ok' => (bool) preg_match('/^[0-9]+-[a-z0-9_-]+\.apps\.googleusercontent\.com$/i', (string) ($cfg['clientId'] ?? '')), 'detail' => 'Formato do client ID do Google Cloud.'];
        $checks[] = ['name' => 'Domínio do Workspace', 'ok' => ! empty($cfg['allowedDomains']), 'detail' => 'Ao menos um domínio aceito (claim hd do ID token).'];
        $jwksUri = null;
        try {
            $doc = Http::timeout(8)->connectTimeout(4)->acceptJson()->get(self::DISCOVERY);
            $issuerOk = $doc->successful() && $doc->json('issuer') === 'https://accounts.google.com';
            $jwksUri = $doc->successful() ? (string) $doc->json('jwks_uri') : null;
            $hostOk = $jwksUri !== null && str_starts_with($jwksUri, 'https://') && parse_url($jwksUri, PHP_URL_HOST) === 'www.googleapis.com';
            $algOk = in_array('RS256', (array) $doc->json('id_token_signing_alg_values_supported'), true);
            $checks[] = ['name' => 'Descoberta OIDC', 'ok' => $issuerOk && $hostOk && $algOk, 'detail' => $issuerOk ? 'Emissor https://accounts.google.com, assinatura RS256.' : 'Documento de descoberta inesperado ou indisponível.'];
            $keysOk = false;
            if ($hostOk) {
                $keys = Http::timeout(8)->connectTimeout(4)->acceptJson()->get($jwksUri);
                $keysOk = $keys->successful() && count((array) $keys->json('keys')) > 0;
            }
            $checks[] = ['name' => 'Chaves de assinatura (JWKS)', 'ok' => $keysOk, 'detail' => 'O servidor consegue ler as chaves públicas do Google.'];
        } catch (Throwable) {
            $checks[] = ['name' => 'Descoberta OIDC', 'ok' => false, 'detail' => 'O servidor não conseguiu falar com accounts.google.com (rede ou DNS).'];
        }
        $ok = ! in_array(false, array_column($checks, 'ok'), true);

        return [
            'ok' => $ok, 'complete' => false, 'detail' => $ok ? 'Descoberta concluída. Falta o teste de login.' : null,
            'step' => 'discovery', 'code' => $ok ? 'discovery_ok' : 'discovery_failed', 'checks' => $checks,
            'message' => $ok ? 'Descoberta OIDC do Google concluída.' : 'Descoberta falhou: '.implode('; ', array_column(array_filter($checks, fn ($c) => ! $c['ok']), 'name')).'.',
            'jwksUri' => $jwksUri, 'durationMs' => (int) round((microtime(true) - $started) * 1000),
        ];
    }

    /**
     * @param  array<string,mixed>  $cfg
     * @return array<string,mixed>
     */
    public function testToken(array $cfg, string $idToken): array
    {
        $started = microtime(true);
        try {
            $claims = $this->tokens->validate($idToken, ['client_id' => (string) ($cfg['clientId'] ?? ''), 'allowed_domains' => array_values((array) ($cfg['allowedDomains'] ?? []))]);
        } catch (GoogleTokenException $e) {
            return ['ok' => false, 'step' => 'token_test', 'code' => $e->reason, 'message' => 'O ID token foi recusado: '.$e->reason.'.', 'durationMs' => (int) round((microtime(true) - $started) * 1000)];
        }

        return [
            'ok' => true, 'step' => 'token_test', 'code' => 'token_ok', 'message' => 'Login de teste válido: o ID token passou em todas as verificações.',
            'checks' => [
                ['name' => 'Assinatura e validade', 'ok' => true, 'detail' => 'JWKS do Google, emissor e expiração.'],
                ['name' => 'Audiência', 'ok' => true, 'detail' => 'O token é deste client ID.'],
                ['name' => 'Domínio do Workspace', 'ok' => true, 'detail' => 'hd = '.$claims['hd'].'.'],
                ['name' => 'E-mail verificado', 'ok' => true, 'detail' => 'O Google confirma o e-mail.'],
            ],
            'domain' => $claims['hd'], 'durationMs' => (int) round((microtime(true) - $started) * 1000),
        ];
    }
}
