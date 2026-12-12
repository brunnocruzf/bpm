<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditDiff;
use App\Authorization\Permissions;
use App\Engine\EngineCommandProcessor;
use App\Engine\FlowableRestClient;
use App\Groups\GroupUsage;
use App\Integrations\OperationGateway;
use App\Models\BpmGroup;
use App\Models\BpmGroupMembership;
use App\Models\DirectoryRoleMapping;
use App\Models\EngineCommand;
use App\Models\IntegrationBinding;
use App\Models\IntegrationConnection;
use App\Models\IntegrationEndpoint;
use App\Models\IntegrationExecution;
use App\Models\NotificationMessage;
use App\Models\User;
use App\Packages\IntegrationPackages;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Administração: saúde de integrações (sem segredos), reconciliação de comandos e grupos. */
class AdminController extends ApiController
{
    public function integrations(FlowableRestClient $engine, OperationGateway $gateway): JsonResponse
    {
        $this->requireRole('admin', 'auditor');

        return response()->json([
            'engine' => ['name' => 'Flowable REST', 'healthy' => $engine->health()],
            // transporte EFETIVO (vínculo REST ativo tem prioridade sobre o configurado); mapeamentos personalizados
            // sem vínculo ativo aparecem como INATIVO (não têm dados simulados)
            'ax' => collect(IntegrationPackages::active())->flatMap(fn ($package) => $package->fixedOperations())->map(fn ($op) => ['operation' => $op, 'transport' => $gateway->transportName((string) $op), 'configured' => OperationGateway::configuredTransport((string) $op), 'label' => null, 'custom' => false])->values()
                ->concat(IntegrationBinding::custom()->orderBy('label')->get(['operation', 'label'])->map(fn (IntegrationBinding $b) => ['operation' => $b->operation, 'transport' => $gateway->transportName($b->operation), 'configured' => null, 'label' => $b->label, 'custom' => true])),
            'connections' => IntegrationConnection::withCount(['endpoints', 'endpoints as enabled_endpoints_count' => fn ($q) => $q->where('enabled', true)])->orderBy('name')->get()
                ->map(fn (IntegrationConnection $c) => ['id' => $c->id, 'key' => $c->key, 'name' => $c->name, 'system' => $c->system, 'enabled' => $c->enabled, 'environment' => $c->environment,
                    'endpoints' => $c->endpoints_count, 'enabledEndpoints' => $c->enabled_endpoints_count, 'lastTestOk' => $c->last_test['ok'] ?? null, 'lastTestedAt' => $c->last_tested_at?->toIso8601String(),
                    'openapiImportedAt' => $c->openapi_imported_at?->toIso8601String(), 'changedEndpoints' => IntegrationEndpoint::where('connection_id', $c->id)->whereIn('contract_status', ['changed', 'removed'])->count()]),
            'executions24h' => IntegrationExecution::where('created_at', '>=', now()->subDay())->selectRaw('result, count(*) as total')->groupBy('result')->pluck('total', 'result'),
            'outbox' => EngineCommand::selectRaw('state, count(*) as total')->groupBy('state')->pluck('total', 'state'),
            'notifications' => NotificationMessage::selectRaw('state, count(*) as total')->groupBy('state')->pluck('total', 'state'),
            'recentExecutions' => IntegrationExecution::orderByDesc('created_at')->limit(30)->get(['id', 'system', 'operation', 'transport', 'endpoint_key', 'http_status', 'result', 'attempt', 'duration_ms', 'process_instance_id', 'created_at']),
        ]);
    }

    public function commands(Request $request): JsonResponse
    {
        $this->requireRole('admin', 'auditor', 'process_admin');
        $query = EngineCommand::orderByDesc('created_at');
        if ($state = $request->query('state')) {
            $query->whereIn('state', explode(',', (string) $state));
        }

        return response()->json(['data' => $query->limit(200)->get(['id', 'command', 'state', 'attempts', 'process_instance_id', 'task_projection_id', 'definition_version_id', 'last_error', 'correlation_id', 'created_at', 'confirmed_at', 'available_at'])]);
    }

    public function retryCommand(string $id, EngineCommandProcessor $processor): JsonResponse
    {
        Gate::authorize(Permissions::PROCESSES_MANAGE);
        $command = EngineCommand::find($id) ?? throw ApiProblem::notFound();
        $processor->retry($command);

        return response()->json(['id' => $command->id, 'state' => $command->fresh()->state]);
    }

