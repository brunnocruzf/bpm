<?php

namespace App\FlowDoc;

use App\Audit\AuditDiff;
use App\Models\BpmGroup;
use App\Models\FlowDocProfile;
use App\Models\ProcessCatalog;
use App\Models\User;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Leitura e alteração do controle de acesso de um documento de processo (Opção B — D4).
 */
final class FlowDocAccessService
{
    public function __construct(
        private readonly FlowDocAccess $access,
        private readonly FlowDocStore $store,
    ) {}

    /**
     * @return array<string,mixed>
     */
    public function show(ProcessCatalog $catalog, User $viewer): array
    {
        $ctx = $this->access->assertCanSee($viewer, $catalog);
        $profile = $ctx['profile'] ?? $this->store->profile($catalog);
        $canSeeDraft = $this->access->canSeeDraft($viewer, $catalog, $profile, $ctx['pending'], true);

        return $this->present($profile, $canSeeDraft);
    }

    /**
     * Atualização parcial do controle de acesso: só altera as chaves presentes em `$data`.
     *
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public function update(ProcessCatalog $catalog, array $data, User $actor): array
    {
        $this->access->assertCanManageAccess($actor, $catalog);

        $profile = DB::transaction(function () use ($catalog, $data, $actor) {
            ProcessCatalog::whereKey($catalog->id)->lockForUpdate()->firstOrFail();
            $profile = FlowDocProfile::where('catalog_id', $catalog->id)->lockForUpdate()->first()
                ?? FlowDocProfile::create(['catalog_id' => $catalog->id, 'data' => []]);

            $before = $this->auditShape($profile);
            $updates = [];

            if (array_key_exists('ownerId', $data)) {
                $updates['owner_id'] = $this->validateOwner($data['ownerId']);
            }
            if (array_key_exists('editors', $data)) {
                $updates['editors'] = $this->validateEditors($data['editors']);
            }
            if (array_key_exists('reviewers', $data)) {
                $updates['reviewers'] = $this->validateReviewers($data['reviewers'], (array) ($profile->reviewers ?? []));
            }
            if (array_key_exists('readers', $data)) {
                [$restricted, $groups] = $this->validateReaders($data['readers'], (array) ($profile->reader_groups ?? []));
                $updates['readers_restricted'] = $restricted;
                $updates['reader_groups'] = $groups;
            }

            if ($updates !== []) {
                $profile->forceFill($updates)->save();
            }

            $after = $this->auditShape($profile);
            if ($before !== $after) {
                $catalog->touch();
                AuditLogger::record(
                    'docflow.access.changed',
                    'process_catalog',
                    $catalog->id,
                    [],
                    null,
                    $actor,
                    diff: AuditDiff::between($before, $after),
                    context: ['flow_key' => $catalog->key, 'object_name' => $catalog->name, 'kind' => $catalog->kind],
                );
            }

            return $profile->fresh(['owner']);
        });

        return $this->present($profile, true);
    }

    /**
     * @return array<string,mixed>
     */
    public function present(FlowDocProfile $profile, bool $includeInternalLists): array
    {
        $owner = $profile->owner_id ? ($profile->relationLoaded('owner') ? $profile->owner : User::find($profile->owner_id)) : null;

        $editorIds = $includeInternalLists ? array_values(array_filter($profile->editors, fn (string $id) => $id !== '')) : [];
        $reviewerEntries = $includeInternalLists ? $profile->reviewers : [];
        $readerKeys = $profile->readers_restricted ? array_values(array_filter($profile->reader_groups, fn (string $k) => $k !== '')) : [];

        $userIds = [...$editorIds];
        $groupKeys = [...$readerKeys];
        foreach ($reviewerEntries as $entry) {
            if ($entry['type'] === 'user') {
                $userIds[] = $entry['id'];
            } elseif ($entry['type'] === 'group') {
                $groupKeys[] = $entry['id'];
            }
        }
        $users = $userIds === [] ? collect() : User::whereIn('id', array_values(array_unique($userIds)))->get(['id', 'name'])->keyBy('id');
        $groups = $groupKeys === [] ? collect() : BpmGroup::whereIn('key', array_values(array_unique($groupKeys)))->get(['key', 'name', 'archived_at', 'archived_name'])->keyBy('key');

        $editors = [];
        foreach ($editorIds as $id) {
            $u = $users->get($id);
            $editors[] = ['id' => $id, 'name' => $u ? $u->name : 'Usuário removido'];
        }

        $reviewers = [];
        foreach ($reviewerEntries as $entry) {
            $type = $entry['type'];
            $id = $entry['id'];
            if ($type === 'user') {
                $u = $users->get($id);
                $reviewers[] = ['type' => 'user', 'id' => $id, 'name' => $u ? $u->name : 'Usuário removido'];
            } elseif ($type === 'group') {
                $g = $groups->get($id);
                $name = $g ? ($g->isArchived() ? ($g->archived_name ?? $g->name) : $g->name) : $id;
                $reviewers[] = ['type' => 'group', 'id' => $id, 'name' => $name];
            }
        }

        $readers = 'all';
        if ($profile->readers_restricted) {
            $readerList = [];
            foreach ($readerKeys as $key) {
                $g = $groups->get($key);
                $name = $g ? ($g->isArchived() ? ($g->archived_name ?? $g->name) : $g->name) : $key;
                $readerList[] = ['id' => $key, 'name' => $name];
            }
            $readers = ['groups' => $readerList];
        }

        return [
            'ownerId' => $owner?->id,
            'owner' => $owner ? ['id' => $owner->id, 'name' => $owner->name] : null,
            'editors' => $editors,
            'reviewers' => $reviewers,
            'readers' => $readers,
        ];
    }

