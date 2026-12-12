<?php

namespace App\Http\Middleware;

use App\Auth\AuthMethods;
use App\Support\ApiProblem;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fecha no SERVIDOR as rotas do provedor de identidade que não é o desta instância (ADR-0033): esconder o item no menu
 * não basta, o SPA nunca é a autoridade. Responde 404 (a rota "não existe" nesta instância).
 *
 *  - `RequireIdentityProvider::class.':entra'` exige esse provedor;
 *  - sem parâmetro, olha o caminho: tudo sob `admin/settings/entra/` e `admin/settings/logs/entra` exige o Entra.
 */
class RequireIdentityProvider
{
    public function handle(Request $request, Closure $next, ?string $provider = null): Response
    {
        $required = $provider ?? ($request->is('api/v1/admin/settings/entra/*', 'api/v1/admin/settings/logs/entra') ? AuthMethods::ENTRA : null);
        if ($required !== null && AuthMethods::identityProvider() !== $required) {
            throw ApiProblem::notFound();
        }

        return $next($request);
    }
}
