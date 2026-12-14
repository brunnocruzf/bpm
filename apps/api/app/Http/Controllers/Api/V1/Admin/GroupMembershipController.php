<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Authorization\Permissions;
use App\Groups\GroupGuard;
use App\Http\Controllers\Api\V1\ApiController;
use App\Identity\DirectorySyncService;
use App\Identity\EntraGraphDirectorySync;
use App\Identity\Graph\GraphException;
use App\Models\BpmGroup;
use App\Models\BpmGroupMembership;
use App\Models\User;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Membros de grupos/raias (settings.manage). Quatro origens de acesso: vínculo manual (BPM TMSA), importação
 * sob demanda do grupo Entra (entra_import), token do Entra e sincronização/mapeamento. Vínculos manuais e
 * importados podem ser removidos (DELETE members). O vínculo que vem do Entra ou do mapeamento não pode ser
 * apagado na origem (o Entra ID nunca é alterado), então é BLOQUEADO localmente (PUT exclusions): o bloqueio
 * sobrevive a logins e sincronizações até ser restaurado (DELETE exclusions).
 */
class GroupMembershipController extends ApiController
{
    /** Vínculo criado pela importação sob demanda do grupo Entra (GET entra-members / POST members/import-entra). */
    private const SOURCE_ENTRA_IMPORT = 'entra_import';

    public function __construct(private readonly GroupGuard $guard) {}

