<?php

namespace App\Http\Controllers\Api\V1;

use App\Runtime\InstanceSearch;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** M11: busca global (topo e "Ver todos os resultados"). */
class SearchController extends ApiController
{
    /** GET /search?q=&page=&perPage=&scope=top|all (top: contagem até 100) */
    public function index(Request $request, InstanceSearch $search): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1'], 'perPage' => ['nullable', 'integer', 'min:5', 'max:50'], 'scope' => ['nullable', 'in:top,all']]);
        $q = trim((string) ($data['q'] ?? ''));
        if (mb_strlen($q) < InstanceSearch::MIN_LENGTH) {
            throw ApiProblem::validation(['q' => ['Digite pelo menos 3 caracteres para buscar.']]);
        }

        return response()->json(['query' => $q, ...$search->search($this->user(), $q, (int) ($data['page'] ?? 1), (int) ($data['perPage'] ?? 20), ($data['scope'] ?? 'all') === 'top' ? 100 : 0)]);
    }
}
