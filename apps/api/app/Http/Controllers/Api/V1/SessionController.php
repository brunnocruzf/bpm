<?php

namespace App\Http\Controllers\Api\V1;

use App\Auth\AuthMethods;
use App\Authorization\Permissions;
use App\Backup\RuntimeState;
use App\Flow\StageCatalog;
use App\Forms\FieldCatalog;
use App\Identity\UserPhotoService;
use App\Models\BpmGroup;
use App\Models\ProcessInstance;
use App\Models\TaskProjection;
use App\Models\User;
use App\Settings\SettingsRepository;
use App\Settings\Types\CategoriesSettings;
use App\Tenancy\TenantChannel;
use Illuminate\Http\JsonResponse;

class SessionController extends ApiController
{
    public function me(UserPhotoService $photos): JsonResponse
    {
        $user = $this->user();
        $groups = BpmGroup::whereIn('key', $user->groups ?? [])->get(['key', 'name']);
        $myTasks = TaskProjection::whereIn('status', [TaskProjection::OPEN, TaskProjection::CLAIMED])
            ->whereIn('process_instance_id', ProcessInstance::real()->select('id')) // tarefas do "Testar rascunho" não contam (como em /tasks)
            ->where(fn ($q) => $q->where('assignee_id', $user->id)->orWhere(fn ($q2) => $q2->whereNull('assignee_id')->whereIn('candidate_group', $user->groups ?: ['__none__'])))
            ->count();

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'area' => $user->area,
            'roles' => $user->roles ?? [],
            'groups' => $groups,
            'safeMode' => app(RuntimeState::class)->mode() === RuntimeState::SAFE,
            'permissions' => [
                'design' => $user->hasRole('designer', 'admin'),
                'publish' => $user->hasRole('publisher', 'admin'),
                'start' => $user->hasRole('initiator'),
                'work' => $user->hasRole('task_worker'),
                'audit' => $user->hasRole('auditor', 'admin'),
                'admin' => $user->hasRole('admin'),
                // permissões granulares (Gates) — apenas apresentação; o servidor decide
                ...Permissions::for($user),
            ],
            'counters' => ['openTasks' => $myTasks],
            // foto importada do Entra ID: só a versão (os bytes vêm de /me/photo)
            'photo' => ($v = $photos->version($user)) && $photos->enabled() ? ['version' => $v] : null,
            // método do login atual (entra | demo | superadmin) e, para o SuperAdmin, a expiração da sessão
            'auth' => request()->attributes->get('bpm.auth', ['method' => AuthMethods::ENTRA]),
            // tempo real (ADR-0028): chave pública e prefixo do WebSocket; null = desligado, a tela só consulta de tempos em tempos
            'realtime' => config('bpm.realtime.enabled') && config('broadcasting.default') !== 'null'
                ? ['key' => (string) config('broadcasting.connections.reverb.key'), 'path' => (string) config('bpm.realtime.path'), 'channel' => TenantChannel::user((string) $user->id)]
                : null,
        ]);
    }

    /** Perfis fictícios do acesso de visitante (demonstração). Inexistente com a demonstração desabilitada e em produção. */
    public function devUsers(): JsonResponse
    {
        abort_unless(AuthMethods::demoEnabled(), 404);

        return response()->json(User::whereNotNull('username')->whereNull('entra_oid')->where('auth_source', User::SOURCE_DEMO)->where('is_active', true)
            ->orderBy('name')->get(['username', 'name', 'area', 'roles', 'groups']));
    }

    public function meta(SettingsRepository $settings): JsonResponse
    {
        $categories = new CategoriesSettings;

        return response()->json([
            'groups' => BpmGroup::query()->selectable()->orderBy('name')->get(['key', 'name', 'description']),
            // arquivados continuam legíveis por nome nos registros existentes (fora dos seletores);
            // o nome é o da hora do arquivamento (snapshot estável; fallback para o atual em registros antigos)
            'archivedGroups' => BpmGroup::query()->whereNotNull('archived_at')
                ->orderByRaw('COALESCE(archived_name, name)')->get(['key', 'name', 'archived_name'])
                ->map(fn (BpmGroup $g) => ['key' => $g->key, 'name' => $g->archived_name ?? $g->name])->values(),
            'categories' => $categories->present($settings->value($categories))['items'],
            ...FieldCatalog::describe(),
            ...StageCatalog::describe(),
        ]);
    }
}
