<?php

namespace App\Http\Middleware;

use App\Auth\AuthMethods;
use App\Support\ApiProblem;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fecha no SERVIDOR as rotas OPERACIONAIS de um provedor que não é o da organização (ADR-0033/0034): a importação de
 * usuários e grupos do Entra, por exemplo, não existe enquanto o provedor é o Google. Responde 404.
 *
 * Só vale para rotas operacionais. As telas de Configurações → Autenticação dos DOIS provedores ficam sempre abertas
 * (settings.manage): é nelas que o administrador prepara, valida e ativa um provedor antes de escolhê-lo.
 * Uso: `RequireIdentityProvider::class.':entra'`.
 */
class RequireIdentityProvider
{
    public function handle(Request $request, Closure $next, ?string $provider = null): Response
    {
        if ($provider !== null && AuthMethods::identityProvider() !== $provider) {
            throw ApiProblem::notFound();
        }

        return $next($request);
    }
}
