<?php

namespace App\Http\Middleware;

use App\Support\ApiProblem;
use App\Tenancy\TenancyConfig;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolve o tenant pelo Host (roadmap, seção 8, passos 6 e 7), logo depois do AssignCorrelationId.
 *
 * - Multiempresa desligada (padrão): não faz nada. Nunca infere tenant de header, cookie, query ou payload.
 * - Ligada: falha fechada. Host desconhecido, domínio pending/suspended e tenant suspenso respondem o mesmo 404 genérico.
 * - /up é agnóstico de tenant e não revela domínios.
 */
class ResolveTenant
{
    public function __construct(private readonly TenantResolver $resolver, private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! TenancyConfig::fromConfig()->enabled || $request->is('up')) {
            return $next($request);
        }

        $tenant = $this->resolver->resolve($request->getHost());
        if ($tenant === null) {
            throw ApiProblem::notFound();
        }
        $this->context->bind($tenant);

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->context->clear();
    }
}
