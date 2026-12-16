<?php

namespace App\Http\Middleware;

use App\Backup\RuntimeState;
use App\Models\ServiceAccount;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use App\Support\Correlation;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

class ServiceAccountAuth
{
    public function __construct(private readonly RuntimeState $state) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();
        $account = preg_match('/\Abpmsc_[a-f0-9]{64}\z/', $token)
            ? ServiceAccount::with('user')->where('token_hash', hash('sha256', $token))->first()
            : null;
        $outcome = 'blocked';
        $request->attributes->set(ServiceAccount::class, $account);

        try {
            if (! $account || ! $account->active()) {
                throw new ApiProblem(401, 'Chave inválida', 'Informe uma chave de serviço vigente.', 'invalid_service_key');
            }
            if (RateLimiter::hit('public-api:'.$account->id, 60) > 60) {
                return response()->json((new ApiProblem(429, 'Limite de requisições', 'Tente novamente em instantes.', 'service_rate_limit'))->toArray(Correlation::id()),
                    429, ['Content-Type' => 'application/problem+json', 'Retry-After' => (string) RateLimiter::availableIn('public-api:'.$account->id)]);
            }
            if ($account->allowed_ips && ! IpUtils::checkIp((string) $request->ip(), $account->allowed_ips)) {
                throw ApiProblem::forbidden('IP fora da lista da conta de serviço.', 'service_ip_denied');
            }

            if ($this->state->mode() === RuntimeState::SAFE) {
                throw ApiProblem::unavailable('Sistema em revisão após restauração.', 'safe_mode');
            }

            $response = $next($request);
            $outcome = match (true) {
                $response->getStatusCode() >= 500 => 'failure',
                $response->getStatusCode() >= 400 => 'blocked',
                default => 'success',
            };

            return $response;
        } finally {
            AuditLogger::record('public_api.request', 'service_account', $account?->id, actor: $account?->user, outcome: $outcome);
        }
    }
}