    public function groups(GroupUsage $usage): JsonResponse
    {
        $this->requireRole('admin', 'designer');
        $groups = BpmGroup::orderBy('name')->get();
        $counts = [];
        foreach (User::where('is_active', true)->get(['groups']) as $u) {
            foreach ($u->groups ?? [] as $g) {
                $counts[$g] = ($counts[$g] ?? 0) + 1;
            }
        }
        $usos = $usage->scan($groups->pluck('key')->all());
        $roleMappings = DirectoryRoleMapping::query()->selectRaw('tmsa_group_key, count(*) as total')->groupBy('tmsa_group_key')->pluck('total', 'tmsa_group_key');

        return response()->json(['data' => $groups->map(fn (BpmGroup $g) => [
            'key' => $g->key,
            'name' => $g->name,
            'description' => $g->description,
            'entraGroupId' => $g->entra_group_id,
            'email' => $g->email,
            'activeMembers' => $counts[$g->key] ?? 0,
            'entraRefs' => $g->entra_group_id !== null,
            'roleMappings' => (int) ($roleMappings[$g->key] ?? 0),
            'archived' => $g->archived_at ? ['at' => $g->archived_at->toIso8601String(), 'by' => $g->archived_by] : null,
            'usos' => $usos[$g->key],
        ])]);
    }

    public function storeGroup(Request $request): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $data = $request->validate([
            'key' => ['required', 'string', 'max:40', 'regex:/^[A-Z][A-Z0-9_]*$/', 'unique:bpm_groups,key'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:400'],
            'entraGroupId' => ['nullable', 'uuid', 'unique:bpm_groups,entra_group_id'],
            'email' => ['nullable', 'email', 'max:200'],
        ]);
        $group = BpmGroup::create([
            'key' => $data['key'],
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'entra_group_id' => $data['entraGroupId'] ?? null,
            'email' => $data['email'] ?? null,
        ]);
        AuditLogger::record('group.created', 'bpm_group', $group->id, ['key' => $group->key], context: ['object_name' => $group->name]);

        return response()->json(['key' => $group->key], 201);
    }

