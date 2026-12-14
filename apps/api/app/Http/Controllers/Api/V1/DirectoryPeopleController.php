<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\ApiProblem;
use App\Support\PeopleOptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Busca de usuários e grupos para o editor de fluxos (visibilidade da etapa, ADR-0029). Só quem edita fluxos usa:
 * `/admin/users` exige permissão de administração e o designer recebe 403. Devolve apenas id, nome, área e situação.
 */
class DirectoryPeopleController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $this->requireRole('admin', 'designer');
        $ids = PeopleOptions::parseIds((string) $request->query('ids', ''));
        if ($ids !== []) {
            return response()->json(['data' => PeopleOptions::resolve($ids)]);
        }
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) > PeopleOptions::MAX_QUERY) {
            throw ApiProblem::validation(['q' => ['Busque por até '.PeopleOptions::MAX_QUERY.' caracteres.']]);
        }

        return response()->json(['data' => PeopleOptions::search($q)]);
    }
}
