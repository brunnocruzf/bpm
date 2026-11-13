<?php

namespace App\Runtime;

use App\Authorization\Permissions;
use App\Models\DraftTest;
use App\Models\FormSubmission;
use App\Models\ProcessCatalog;
use App\Models\ProcessInstance;
use App\Models\TaskProjection;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Autorização contextual por definição, instância e tarefa. Nega por padrão.
 * Aplicada em toda consulta e transição (filtros de ownership/candidate groups).
 */
final class Access
{
    public static function canStart(User $user, ProcessCatalog $catalog): bool
    {
        if (! $user->hasRole('initiator') || $catalog->status !== 'active') {
            return false;
        }
        $groups = $catalog->initiator_groups;

        return empty($groups) || array_intersect($groups, $user->groups ?? []) !== [];
    }

    /** Dono do "Testar rascunho" desta solicitação (age em qualquer etapa dela; ninguém mais a vê). */
    public static function isTester(User $user, string $instanceId): bool
    {
        return DraftTest::where('process_instance_id', $instanceId)->where('user_id', $user->id)->exists();
    }

    public static function canWork(User $user, TaskProjection $task): bool
    {
        if (ProcessInstance::whereKey($task->process_instance_id)->where('is_test', true)->exists()) {
            return in_array($task->status, [TaskProjection::OPEN, TaskProjection::CLAIMED], true) && self::isTester($user, $task->process_instance_id);
        }
        if (! $user->hasRole('task_worker') || ! in_array($task->status, [TaskProjection::OPEN, TaskProjection::CLAIMED], true)) {
            return false;
        }
        if ($task->assignee_id !== null) {
            return $task->assignee_id === $user->id;
        }

        return $user->inGroup($task->candidate_group);
    }

    public static function canClaim(User $user, TaskProjection $task): bool
    {
        return $user->hasRole('task_worker') && $task->status === TaskProjection::OPEN && $task->assignee_id === null && $user->inGroup($task->candidate_group);
    }

    public static function seesAll(User $user): bool
    {
        return $user->hasRole('admin', 'auditor', 'process_admin');
    }

    public static function canViewInstance(User $user, ProcessInstance $instance): bool
    {
        // solicitação do "Testar rascunho": só quem testa (nunca aparece em listas, relatórios nem para admin)
        if ($instance->is_test) {
            return self::isTester($user, $instance->id);
        }
        if (self::seesAll($user) || $instance->requester_id === $user->id) {
            return true;
        }

        return self::visibleInstances($user)->whereKey($instance->id)->exists();
    }

    public static function canCancel(User $user, ProcessInstance $instance): bool
    {
        return self::cancelBlock($user, $instance) === null;
    }

    /**
     * Por que o usuário não cancela a solicitação (N01), ou null se pode: closed, cancelling e test respondem 409;
     * stage_completed, requester_disabled e forbidden respondem 403. Quem a vê é conferido antes (404).
     */
    public static function cancelBlock(User $user, ProcessInstance $instance): ?string
    {
        if ($instance->is_test) {
            return 'test'; // o "parar teste" encerra
        }
        if (in_array($instance->status, [ProcessInstance::COMPLETED, ProcessInstance::CANCELLED], true)) {
            return 'closed';
        }
        if ($instance->cancel_requested_at !== null) {
            return 'cancelling';
        }
        if (Permissions::allows($user, Permissions::PROCESSES_MANAGE)) {
            return null;
        }
        if ($instance->requester_id !== $user->id) {
            return 'forbidden';
        }
        if (! $instance->catalog->requester_can_cancel) {
            return 'requester_disabled';
        }
        // a abertura é a primeira submissão; outra etapa concluída (ou em conclusão) já tirou a solicitação das mãos do solicitante
        $opening = FormSubmission::where('process_instance_id', $instance->id)->orderBy('created_at')->value('stage_version_id');
        $advanced = TaskProjection::where('process_instance_id', $instance->id)
            ->whereIn('status', [TaskProjection::COMPLETED, TaskProjection::COMPLETING])
            ->when($opening, fn ($q) => $q->where('stage_version_id', '!=', $opening))->exists();

        return $advanced ? 'stage_completed' : null;
    }

    /** @return Builder<ProcessInstance> */
    public static function visibleInstances(User $user): Builder
    {
        $query = ProcessInstance::query()->real();
        if (self::seesAll($user)) {
            return $query;
        }
        $groups = $user->groups ?: ['__none__'];

        return $query->where(function (Builder $q) use ($user, $groups) {
            $q->where('requester_id', $user->id)
                ->orWhereIn('id', TaskProjection::select('process_instance_id')->where(fn ($t) => $t
                    ->whereIn('candidate_group', $groups)
                    ->orWhere('assignee_id', $user->id)
                    ->orWhere('completed_by', $user->id)))
                ->orWhereIn('id', FormSubmission::select('process_instance_id')->where('author_id', $user->id));
        });
    }
}
