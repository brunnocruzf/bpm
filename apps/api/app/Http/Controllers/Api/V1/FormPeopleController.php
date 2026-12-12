<?php

namespace App\Http\Controllers\Api\V1;

use App\Forms\FormioSchema;
use App\Support\ApiProblem;
use App\Support\PeopleOptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Opções do campo "Pessoa ou grupo" (M06): usuários ativos e grupos existentes, conforme a configuração do campo.
 * Só vale dentro de um formulário que o usuário pode preencher e que tem o campo informado.
 */
class FormPeopleController extends ApiController
{
    use AuthorizesFormContext;

    public function index(Request $request): JsonResponse
    {
        $fieldKey = (string) $request->query('field', '');
        $field = null;
        $this->authorizeContext($request, function (array $components) use ($fieldKey, &$field) {
            $field = $this->personField($components, $fieldKey);

            return $field !== null;
        });
        /** @var array<string,mixed> $field */
        $limitGroup = (string) ($field['limitGroup'] ?? '');
        $allowGroups = ($field['allowGroups'] ?? true) !== false && $limitGroup === '';

        $ids = PeopleOptions::parseIds((string) $request->query('ids', ''));
        if ($ids !== []) {
            return response()->json(['data' => PeopleOptions::resolve($ids)]);
        }

        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) > PeopleOptions::MAX_QUERY) {
            throw ApiProblem::validation(['q' => ['Busque por até '.PeopleOptions::MAX_QUERY.' caracteres.']]);
        }

        return response()->json(['data' => PeopleOptions::search($q, $allowGroups, $limitGroup)]);
    }

    /**
     * @param  array<int,array<string,mixed>>  $components
     * @return array<string,mixed>|null
     */
    private function personField(array $components, string $key): ?array
    {
        foreach ($components as $c) {
            if (($c['type'] ?? '') === 'person' && ($c['key'] ?? null) === $key) {
                return $c;
            }
            $found = $this->personField(FormioSchema::children($c), $key);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
}
