<?php

namespace App\Identity\Google;

use Closure;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Cliente HTTP do Admin SDK Directory API (admin.googleapis.com), somente GET. O host é fixo; limitação (429) e erros
 * transitórios (5xx) têm nova tentativa com espera limitada; nada do corpo da resposta é logado.
 */
final class HttpGoogleDirectoryClient implements GoogleDirectoryClient
{
    public const BASE = 'https://admin.googleapis.com/admin/directory/v1';

    /** @param Closure():string $tokenProvider */
    public function __construct(private readonly Closure $tokenProvider, private readonly string $customer = 'my_customer') {}

    public function usersPages(): iterable
    {
        yield from $this->pages('/users', 'users', ['customer' => $this->customer, 'maxResults' => 500, 'projection' => 'full', 'orderBy' => 'email']);
    }

    public function groupsPages(): iterable
    {
        yield from $this->pages('/groups', 'groups', ['customer' => $this->customer, 'maxResults' => 200]);
    }

    public function group(string $key): array
    {
        return $this->get('/groups/'.rawurlencode($key));
    }

    public function membersPages(string $groupKey): iterable
    {
        yield from $this->pages('/groups/'.rawurlencode($groupKey).'/members', 'members', ['maxResults' => 200, 'includeDerivedMembership' => 'true']);
    }

    public function probe(): array
    {
        $checks = [];
        $first = null;
        foreach ([
            ['Leitura de usuários', 'admin.directory.user.readonly', fn () => $this->get('/users', ['customer' => $this->customer, 'maxResults' => 1])],
            ['Leitura de grupos', 'admin.directory.group.readonly', function () use (&$first) {
                $r = $this->get('/groups', ['customer' => $this->customer, 'maxResults' => 1]);
                $first = $r['groups'][0]['id'] ?? null;

                return $r;
            }],
        ] as [$name, $scope, $call]) {
            try {
                $call();
                $checks[] = ['name' => $name, 'ok' => true, 'detail' => 'Escopo '.$scope.'.'];
            } catch (GoogleDirectoryException $e) {
                $checks[] = ['name' => $name, 'ok' => false, 'message' => $e->getMessage(), 'detail' => 'Escopo '.$scope.' · código '.$e->errorCode.'.'];
            }
        }
        if ($first !== null) {
            try {
                $this->get('/groups/'.rawurlencode((string) $first).'/members', ['maxResults' => 1]);
                $checks[] = ['name' => 'Leitura de membros', 'ok' => true, 'detail' => 'Escopo admin.directory.group.member.readonly.'];
            } catch (GoogleDirectoryException $e) {
                $checks[] = ['name' => 'Leitura de membros', 'ok' => false, 'message' => $e->getMessage(), 'detail' => 'Escopo admin.directory.group.member.readonly · código '.$e->errorCode.'.'];
            }
        } else {
            $checks[] = ['name' => 'Leitura de membros', 'ok' => true, 'warning' => true, 'message' => 'O domínio não tem grupos para testar a leitura de membros.'];
        }

        return $checks;
    }

    /**
     * @param  array<string,scalar>  $query
     * @return iterable<int,list<array<string,mixed>>>
     */
    private function pages(string $path, string $key, array $query): iterable
    {
        $token = null;
        do {
            $body = $this->get($path, $token !== null ? [...$query, 'pageToken' => $token] : $query);
            yield array_values((array) ($body[$key] ?? []));
            $token = isset($body['nextPageToken']) && is_string($body['nextPageToken']) && $body['nextPageToken'] !== '' ? $body['nextPageToken'] : null;
        } while ($token !== null);
    }

    /**
     * @param  array<string,scalar>  $query
     * @return array<string,mixed>
     */
    private function get(string $path, array $query = []): array
    {
        $attempts = max(1, (int) config('bpm.directory.max_attempts', 5));
        $maxWait = (int) config('bpm.directory.max_retry_wait_seconds', 120);
        for ($attempt = 1; ; $attempt++) {
            try {
                $response = Http::withToken(($this->tokenProvider)())->acceptJson()->timeout((int) config('bpm.directory.timeout', 30))->connectTimeout(8)->get(self::BASE.$path, $query);
            } catch (GoogleDirectoryException $e) {
                throw $e;
            } catch (Throwable) {
                if ($attempt < $attempts) {
                    $this->wait($attempt, null, $maxWait);

                    continue;
                }
                throw new GoogleDirectoryException('timeout', 'O Google não respondeu a tempo.', true);
            }
            if ($response->successful()) {
                return (array) $response->json();
            }
            if (($response->status() === 429 || $response->serverError()) && $attempt < $attempts) {
                $this->wait($attempt, (int) $response->header('Retry-After') ?: null, $maxWait);

                continue;
            }
            throw $this->error($response);
        }
    }

    private function wait(int $attempt, ?int $retryAfter, int $max): void
    {
        if (app()->runningUnitTests()) {
            return;
        }
        sleep(min($max, $retryAfter ?? min(30, 2 ** $attempt)));
    }

    private function error(Response $response): GoogleDirectoryException
    {
        $status = $response->status();
        $reason = (string) $response->json('error.errors.0.reason');
        $message = mb_strtolower((string) $response->json('error.message'));

        return match (true) {
            $status === 401 => new GoogleDirectoryException('credential_invalid', 'O Google recusou o access token (credencial inválida ou expirada).', false, $status),
            $status === 403 && (str_contains($message, 'not authorized') || $reason === 'forbidden') => new GoogleDirectoryException('not_authorized', 'O administrador impersonado não tem privilégio para ler esta parte do diretório, ou o escopo não foi delegado.', false, $status),
            $status === 403 && str_contains($message, 'api has not been used') => new GoogleDirectoryException('api_disabled', 'A Admin SDK API não está ativada no projeto do Google Cloud.', false, $status),
            $status === 403 => new GoogleDirectoryException('not_authorized', 'O Google negou o acesso ao diretório (403).', false, $status),
            $status === 404 => new GoogleDirectoryException('not_found', 'Recurso não encontrado no Google Workspace.', false, $status),
            $status === 429 => new GoogleDirectoryException('throttled', 'O Google limitou as chamadas (429). Tente novamente mais tarde.', true, $status),
            $status >= 500 => new GoogleDirectoryException('google_error', 'O Google respondeu com erro interno ('.$status.').', true, $status),
            default => new GoogleDirectoryException('google_error', 'O Google recusou a consulta ('.$status.').', false, $status),
        };
    }
}