    public function updateGroup(Request $request, string $key): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $group = BpmGroup::where('key', $key)->first() ?? throw ApiProblem::notFound();
        $before = $group->only(['name', 'description', 'entra_group_id', 'email']);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:400'],
            'entraGroupId' => ['sometimes', 'nullable', 'uuid'],
            'email' => ['sometimes', 'nullable', 'email', 'max:200'],
        ]);
        $group->fill(array_filter([
            'name' => $data['name'] ?? null,
        ], fn ($v) => $v !== null));
        foreach (['description' => 'description', 'entraGroupId' => 'entra_group_id', 'email' => 'email'] as $in => $col) {
            if (array_key_exists($in, $data)) {
                $group->{$col} = $data[$in];
            }
        }
        $group->save();
        AuditLogger::record('group.updated', 'bpm_group', $group->id, ['fields' => array_keys($data)], diff: AuditDiff::between($before, $group->only(array_keys($before))), context: ['object_name' => $group->name]);

        return response()->json(['key' => $group->key]);
    }

    /**
     * Exclusão do grupo (regra aprovada: só grupo sem nenhum uso, só administrador). Dupla conferência: a varredura
     * de usos se repete dentro da transação que exclui, com a linha do grupo travada; se um uso surgir, nada é
     * excluído. Os vínculos do BPM (membros, exclusões e mapeamentos de papel) são limpos; o Entra ID não é tocado.
     */
    public function deleteGroup(GroupUsage $usage, string $key): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $group = BpmGroup::where('key', $key)->first() ?? throw ApiProblem::notFound();

        $usos = $usage->of($key);
        if ($usos['kind'] !== GroupUsage::FREE) {
            throw new ApiProblem(409, 'Este grupo não pode ser excluído',
                "A chave {$key} ainda é usada em ".self::places($usos['total']).'. Excluir agora quebraria a atribuição destas etapas. Nada foi excluído.',
                'group_in_use', [], ['usos' => $usos]);
        }

        return DB::transaction(function () use ($group, $key, $usage) {
            $group->lockForUpdate()->firstOrFail();
            $usos = $usage->of($key); // refeita dentro da transação: vê a fila do travamento
            if ($usos['kind'] !== GroupUsage::FREE) {
                throw new ApiProblem(409, 'Não foi possível excluir',
                    "Enquanto você confirmava, alguém passou a usar a chave {$key} em ".$usos['summary'].' Nada foi excluído.',
                    'group_still_in_use', [], ['usos' => $usos]);
            }

            // vínculos que concedem o grupo (manual e entra_import): tiram a chave de manual_groups
            $grants = BpmGroupMembership::where('group_id', $group->id)->where('source', '!=', 'excluded')->distinct()->pluck('user_id');
            // bloqueios locais (excluded): tiram a chave de excluded_groups (e do legado "groups", quando não rastreado)
            $blocks = BpmGroupMembership::where('group_id', $group->id)->where('source', 'excluded')->distinct()->pluck('user_id');
            foreach ($grants as $userId) {
                $user = User::find($userId);
                if ($user === null) {
                    continue;
                }
                $user->forceFill(['manual_groups' => array_values(array_diff($user->manual_groups ?? [], [$key]))]);
                $user->recomputeEffectiveGroups();
                $user->save();
            }
            foreach ($blocks as $userId) {
                $user = User::find($userId);
                if ($user === null) {
                    continue;
                }
                $user->forceFill(['excluded_groups' => array_values(array_diff($user->excluded_groups ?? [], [$key]))]);
                if (! $user->hasTrackedAccessSources()) {
                    $user->groups = array_values(array_diff($user->groups ?? [], [$key]));
                }
                $user->recomputeEffectiveGroups();
                $user->save();
            }
            $mappings = DirectoryRoleMapping::where('tmsa_group_key', $key)->delete();
            BpmGroupMembership::where('group_id', $group->id)->delete();
            $group->delete();

            AuditLogger::record('group.deleted', 'bpm_group', $group->id, ['key' => $key, 'members' => $grants->count() + $blocks->count(), 'roleMappings' => $mappings], context: ['object_name' => $group->name]);

            return response()->json(null, 204);
        });
    }

    /**
     * Arquivamento (regra aprovada, decisão do Produto): só grupo com uso apenas histórico e sem solicitação em
     * andamento; grupo sem nenhum uso não se arquiva (excluir, não arquivar). Idempotente. Arquivado some dos
     * seletores e continua valendo nos registros existentes.
     */
    public function archiveGroup(GroupUsage $usage, string $key): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $group = BpmGroup::where('key', $key)->first() ?? throw ApiProblem::notFound();
        if ($group->isArchived()) {
            return response()->json(['key' => $group->key]);
        }

        $usos = $usage->of($key);
        if ($usos['kind'] === GroupUsage::IN_USE) {
            throw new ApiProblem(409, 'O grupo não pode ser arquivado',
                "A chave {$key} ainda é usada em ".self::places($usos['total']).'.', 'group_active_use', [], ['usos' => $usos]);
        }
        if ($usos['inProgress'] > 0) {
            throw new ApiProblem(409, 'O grupo não pode ser arquivado',
                "Há {$usos['inProgress']} ".($usos['inProgress'] === 1 ? 'solicitação em andamento' : 'solicitações em andamento')
                    .' que dependem desta chave. Só é possível arquivar quando todas forem encerradas.',
                'group_active_use', [], ['usos' => $usos]);
        }
        if ($usos['kind'] !== GroupUsage::HISTORY) {
            throw new ApiProblem(409, 'O grupo não pode ser arquivado',
                "O grupo {$group->name} nunca foi usado: a regra aprovada é excluir, não arquivar.", 'group_not_archivable', [], ['usos' => $usos]);
        }

        $group->update(['archived_at' => now(), 'archived_by' => $this->user()->id, 'archived_name' => $group->name]);
        AuditLogger::record('group.archived', 'bpm_group', $group->id, ['key' => $group->key], context: ['object_name' => $group->name]);

        return response()->json(['key' => $group->key]);
    }

    /** O grupo volta a valer para novas escolhas (idempotente). */
    public function unarchiveGroup(string $key): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $group = BpmGroup::where('key', $key)->first() ?? throw ApiProblem::notFound();
        if (! $group->isArchived()) {
            return response()->json(['key' => $group->key]);
        }
        $group->update(['archived_at' => null, 'archived_by' => null, 'archived_name' => null]);
        AuditLogger::record('group.restored', 'bpm_group', $group->id, ['key' => $group->key], context: ['object_name' => $group->name]);

        return response()->json(['key' => $group->key]);
    }

    /** "1 lugar" / "3 lugares". */
    private static function places(int $n): string
    {
        return $n.' '.($n === 1 ? 'lugar' : 'lugares');
    }

    public function users(): JsonResponse
    {
        if (! Permissions::allows($this->user(), Permissions::SETTINGS_MANAGE) && ! Permissions::allows($this->user(), Permissions::PROCESSES_MANAGE)) {
            throw ApiProblem::forbidden();
        }

        return response()->json(['data' => User::orderBy('name')->get(['id', 'name', 'area', 'roles', 'groups', 'is_active', 'last_seen_at', 'disabled_reason', 'directory_synced_at', 'user_type'])]);
    }
}
