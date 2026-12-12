<?php

namespace App\Runtime;

use App\Authorization\Permissions;
use App\Flow\RequesterSeparation;
use App\Models\BpmGroup;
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
        if ($catalog->isTourExample()) {
            // o dono abre a solicitação do próprio exemplo sem o perfil de iniciador (a administradora da demonstração faz o tour completo)
            return $catalog->tour_owner_id === $user->id && $catalog->status === 'active';
        }
        if (! $user->hasRole('initiator') || $catalog->status !== 'active') {
            return false;
        }
        $groups = $catalog->initiator_groups;

        return empty($groups) || array_intersect($groups, $user->groups ?? []) !== [];
    }

    /** Dono do "Testar rascunho" desta solicitação (age em qualquer etapa dela; ninguém mais a vê). */
    public static function isTester(User $user, string $instanceId): bool
    {
        // o dono do exemplo do tour conta como testador das solicitações dele (ADR-0031)
        return DraftTest::where('process_instance_id', $instanceId)->where('user_id', $user->id)->exists()
            || ProcessInstance::whereKey($instanceId)->ownTour($user)->exists();
    }

    public static function canWork(User $user, TaskProjection $task): bool
    {
        if (ProcessInstance::whereKey($task->process_instance_id)->where('is_test', true)->exists()) {
            return in_array($task->status, [TaskProjection::OPEN, TaskProjection::CLAIMED], true) && self::isTester($user, $task->process_instance_id);
        }
        if (! $user->hasRole('task_worker') || ! in_array($task->status, [TaskProjection::OPEN, TaskProjection::CLAIMED], true)) {
            return false;
        }
        if (self::requesterBlock($user, $task) !== null) {
            return false;
        }
        if ($task->assignee_id !== null) {
            return $task->assignee_id === $user->id;
        }

        return $user->inGroup($task->candidate_group);
    }

    /**
     * Por que o usuário não pode trabalhar na tarefa (null = pode). O motivo real pode ser o papel, e não o grupo: quem está
     * no grupo mas não tem Bpm.TaskWorker não pode assumir nem responder, e a mensagem diz isso. Só fala da própria conta
     * e do grupo da tarefa.
     *
     * @return array{code:string,message:string}|null
     */
    public static function workBlock(User $user, TaskProjection $task): ?array
    {
        if (self::canWork($user, $task)) {
            return null;
        }

        return self::block($user, $task, false);
    }

    /**
     * Por que o usuário não pode assumir a tarefa (null = pode, ou já é dele). Mesmos códigos de workBlock.
     *
     * @return array{code:string,message:string}|null
     */
    public static function claimBlock(User $user, TaskProjection $task): ?array
    {
        if (self::canClaim($user, $task) || ($task->status === TaskProjection::CLAIMED && $task->assignee_id === $user->id)) {
            return null;
        }

        return self::block($user, $task, true);
    }

    /** @return array{code:string,message:string} */
    private static function block(User $user, TaskProjection $task, bool $claiming): array
    {
        $group = $task->candidate_group ? (BpmGroup::where('key', $task->candidate_group)->value('name') ?? $task->candidate_group) : null;
        $hasRole = $user->hasRole('task_worker');
        $roleMessage = fn (bool $inGroup) => $inGroup && $group
            ? "Sua conta está no grupo $group, mas não tem o papel de executor de tarefas (Bpm.TaskWorker). Peça a um administrador."
            : 'Sua conta não tem o papel de executor de tarefas (Bpm.TaskWorker). Peça a um administrador.';

        if (ProcessInstance::whereKey($task->process_instance_id)->where('is_test', true)->exists()) {
            return ['code' => 'not_tester', 'message' => 'Esta solicitação é um teste de rascunho: só quem a testa pode agir nela.'];
        }
        if (! in_array($task->status, [TaskProjection::OPEN, TaskProjection::CLAIMED], true)) {
            return ['code' => 'task_closed', 'message' => 'Esta tarefa já foi concluída ou cancelada.'];
        }
        if ($blocked = self::requesterBlock($user, $task)) {
            return $blocked;
        }
        if ($task->assignee_id !== null && $task->assignee_id !== $user->id) {
            $name = User::whereKey($task->assignee_id)->value('name');

            return ['code' => 'assigned_to_other', 'message' => $name ? "Esta tarefa está com $name." : 'Esta tarefa está com outra pessoa.'];
        }
        if ($task->assignee_id === $user->id) { // é dele, e só falta o papel
            return ['code' => 'missing_role', 'message' => $roleMessage(false)];
        }
        if (! $user->inGroup($task->candidate_group)) {
            return ['code' => 'not_in_group', 'message' => $group ? "Esta tarefa é do grupo $group, e a sua conta não pertence a ele." : 'Esta tarefa é de um grupo ao qual a sua conta não pertence.'];
        }

        return ['code' => 'missing_role', 'message' => $roleMessage(true)];
    }

    /**
     * Por que a pessoa de destino não pode receber a tarefa (reatribuir ou passar a um colega); null = pode.
     *
     * @return array{code:string,message:string}|null
     */
    public static function targetBlock(?User $target, TaskProjection $task): ?array
    {
        $group = $task->candidate_group ? (BpmGroup::where('key', $task->candidate_group)->value('name') ?? $task->candidate_group) : null;
        if (! $target || $target->is_active === false) {
            return ['code' => 'target_inactive', 'message' => 'A pessoa escolhida não existe ou está inativa.'];
        }
        if ($task->candidate_group !== null && ! $target->inGroup($task->candidate_group)) {
            return ['code' => 'target_not_in_group', 'message' => "{$target->name} não pertence ao grupo $group, que é o responsável por esta tarefa."];
        }
        if ($task->instance?->requester_id === $target->id && RequesterSeparation::of($task->stage) !== null && ! $task->instance->is_test) {
            return ['code' => 'target_is_requester', 'message' => "{$target->name} abriu esta solicitação e não pode executar a etapa {$task->name}."];
        }
        if (! $target->hasRole('task_worker')) {
            return ['code' => 'target_missing_role', 'message' => $group
                ? "{$target->name} está no grupo $group, mas não tem o papel de executor de tarefas (Bpm.TaskWorker). Peça a um administrador."
                : "{$target->name} não tem o papel de executor de tarefas (Bpm.TaskWorker). Peça a um administrador."];
        }

        return null;
    }

    public static function canClaim(User $user, TaskProjection $task): bool
    {
        return $user->hasRole('task_worker') && $task->status === TaskProjection::OPEN && $task->assignee_id === null && $user->inGroup($task->candidate_group)
            && self::requesterBlock($user, $task) === null;
    }

    /**
     * Segregação de funções da etapa (config.separation): quem abriu a solicitação não assume nem conclui a tarefa.
     * Não vale no "Testar rascunho" (o testador conclui todas as etapas).
     *
     * @return array{code:string,message:string}|null
     */
    public static function requesterBlock(User $user, TaskProjection $task): ?array
    {
        $instance = $task->instance;
        if (! $instance || $instance->is_test || $instance->requester_id !== $user->id || RequesterSeparation::of($task->stage) === null) {
            return null;
        }

        return ['code' => 'requester_blocked', 'message' => "Você abriu esta solicitação e não pode executar a etapa \"{$task->name}\": ela precisa de outra pessoa."];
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
    public static function visibleInstances(User $user, bool $withOwnTour = false): Builder
    {
        // withOwnTour: só a lista Acompanhar do dono (ADR-0031); contadores, métricas, Desempenho e busca ficam só com solicitações reais
        $query = $withOwnTour ? ProcessInstance::query()->realOrOwnTour($user) : ProcessInstance::query()->real();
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
