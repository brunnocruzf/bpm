<?php

namespace App\Support;

use App\Models\BpmGroup;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Opções de "pessoa ou grupo": usuários ativos e grupos existentes, com busca por nome. Usada pelo campo "Pessoa ou grupo"
 * do formulário (FormPeopleController) e pelo editor de fluxos (DirectoryPeopleController, visibilidade da etapa).
 */
final class PeopleOptions
{
    public const LIMIT = 20;

    public const MAX_QUERY = 80;

    /** @return list<string> até LIMIT valores (UUID de usuário ou chave de grupo) de "a,b,c" */
    public static function parseIds(string $raw): array
    {
        return array_slice(array_values(array_filter(array_map('trim', explode(',', $raw)))), 0, self::LIMIT);
    }

    /** @return Collection<int,array<string,mixed>> grupos e depois usuários */
    public static function search(string $q, bool $allowGroups = true, string $limitGroup = ''): Collection
    {
        $like = '%'.addcslashes(mb_strtolower($q), '%_\\').'%';
        $users = User::query()->where('is_active', true)->where(fn ($w) => $w->whereNull('account_enabled')->orWhere('account_enabled', true))
            ->when($q !== '', fn ($w) => $w->whereRaw("LOWER(name) LIKE ? ESCAPE '\\'", [$like]))
            ->when($limitGroup !== '', fn ($w) => $w->whereJsonContains('groups', $limitGroup))
            ->orderBy('name')->limit(self::LIMIT)->get()
            ->map(fn (User $u) => self::user($u));
        $groups = $allowGroups
            ? BpmGroup::query()->selectable()->when($q !== '', fn ($w) => $w->whereRaw("LOWER(name) LIKE ? ESCAPE '\\'", [$like]))
                ->orderBy('name')->limit(self::LIMIT)->get()->map(fn (BpmGroup $g) => self::group($g))
            : collect();

        return $groups->concat($users)->values();
    }

    /**
     * Rótulos dos valores já gravados (UUID de usuário ou chave de grupo), ativos ou não.
     *
     * @param  list<string>  $ids
     * @return list<array<string,mixed>>
     */
    public static function resolve(array $ids): array
    {
        $uuids = array_values(array_filter(array_map('strtolower', $ids), fn ($id) => Str::isUuid($id)));
        $keys = array_values(array_filter($ids, fn ($id) => ! Str::isUuid($id)));
        $users = $uuids === [] ? collect() : User::whereIn('id', $uuids)->get()->map(fn (User $u) => self::user($u));
        $groups = $keys === [] ? collect() : BpmGroup::whereIn('key', $keys)->get()->map(fn (BpmGroup $g) => self::group($g));

        return $groups->concat($users)->values()->all();
    }

    /** @return array<string,mixed> */
    public static function user(User $u): array
    {
        return ['type' => 'user', 'id' => $u->id, 'name' => $u->name, 'area' => $u->area, 'active' => $u->is_active !== false && $u->account_enabled !== false];
    }

    /** @return array<string,mixed> */
    public static function group(BpmGroup $g): array
    {
        return ['type' => 'group', 'id' => $g->key, 'name' => $g->name, 'active' => true];
    }
}
