<?php

namespace App\Http\Controllers\Api\V1;

use App\FlowDoc\FlowDocAccess;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessInstance;
use App\Models\TaskProjection;
use App\Models\UserNotification;
use App\Runtime\Access;
use App\Runtime\StageVisibility;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * N08: central de notificações (sino) do próprio usuário. Só entram as de solicitações a que ele ainda tem acesso:
 * perder o acesso esconde a notificação e tira o número do contador. A notificação nunca é mecanismo de autorização.
 */
class NotificationCenterController extends ApiController
{
    /** Quantas notificações recentes entram na conta (a expiração em 90 dias já limita o volume). */
    private const SCAN = 1000;

    public function __construct(private readonly FlowDocAccess $docAccess) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', 'in:all,unread'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $perPage = (int) ($data['perPage'] ?? 20);
        $page = (int) ($data['page'] ?? 1);
        $visible = $this->visible(false);
        $filtered = ($data['status'] ?? 'all') === 'unread' ? $visible->whereNull('read_at')->values() : $visible;
        $slice = $filtered->slice(($page - 1) * $perPage, $perPage)->values();

        return response()->json([
            'data' => $this->present($slice),
            'unreadCount' => $visible->whereNull('read_at')->count(),
            'meta' => ['page' => $page, 'perPage' => $perPage, 'total' => $filtered->count(), 'lastPage' => max(1, (int) ceil($filtered->count() / $perPage))],
        ]);
    }

    /** Contador barato para a consulta periódica do sino: só olha as não lidas. */
    public function summary(): JsonResponse
    {
        return response()->json(['unreadCount' => $this->visible(true)->count()]);
    }

    public function read(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => ['nullable', 'array', 'min:1', 'max:200'], 'ids.*' => ['uuid'], 'all' => ['nullable', 'boolean']]);
        $all = (bool) ($data['all'] ?? false);
        if ($all === (isset($data['ids']) && $data['ids'] !== [])) {
            throw ApiProblem::validation(['ids' => ['Informe as notificações a marcar ou peça todas.']]);
        }
        $query = UserNotification::where('user_id', $this->user()->id)->whereNull('read_at');
        if (! $all) {
            $query->whereIn('id', $data['ids']);
        }
        $updated = $query->update(['read_at' => now('UTC')]);

        return response()->json(['updated' => $updated, 'unreadCount' => $this->visible(true)->count()]);
    }

    /**
     * As notificações do usuário (mais novas primeiro) a que ele ainda tem acesso.
     *
     * @return Collection<int, UserNotification>
     */
    private function visible(bool $onlyUnread): Collection
    {
        $user = $this->user();
        $rows = UserNotification::where('user_id', $user->id)->where('expires_at', '>', now('UTC'))
            ->when($onlyUnread, fn ($q) => $q->whereNull('read_at'))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::SCAN)->get();
        $instances = ProcessInstance::whereIn('id', $rows->pluck('process_instance_id')->filter()->unique())->get()->keyBy('id');
        $versions = ProcessDefinitionVersion::with('catalog')->whereIn('id', $rows->pluck('definition_version_id')->filter()->unique())->get()->keyBy('id');
        // ADR-0029: o aviso de uma tarefa de etapa que o usuário deixou de ver (a visibilidade por campo muda com os dados) some
        $hidden = StageVisibility::hiddenKeysFor($user, $instances);
        $stageOf = $hidden === [] ? collect() : TaskProjection::whereIn('id', $rows->pluck('task_projection_id')->filter()->unique())->pluck('stage_key', 'id');
        $access = [];
        $docAccess = [];

        return $rows->filter(function (UserNotification $n) use ($instances, $versions, $user, &$access, &$docAccess, $hidden, $stageOf) {
            if ($n->definition_version_id !== null) {
                $version = $versions->get($n->definition_version_id);
                if ($version === null) {
                    return false;
                }
                if ($version->catalog?->isDocumentation()) {
                    return $docAccess[$version->catalog_id] ??= $this->docAccess->canSee($user, $version->catalog);
                }

                return true;
            }
            $instance = $instances->get($n->process_instance_id);
            if ($instance === null || ! ($access[$instance->id] ??= Access::canViewInstance($user, $instance))) {
                return false;
            }

            return ! ($n->task_projection_id && in_array($stageOf->get($n->task_projection_id), $hidden[$instance->id] ?? [], true));
        })->values();
    }

    /**
     * @param  Collection<int, UserNotification>  $rows
     * @return list<array<string,mixed>>
     */
    private function present(Collection $rows): array
    {
        $user = $this->user();
        $tasks = TaskProjection::whereIn('id', $rows->pluck('task_projection_id')->filter()->unique())->get()->keyBy('id');
        $versions = ProcessDefinitionVersion::with('catalog')->whereIn('id', $rows->pluck('definition_version_id')->filter()->unique())->get()->keyBy('id');

        return $rows->map(function (UserNotification $n) use ($tasks, $versions, $user) {
            $task = $n->task_projection_id ? $tasks->get($n->task_projection_id) : null;
            $toTask = $task && $task->isActive() && Access::canWork($user, $task);

            $version = $n->definition_version_id ? $versions->get($n->definition_version_id) : null;
            $isDoc = $version?->catalog?->isDocumentation() ?? false;
            if ($isDoc) {
                $revisions = in_array($n->type, ['docflow_review_requested', 'docflow_review_decided'], true);
                $url = '/doc-flows/'.$version->catalog->key.($revisions ? '?tab=revisoes' : '');
                $reference = ['kind' => 'doc_flow', 'taskId' => null, 'instanceId' => null, 'flowKey' => $version->catalog->key];
            } else {
                $url = $version ? '/flows/'.$version->catalog?->key.'/edit' : ($toTask ? '/tasks/'.$task->id : '/instances/'.$n->process_instance_id);
                $reference = ['kind' => $toTask ? 'task' : 'instance', 'taskId' => $n->task_projection_id, 'instanceId' => $n->process_instance_id];
            }

            return [
                'id' => $n->id, 'type' => $n->type, 'title' => $n->title, 'subtitle' => $n->subtitle,
                'reference' => $reference,
                'url' => $url,
                'readAt' => $n->read_at?->toIso8601String(), 'createdAt' => $n->created_at?->toIso8601String(),
            ];
        })->all();
    }
}
