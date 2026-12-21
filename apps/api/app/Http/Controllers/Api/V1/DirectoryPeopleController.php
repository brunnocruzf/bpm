<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\FlowDocProfile;
use App\Support\ApiProblem;
use App\Support\PeopleOptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Busca de usuários e grupos para o editor de fluxos (visibilidade da etapa, ADR-0029)
 * e para o controle de acesso de documentos de processo (N37: admin, designer ou dono de documento).
 * Devolve apenas id, nome, área e situação.
 */
class DirectoryPeopleController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $user = $this->user();
        if (! $user->hasRole('admin', 'designer') && ! FlowDocProfile::where('owner_id', $user->id)->exists()) {
            throw ApiProblem::forbidden();
        }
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