    private function validateOwner(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (! is_string($raw) || ! Str::isUuid($raw)) {
            throw ApiProblem::validation(['ownerId' => ['Informe um dono válido.']]);
        }
        $user = $this->findActiveUser($raw);
        if (! $user) {
            throw ApiProblem::validation(['ownerId' => ['Escolha uma pessoa ativa para ser o dono do documento.']]);
        }

        return $user->id;
    }

    /** @return list<string> */
    private function validateEditors(mixed $raw): array
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            throw ApiProblem::validation(['editors' => ['Envie a lista de editores no formato esperado.']]);
        }
        if (count($raw) > 50) {
            throw ApiProblem::validation(['editors' => ['Escolha no máximo 50 editores.']]);
        }
        $ids = [];
        foreach ($raw as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw ApiProblem::validation(['editors' => ['Um dos editores informados não é uma pessoa válida.']]);
            }
            if (! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }
        $users = User::whereIn('id', $ids)->get()->keyBy('id');
        foreach ($ids as $id) {
            $user = $users->get($id);
            if (! $user || ! $this->isActiveUser($user)) {
                throw ApiProblem::validation(['editors' => ['Todos os editores devem ser pessoas ativas.']]);
            }
            if (! $this->access->hasAuthorRole($user)) {
                throw ApiProblem::validation(['editors' => ['Só quem tem papel de designer ou administrador pode entrar na lista de editores.']]);
            }
        }

        return $ids;
    }

    /**
     * @param  list<array{type?:string,id?:string}>  $existing
     * @return list<array{type:string,id:string}>
     */
    private function validateReviewers(mixed $raw, array $existing): array
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            throw ApiProblem::validation(['reviewers' => ['Envie a lista de revisores no formato esperado.']]);
        }
        if (count($raw) > 50) {
            throw ApiProblem::validation(['reviewers' => ['Escolha no máximo 50 revisores.']]);
        }
        $existingGroups = [];
        foreach ($existing as $entry) {
            if (($entry['type'] ?? null) === 'group' && is_string($entry['id'] ?? null)) {
                $existingGroups[$entry['id']] = true;
            }
        }
        $out = [];
        $seen = [];
        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                throw ApiProblem::validation(['reviewers' => ['Cada revisor deve informar tipo e identificador.']]);
            }
            $type = $entry['type'] ?? null;
            $id = $entry['id'] ?? null;
            if (! in_array($type, ['user', 'group'], true) || ! is_string($id) || trim($id) === '') {
                throw ApiProblem::validation(['reviewers' => ['Cada revisor deve ser uma pessoa ou um grupo válido.']]);
            }
            $id = trim($id);
            $key = $type.':'.$id;
            if (isset($seen[$key])) {
                continue;
            }
            if ($type === 'user') {
                if (! Str::isUuid($id) || ! $this->findActiveUser($id)) {
                    throw ApiProblem::validation(['reviewers' => ['Escolha apenas pessoas ativas na lista de revisores.']]);
                }
            } else {
                $group = BpmGroup::where('key', $id)->first();
                if (! $group) {
                    throw ApiProblem::validation(['reviewers' => ["O grupo \"$id\" não existe."]]);
                }
                if ($group->isArchived() && ! isset($existingGroups[$id])) {
                    throw ApiProblem::validation(['reviewers' => ['Grupo arquivado não pode ser selecionado como revisor.']]);
                }
            }
            $seen[$key] = true;
            $out[] = ['type' => $type, 'id' => $id];
        }

        return $out;
    }

    /**
     * @param  list<string>  $existingGroups
     * @return array{0:bool,1:list<string>}
     */
    private function validateReaders(mixed $raw, array $existingGroups): array
    {
        if ($raw === 'all') {
            return [false, []];
        }
        if (! is_array($raw) || ! array_key_exists('groupIds', $raw) || ! is_array($raw['groupIds']) || ! array_is_list($raw['groupIds'])) {
            throw ApiProblem::validation(['readers' => ['Informe se a leitura é aberta a todos ou escolha ao menos um grupo.']]);
        }
        if (count($raw['groupIds']) > 50) {
            throw ApiProblem::validation(['readers' => ['Escolha no máximo 50 grupos de leitura.']]);
        }
        $existingSet = array_flip($existingGroups);
        $keys = [];
        foreach ($raw['groupIds'] as $id) {
            if (! is_string($id) || trim($id) === '') {
                throw ApiProblem::validation(['readers' => ['Informe chaves válidas de grupos.']]);
            }
            $id = trim($id);
            if (! in_array($id, $keys, true)) {
                $keys[] = $id;
            }
        }
        if ($keys === []) {
            return [true, []];
        }
        $groups = BpmGroup::whereIn('key', $keys)->get()->keyBy('key');
        foreach ($keys as $key) {
            $group = $groups->get($key);
            if (! $group) {
                throw ApiProblem::validation(['readers' => ["O grupo \"$key\" não existe."]]);
            }
            if ($group->isArchived() && ! isset($existingSet[$key])) {
                throw ApiProblem::validation(['readers' => ['Grupo arquivado não pode ser selecionado para leitura.']]);
            }
        }

        return [true, $keys];
    }

    private function findActiveUser(string $id): ?User
    {
        $user = User::find($id);

        return $user && $this->isActiveUser($user) ? $user : null;
    }

    private function isActiveUser(User $user): bool
    {
        return $user->is_active !== false && $user->account_enabled !== false;
    }

    /** @return array<string,mixed> */
    private function auditShape(FlowDocProfile $profile): array
    {
        return [
            'owner_id' => $profile->owner_id,
            'editors' => $profile->editors,
            'reviewers' => $profile->reviewers,
            'readers_restricted' => (bool) $profile->readers_restricted,
            'reader_groups' => $profile->reader_groups,
        ];
    }
}