    private function authorizeAdmin(): void
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
    }

    public function index(Request $request, string $key)
    {
        $this->authorizeAdmin();
        $group = BpmGroup::where('key', $key)->first() ?? throw ApiProblem::notFound();
        $members = User::whereJsonContains('groups', $group->key)->orderBy('name')->paginate(min(100, max(1, (int) $request->query('perPage', 25))));
        $links = BpmGroupMembership::with('group')->where('group_id', $group->id)->whereIn('source', ['manual', self::SOURCE_ENTRA_IMPORT])->get()->keyBy('user_id');
        $excluded = BpmGroupMembership::with('user')->where('group_id', $group->id)->where('source', 'excluded')->orderByDesc('created_at')->get();

        return response()->json(['group' => ['key' => $group->key, 'name' => $group->name, 'description' => $group->description, 'entraGroupId' => $group->entra_group_id],
            'data' => $members->getCollection()->map(function (User $user) use ($group, $links) {
                $link = $links->get($user->id);
                $source = $link !== null ? $link->source : (in_array($group->key, $user->token_groups ?? [], true) ? 'entra_token' : (in_array($group->key, $user->directory_groups ?? [], true) ? 'entra_sync' : 'existing_mapping'));

                return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'authSource' => $user->auth_source, 'active' => $user->is_active,
                    'source' => $source, 'createdAt' => $link?->created_at?->toIso8601String(), 'createdBy' => $link?->created_by_name];
            })->values(),
            'excluded' => $excluded->map(fn (BpmGroupMembership $m) => ['id' => $m->user->id, 'name' => $m->user->name, 'email' => $m->user->email, 'authSource' => $m->user->auth_source,
                'createdAt' => $m->created_at?->toIso8601String(), 'createdBy' => $m->created_by_name])->values(),
            'meta' => ['currentPage' => $members->currentPage(), 'lastPage' => $members->lastPage(), 'total' => $members->total()]]);
    }

    public function store(Request $request, string $key)
    {
        $this->authorizeAdmin();
        $group = BpmGroup::where('key', $key)->first() ?? throw ApiProblem::notFound();
        $data = $request->validate(['userIds' => ['required', 'array', 'min:1', 'max:100'], 'userIds.*' => ['required', 'uuid', 'distinct', 'exists:users,id']]);
        $users = User::whereIn('id', $data['userIds'])->get()->keyBy('id');
        foreach ($users as $user) {
            if (! in_array($user->auth_source, [User::SOURCE_LOCAL, User::SOURCE_ENTRA], true)) {
                throw ApiProblem::validation(['userIds' => ['Contas de visitante e de emergência não podem receber vínculos de grupo.']]);
            }
            if ($user->is_active !== true) {
                throw ApiProblem::validation(['userIds' => ["A conta {$user->name} está inativa e não pode receber novas atribuições."]]);
            }
            if (BpmGroupMembership::where('group_id', $group->id)->where('user_id', $user->id)->where('source', 'manual')->exists()) {
                throw ApiProblem::conflict("{$user->name} já possui vínculo manual neste grupo.", 'membership_exists');
            }
        }
        DB::transaction(function () use ($users, $group) {
            foreach ($users as $user) {
                // adicionar manualmente é uma decisão explícita do administrador: desfaz um bloqueio local anterior
                $this->clearExclusion($user, $group, 'manual_add');
                $membership = BpmGroupMembership::create(['group_id' => $group->id, 'user_id' => $user->id, 'source' => 'manual', 'created_by' => $this->user()->id, 'created_by_name' => $this->user()->name, 'created_at' => now()]);
                $user->forceFill(['manual_groups' => array_values(array_unique([...($user->manual_groups ?? []), $group->key]))]);
                $user->recomputeEffectiveGroups();
                $user->save();
                AuditLogger::record('identity.local_group_member_added', 'bpm_group_membership', (string) $membership->id, ['groupKey' => $group->key, 'source' => 'manual'], null, $this->user(), context: ['object_name' => $group->name.' — '.$user->name]);
            }
        });

        return response()->json(['added' => $users->count()], 201);
    }

    /**
     * Prévia dos membros do grupo do Entra vinculado (Microsoft Graph, app-only): exibe todos, marca matched
     * quem tem conta BPM com entra_oid correspondente (só matched pode ser importado; não cria usuários).
     */
    public function entraMembers(string $key)
    {
        $this->authorizeAdmin();
        $group = BpmGroup::where('key', $key)->first() ?? throw ApiProblem::notFound();
        $this->requireEntraGroup($group);
        $members = $this->graphMembers($group);
        $byOid = User::whereNotNull('entra_oid')->whereIn('entra_oid', array_column($members, 'id'))->get()->keyBy('entra_oid');

        return response()->json(['group' => ['key' => $group->key, 'name' => $group->name, 'entraGroupId' => $group->entra_group_id],
            'data' => collect($members)->map(fn (array $u) => [
                'id' => (string) $u['id'], 'displayName' => $u['displayName'] ?? null, 'mail' => $u['mail'] ?? null,
                'userPrincipalName' => $u['userPrincipalName'] ?? null, 'accountEnabled' => ($u['accountEnabled'] ?? true) !== false,
                'matched' => isset($byOid[$u['id']]), 'userId' => $byOid[$u['id']]->id ?? null,
            ])->values()]);
    }

    /**
     * Importa sob demanda membros do grupo do Entra como vínculos entra_import (idempotente: reimportar não
     * duplica). Importa todos os elegíveis do lote — quem não tem conta BPM, tem auth_source fora de
     * local/entra, ou está inativo é pulado (não falha o lote inteiro) e volta em "skipped" com o motivo.
     * Cada vínculo entra no cálculo do acesso efetivo via manual_groups (decisão administrativa, como o
     * manual) e fica rastreável na tabela com source entra_import.
     */
    public function importEntra(Request $request, string $key)
    {
        $this->authorizeAdmin();
        $group = BpmGroup::where('key', $key)->first() ?? throw ApiProblem::notFound();
        $this->requireEntraGroup($group);
        $data = $request->validate(['entraUserIds' => ['required', 'array', 'min:1', 'max:100'], 'entraUserIds.*' => ['required', 'uuid', 'distinct']]);
        $byOid = User::whereNotNull('entra_oid')->whereIn('entra_oid', $data['entraUserIds'])->get()->keyBy('entra_oid');
        $eligible = [];
        $skipped = [];
        foreach ($data['entraUserIds'] as $oid) {
            $user = $byOid[$oid] ?? null;
            if (! $user) {
                $skipped[] = ['entraUserId' => $oid, 'reason' => 'not_matched'];
            } elseif (! in_array($user->auth_source, [User::SOURCE_LOCAL, User::SOURCE_ENTRA], true)) {
                $skipped[] = ['entraUserId' => $oid, 'reason' => 'auth_source_not_eligible'];
            } elseif ($user->is_active !== true) {
                $skipped[] = ['entraUserId' => $oid, 'reason' => 'inactive'];
            } else {
                $eligible[] = $user;
            }
        }
        $imported = 0;
        DB::transaction(function () use ($eligible, $group, &$imported) {
            foreach ($eligible as $user) {
                // createOrFirst: dois imports simultâneos não estouram a unicidade (group, user, source)
                $row = BpmGroupMembership::createOrFirst(['group_id' => $group->id, 'user_id' => $user->id, 'source' => self::SOURCE_ENTRA_IMPORT], ['created_by' => $this->user()->id, 'created_by_name' => $this->user()->name, 'created_at' => now()]);
                if (! $row->wasRecentlyCreated) {
                    continue;
                }
                $imported++;
                $user->forceFill(['manual_groups' => array_values(array_unique([...($user->manual_groups ?? []), $group->key]))]);
                $user->recomputeEffectiveGroups();
                $user->save();
            }
            AuditLogger::record('identity.group_members_imported', 'bpm_group', $group->id, ['groupKey' => $group->key, 'requested' => count($eligible), 'imported' => $imported], null, $this->user(), context: ['object_name' => $group->name]);
        });

        return response()->json(['requested' => count($data['entraUserIds']), 'imported' => $imported, 'skipped' => $skipped], 201);
    }

    /** Remove o vínculo MANUAL. Vínculos importados do Entra também são removíveis; o restante é bloqueado por exclude(). */
    public function destroy(string $key, string $userId)
    {
        $this->authorizeAdmin();
        $group = BpmGroup::where('key', $key)->first() ?? throw ApiProblem::notFound();
        $user = User::find($userId) ?? throw ApiProblem::notFound();
        $link = BpmGroupMembership::where('group_id', $group->id)->where('user_id', $user->id)->where('source', 'manual')->first();
        if (! $link) {
            $imported = $this->importedLink($group, $user);
            if ($imported) {
                // guard: a remoção não pode deixar uma etapa em operação sem ninguém apto (409 group_last_responsible)
                $this->guard->guarded([$group->key], fn () => $this->removeImportedLink($group, $user, $imported), fn (BpmGroup $g, array $item) => GroupGuard::memberMessage($user->name, $item));

                return response()->noContent();
            }
            if (in_array($group->key, $user->groups ?? [], true)) {
                throw ApiProblem::conflict('Este acesso vem do Entra ou de um mapeamento e não é um vínculo removível. Use "Remover do grupo" para bloqueá-lo neste sistema (o Entra ID não é alterado).', 'membership_not_manual');
            }
            throw ApiProblem::notFound();
        }
        // se o usuário também tem vínculo importado, o grupo continua concedido: não apagar manual_groups
        $alsoImported = (bool) $this->importedLink($group, $user);
        $this->guard->guarded([$group->key], fn () => $this->removeManualLink($group, $user, $link, keepGrant: $alsoImported), fn (BpmGroup $g, array $item) => GroupGuard::memberMessage($user->name, $item));

        return response()->noContent();
    }

    /**
     * Remove o usuário do grupo/raia neste sistema, qualquer que seja a origem do vínculo. Vínculos do Entra
     * (token, sincronização ou importação) ou de mapeamento ficam registrados como bloqueio local (idempotente)
     * e continuam valendo na origem.
     */
    public function exclude(string $key, string $userId)
    {
        $this->authorizeAdmin();
        $group = BpmGroup::where('key', $key)->first() ?? throw ApiProblem::notFound();
        $user = User::find($userId) ?? throw ApiProblem::notFound();
        if ($user->auth_source === User::SOURCE_SUPERADMIN) {
            throw ApiProblem::validation(['userId' => ['A conta de emergência (SuperAdmin) não participa de grupos.']]);
        }
        if (BpmGroupMembership::where('group_id', $group->id)->where('user_id', $user->id)->where('source', 'excluded')->exists()) {
            return response()->noContent();
        }
        $link = BpmGroupMembership::where('group_id', $group->id)->where('user_id', $user->id)->where('source', 'manual')->first();
        $imported = $this->importedLink($group, $user);
        $derived = $this->derivedSources($user, $group);
        if (! $link && ! $imported && ! $derived) {
            throw ApiProblem::notFound('O usuário não é membro deste grupo.');
        }
        // guard: o bloqueio não pode deixar uma etapa em operação sem ninguém apto (409 group_last_responsible)
        $this->guard->guarded([$group->key], function () use ($group, $user, $link, $imported, $derived) {
            if ($link) {
                $this->removeManualLink($group, $user, $link, keepGrant: (bool) $imported);
            }
            if (! $derived && ! $imported) {
                return; // só havia vínculo manual: nada a bloquear
            }
            // createOrFirst: dois PUT simultâneos não estouram a unicidade (group, user, source); só o primeiro audita
            $row = BpmGroupMembership::createOrFirst(['group_id' => $group->id, 'user_id' => $user->id, 'source' => 'excluded'], ['created_by' => $this->user()->id, 'created_by_name' => $this->user()->name, 'created_at' => now()]);
            if (! $row->wasRecentlyCreated) {
                return;
            }
            $user->forceFill(['excluded_groups' => array_values(array_unique([...($user->excluded_groups ?? []), $group->key]))]);
            $user->recomputeEffectiveGroups();
            $user->save();
            $sources = [...$derived, ...($imported ? [self::SOURCE_ENTRA_IMPORT] : [])];
            AuditLogger::record('identity.group_member_excluded', 'bpm_group_membership', (string) $row->id, ['groupKey' => $group->key, 'sources' => $sources, 'alsoRemovedManualLink' => (bool) $link], null, $this->user(), context: ['object_name' => $group->name.' — '.$user->name]);
        }, fn (BpmGroup $g, array $item) => GroupGuard::memberMessage($user->name, $item));

        return response()->noContent();
    }

    /** Desfaz o bloqueio local: o vínculo volta a valer se a origem (Entra/mapeamento) ainda o concede. */
    public function restore(string $key, string $userId)
    {
        $this->authorizeAdmin();
        $group = BpmGroup::where('key', $key)->first() ?? throw ApiProblem::notFound();
        $user = User::find($userId) ?? throw ApiProblem::notFound();
        if (! BpmGroupMembership::where('group_id', $group->id)->where('user_id', $user->id)->where('source', 'excluded')->exists()) {
            throw ApiProblem::notFound('Não há bloqueio deste usuário neste grupo.');
        }
        DB::transaction(function () use ($group, $user) {
            $this->clearExclusion($user, $group, 'restore');
            $user->save();
        });

        return response()->noContent();
    }

    /** @return list<string> origens que concedem o grupo, além do vínculo manual (token, sincronização ou legado) */
    private function derivedSources(User $user, BpmGroup $group): array
    {
        $sources = [];
        if (in_array($group->key, $user->token_groups ?? [], true)) {
            $sources[] = 'entra_token';
        }
        if (in_array($group->key, $user->directory_groups ?? [], true)) {
            $sources[] = 'entra_sync';
        }
        // legado: o grupo está em "groups" sem vir de origem rastreada nem de vínculo manual
        if (! $sources && ! in_array($group->key, $user->manual_groups ?? [], true) && in_array($group->key, $user->groups ?? [], true)) {
            $sources[] = 'existing_mapping';
        }

        return $sources;
    }

    private function removeManualLink(BpmGroup $group, User $user, BpmGroupMembership $link, bool $keepGrant = false): void
    {
        $link->delete();
        if (! $keepGrant) {
            // keepGrant: o usuário também tem vínculo entra_import, que segue concedendo o grupo
            $user->forceFill(['manual_groups' => array_values(array_diff($user->manual_groups ?? [], [$group->key]))]);
        }
        $user->recomputeEffectiveGroups();
        $user->save();
        AuditLogger::record('identity.local_group_member_removed', 'bpm_group_membership', (string) $link->id, ['groupKey' => $group->key, 'source' => 'manual'], null, $this->user(), context: ['object_name' => $group->name.' — '.$user->name]);
    }

    /** Remove o vínculo importado do Entra (a composição do grupo lá não é mais importada por aqui). */
    private function removeImportedLink(BpmGroup $group, User $user, BpmGroupMembership $link): void
    {
        $link->delete();
        $user->forceFill(['manual_groups' => array_values(array_diff($user->manual_groups ?? [], [$group->key]))]);
        $user->recomputeEffectiveGroups();
        $user->save();
        AuditLogger::record('identity.entra_import_member_removed', 'bpm_group_membership', (string) $link->id, ['groupKey' => $group->key, 'source' => self::SOURCE_ENTRA_IMPORT], null, $this->user(), context: ['object_name' => $group->name.' — '.$user->name]);
    }

    private function importedLink(BpmGroup $group, User $user): ?BpmGroupMembership
    {
        return BpmGroupMembership::where('group_id', $group->id)->where('user_id', $user->id)->where('source', self::SOURCE_ENTRA_IMPORT)->first();
    }

    /** O grupo precisa ter entra_group_id para prévia/importação do Entra. */
    private function requireEntraGroup(BpmGroup $group): void
    {
        if (! $group->entra_group_id) {
            throw new ApiProblem(422, 'Dados inválidos', 'Este grupo BPM não tem um Object ID de grupo do Entra ID vinculado (Administração → Grupos).', 'group_without_entra_id');
        }
    }

    /** Membros transitivos do grupo Entra via Microsoft Graph, com a infraestrutura de diretório (mock quando configurado). @return list<array<string,mixed>> */
    private function graphMembers(BpmGroup $group): array
    {
        $service = app(DirectorySyncService::class);
        $graph = new EntraGraphDirectorySync($service->client($service->config()));
        $members = [];
        try {
            $graph->transitiveMembers((string) $group->entra_group_id, function (array $page) use (&$members) {
                $members = [...$members, ...$page];
            });
        } catch (GraphException $e) {
            if ($e->errorCode === 'not_found') {
                throw new ApiProblem(422, 'Dados inválidos', 'O grupo do Entra ID vinculado não foi encontrado no diretório. Confira o Object ID em Administração → Grupos.', 'entra_group_not_found');
            }
            throw new ApiProblem(503, 'Microsoft Graph indisponível', $e->getMessage(), $e->errorCode);
        }

        return $members;
    }

    /** Apaga o registro de bloqueio e recalcula os grupos (não salva: o chamador salva na mesma transação). */
    private function clearExclusion(User $user, BpmGroup $group, string $via): void
    {
        $row = BpmGroupMembership::where('group_id', $group->id)->where('user_id', $user->id)->where('source', 'excluded')->first();
        if (! $row) {
            return;
        }
        $row->delete();
        $user->forceFill(['excluded_groups' => array_values(array_diff($user->excluded_groups ?? [], [$group->key]))]);
        if (! $user->hasTrackedAccessSources()) {
            // sem origem rastreada o grupo só existia em "groups": devolve-o
            $user->groups = array_values(array_unique([...($user->groups ?? []), $group->key]));
        }
        $user->recomputeEffectiveGroups();
        AuditLogger::record('identity.group_member_restored', 'bpm_group_membership', (string) $row->id, ['groupKey' => $group->key, 'via' => $via], null, $this->user(), context: ['object_name' => $group->name.' — '.$user->name]);
    }
}
