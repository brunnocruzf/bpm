<?php

namespace App\Http\Controllers\Api\V1;

use App\Forms\FormioSchema;
use App\Models\BpmGroup;
use App\Models\User;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Opções do campo "Pessoa ou grupo" (M06): usuários ativos e grupos existentes, conforme a configuração do campo.
 * Só vale dentro de um formulário que o usuário pode preencher e que tem o campo informado.
 */
class FormPeopleController extends ApiController
{
    use AuthorizesFormContext;

    private const LIMIT = 20;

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

        $ids = array_slice(array_values(array_filter(array_map('trim', explode(',', (string) $request->query('ids', ''))))), 0, self::LIMIT);
        if ($ids !== []) {
            return response()->json(['data' => $this->resolve($ids)]);
        }

        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) > 80) {
            throw ApiProblem::validation(['q' => ['Busque por até 80 caracteres.']]);
        }
        $like = '%'.addcslashes(mb_strtolower($q), '%_\\').'%';

        $users = User::query()->where('is_active', true)->where(fn ($w) => $w->whereNull('account_enabled')->orWhere('account_enabled', true))
            ->when($q !== '', fn ($w) => $w->whereRaw("LOWER(name) LIKE ? ESCAPE '\\'", [$like]))
            ->when($limitGroup !== '', fn ($w) => $w->whereJsonContains('groups', $limitGroup))
            ->orderBy('name')->limit(self::LIMIT)->get()
            ->map(fn (User $u) => $this->userRow($u));
        $groups = $allowGroups
            ? BpmGroup::query()->when($q !== '', fn ($w) => $w->whereRaw("LOWER(name) LIKE ? ESCAPE '\\'", [$like]))
                ->orderBy('name')->limit(self::LIMIT)->get()->map(fn (BpmGroup $g) => $this->group($g))
            : collect();

        return response()->json(['data' => $groups->concat($users)->values()]);
    }

    /**
     * Rótulos dos valores já gravados no campo (UUID de usuário ou chave de grupo), ativos ou não.
     *
     * @param  list<string>  $ids
     * @return list<array<string,mixed>>
     */
    private function resolve(array $ids): array
    {
        $uuids = array_values(array_filter(array_map('strtolower', $ids), fn ($id) => Str::isUuid($id)));
        $keys = array_values(array_filter($ids, fn ($id) => ! Str::isUuid($id)));
        $users = $uuids === [] ? collect() : User::whereIn('id', $uuids)->get()->map(fn (User $u) => $this->userRow($u));
        $groups = $keys === [] ? collect() : BpmGroup::whereIn('key', $keys)->get()->map(fn (BpmGroup $g) => $this->group($g));

        return $groups->concat($users)->values()->all();
    }

    /** @return array<string,mixed> */
    private function userRow(User $u): array
    {
        return ['type' => 'user', 'id' => $u->id, 'name' => $u->name, 'area' => $u->area, 'active' => $u->is_active !== false && $u->account_enabled !== false];
    }

    /** @return array<string,mixed> */
    private function group(BpmGroup $g): array
    {
        return ['type' => 'group', 'id' => $g->key, 'name' => $g->name, 'active' => true];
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
