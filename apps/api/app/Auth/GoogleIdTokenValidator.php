<?php

namespace App\Auth;

use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\SignatureInvalidException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;
use UnexpectedValueException;

/**
 * Valida o ID token do Google Identity Services (ADR-0042). Diferente do Entra, o Google não emite um access token
 * cuja audiência seja a API do BPM: o ID token tem aud = client ID do app e serve só para provar quem é a pessoa,
 * uma única vez, na troca por sessão (GoogleUserAuth). Nenhum outro endpoint aceita este token.
 *
 * Verifica assinatura (JWKS do Google), issuer, audience (client ID), expiração, e-mail verificado e domínio do
 * Workspace (claim hd). Ausência de hd = conta que não é de um Workspace (ex.: @gmail.com): recusada.
 */
class GoogleIdTokenValidator
{
    private const ISSUERS = ['https://accounts.google.com', 'accounts.google.com'];

    /**
     * @param  array{client_id:string,allowed_domains:list<string>}|null  $candidate  configuração candidata (teste de login
     *                                                                                antes de ativar); sem ela vale a efetiva, e só se o Google for o provedor
     * @return array{sub:string,email:string,name:string,hd:string,picture:?string} claims validadas
     *
     * @throws GoogleTokenException
     */
    public function validate(string $jwt, ?array $candidate = null): array
    {
        if ($candidate === null) {
            $effective = GoogleAuthConfig::effective();
            $clientId = $effective['client_id'];
            $domains = $effective['allowed_domains'];
            $enabled = AuthMethods::googleEnabled();
        } else {
            $clientId = trim($candidate['client_id']);
            $domains = $candidate['allowed_domains'];
            $enabled = true;
        }
        if (! $enabled || $clientId === '' || $domains === []) {
            throw new GoogleTokenException('not_configured', 'Login Google não configurado nesta instância.');
        }

        JWT::$leeway = (int) config('bpm.auth.google.leeway_seconds', 60);
        try {
            try {
                $claims = (array) JWT::decode($jwt, JWK::parseKeySet($this->jwks(), 'RS256'));
            } catch (UnexpectedValueException $e) {
                // chave rotacionada pelo Google: refaz a leitura do JWKS uma vez por minuto no máximo
                if (! str_contains($e->getMessage(), 'kid') || ! Cache::add('bpm:google:jwks-refresh', 1, 60)) {
                    throw $e;
                }
                Cache::forget('bpm:google:jwks:'.md5((string) config('bpm.auth.google.jwks_url')));
                $claims = (array) JWT::decode($jwt, JWK::parseKeySet($this->jwks(), 'RS256'));
            }
        } catch (ExpiredException) {
            throw new GoogleTokenException('token_expired');
        } catch (BeforeValidException) {
            throw new GoogleTokenException('not_yet_valid');
        } catch (SignatureInvalidException) {
            throw new GoogleTokenException('signature_invalid');
        } catch (GoogleTokenException $e) {
            throw $e;
        } catch (Throwable $e) {
            // kid desconhecido, token malformado, algoritmo inesperado...
            throw new GoogleTokenException(str_contains($e->getMessage(), 'kid') ? 'unknown_signing_key' : 'token_malformed');
        }

        if (! in_array($claims['iss'] ?? null, self::ISSUERS, true)) {
            throw new GoogleTokenException('issuer_mismatch');
        }
        $aud = $claims['aud'] ?? null;
        if (! in_array($clientId, is_array($aud) ? $aud : [$aud], true)) {
            throw new GoogleTokenException('audience_mismatch');
        }
        $sub = (string) ($claims['sub'] ?? '');
        $email = mb_strtolower(trim((string) ($claims['email'] ?? '')));
        if ($sub === '' || $email === '') {
            throw new GoogleTokenException('no_user_identity');
        }
        if (($claims['email_verified'] ?? false) !== true) {
            throw new GoogleTokenException('email_not_verified');
        }
        $hd = mb_strtolower(trim((string) ($claims['hd'] ?? '')));
        if ($hd === '') {
            throw new GoogleTokenException('not_workspace_account');
        }
        if (! in_array($hd, $domains, true)) {
            throw new GoogleTokenException('domain_not_allowed');
        }
        // defesa extra: o domínio do e-mail precisa ser o do Workspace declarado no token
        if (! str_ends_with($email, '@'.$hd)) {
            throw new GoogleTokenException('domain_not_allowed');
        }

        return [
            'sub' => $sub,
            'email' => $email,
            'name' => trim((string) ($claims['name'] ?? '')) ?: $email,
            'hd' => $hd,
            'picture' => isset($claims['picture']) && is_string($claims['picture']) ? $claims['picture'] : null,
        ];
    }

    /**
     * Motivo estável da recusa de um token que falhou antes de virar claims (usado quando a exceção não é nossa).
     */
    public static function reasonOf(Throwable $e): string
    {
        return $e instanceof GoogleTokenException ? $e->reason : 'token_malformed';
    }

    /** @return array{keys:array<int,array<string,mixed>>} */
    private function jwks(): array
    {
        $url = (string) config('bpm.auth.google.jwks_url');
        $host = parse_url($url, PHP_URL_HOST);
        if (! app()->runningUnitTests() && (! str_starts_with($url, 'https://') || ! in_array($host, ['www.googleapis.com', 'accounts.google.com'], true))) {
            throw new GoogleTokenException('jwks_unavailable', 'JWKS fora do host de identidade do Google.');
        }
        $ttl = (int) config('bpm.auth.google.jwks_cache_seconds', 3600);

        return Cache::remember('bpm:google:jwks:'.md5($url), $ttl, function () use ($url) {
            $response = Http::timeout(5)->connectTimeout(3)->get($url);
            if (! $response->successful() || ! is_array($response->json('keys'))) {
                throw new GoogleTokenException('jwks_unavailable', 'Falha ao obter o JWKS do Google.');
            }

            return $response->json();
        });
    }
}
