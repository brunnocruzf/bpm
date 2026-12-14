<?php

namespace App\Approval;

use App\Forms\ProcessedSubmission;
use App\Models\ApprovalRound;
use App\Models\ApprovalVote;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion;
use App\Models\TaskProjection;
use App\Models\User;
use App\Notifications\Notifier;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Support\Str;

/**
 * Rodadas de aprovação múltipla (N11).
 *
 * O motor repete a etapa por aprovador (multi-instância). Os aprovadores e o total são definidos quando os dados
 * seguem ao motor (variáveis aprovacao_<etapa>_n e _decidida); a rodada vira "open" quando o motor cria a primeira
 * tarefa. A regra é avaliada pelo Laravel a cada voto e o resultado volta ao motor como variável: _decidida encerra
 * as tarefas que sobraram.
 */
class ApprovalRounds
{
    public const CANCEL_REASON = 'decisão já tomada';

    /** @return list<ProcessStageVersion> */
    private function stagesOf(ProcessInstance $instance): array
    {
        return ProcessStageVersion::where('definition_version_id', $instance->definition_version_id)->where('stage_type', ProcessStageVersion::USER_TASK)->get()
            ->filter(fn (ProcessStageVersion $s) => MultiApproval::of($s) !== null)->values()->all();
    }

    /**
     * Variáveis do motor das etapas de aprovação múltipla: o número de aprovadores e "ainda não decidida".
     * Etapas com rodada em andamento não são tocadas.
     *
     * @return array<string,int|bool>
     */
    public function variablesFor(ProcessInstance $instance): array
    {
        $vars = [];
        foreach ($this->stagesOf($instance) as $stage) {
            $cfg = MultiApproval::of($stage);
            $latest = ApprovalRound::where('process_instance_id', $instance->id)->where('stage_version_id', $stage->id)->latest('created_at')->first();
            if ($latest && $latest->status === ApprovalRound::OPEN) {
                continue;
            }
            $approvers = $this->resolve($cfg, $instance);
            $choice = MultiApproval::decisionChoice($stage, $cfg['decisionField']);
            $attrs = [
                'stage_name' => $stage->name, 'mode' => $cfg['mode'], 'rule' => $cfg['rule'] + ['rejectEndsNow' => $cfg['rejectEndsNow']], 'show_who' => $cfg['showWho'],
                'decision_field' => $choice['field'] ?? (string) $cfg['decisionField'], 'approvers' => $approvers, 'total' => max(1, count($approvers)),
            ];
            if ($latest && $latest->status === ApprovalRound::PENDING) {
                $latest->update($attrs);
            } else {
                ApprovalRound::create($attrs + [
                    'process_instance_id' => $instance->id, 'stage_version_id' => $stage->id, 'stage_key' => $stage->stage_key,
                    'status' => ApprovalRound::PENDING, 'created_at' => now('UTC'),
                ]);
            }
            $vars[MultiApproval::variable($stage->stage_key, 'n')] = max(1, count($approvers));
            $vars[MultiApproval::variable($stage->stage_key, 'decidida')] = false;
        }

        return $vars;
    }

    /**
     * O motor criou uma tarefa da etapa: abre a rodada e diz quem a recebe.
     *
     * @return array{round:ApprovalRound,assigneeId:?string,position:int}|null null quando a etapa não é aprovação múltipla
     */
    public function activate(ProcessStageVersion $stage, ProcessInstance $instance): ?array
    {
        $cfg = MultiApproval::of($stage);
        if ($cfg === null) {
            return null;
        }
        $round = ApprovalRound::where('process_instance_id', $instance->id)->where('stage_version_id', $stage->id)->whereIn('status', [ApprovalRound::PENDING, ApprovalRound::OPEN])->latest('created_at')->first();
        if ($round === null) {
            // o motor chegou à etapa sem passar pelo envio de dados (ex.: retorno): define os aprovadores agora
            $this->variablesFor($instance);
            $round = ApprovalRound::where('process_instance_id', $instance->id)->where('stage_version_id', $stage->id)->latest('created_at')->firstOrFail();
        }
        $position = TaskProjection::where('approval_round_id', $round->id)->count();
        if ($round->status === ApprovalRound::PENDING) {
            $round->update(['status' => ApprovalRound::OPEN]);
        }

        return ['round' => $round, 'assigneeId' => $round->approvers[$position] ?? null, 'position' => $position + 1];
    }

    /**
     * Registra o voto da tarefa concluída e avalia a regra. Chamado na transação da conclusão.
     *
     * @return array<string,mixed> variáveis para o motor
     */
    public function vote(TaskProjection $task, ProcessedSubmission $processed, User $user, ProcessInstance $instance): array
    {
        $round = ApprovalRound::whereKey($task->approval_round_id)->lockForUpdate()->firstOrFail();
        if ($round->isDecided()) {
            throw ApiProblem::conflict('A decisão desta aprovação já foi tomada. A sua tarefa foi cancelada.', 'approval_decided');
        }
        $stage = $task->stage()->with('form')->firstOrFail();
        $cfg = MultiApproval::of($stage) ?? throw ApiProblem::conflict('Etapa sem aprovação múltipla.', 'approval_config');
        $choice = MultiApproval::decisionChoice($stage, $cfg['decisionField']) ?? throw ApiProblem::conflict('O formulário da etapa não tem o campo de decisão com as opções Aprovar e Reprovar.', 'approval_decision_field');
        $answer = (string) ($processed->data[$choice['field']] ?? '');
        $vote = match ($answer) {
            $choice['approve'] => ApprovalVote::APPROVE,
            $choice['reject'] => ApprovalVote::REJECT,
            default => throw ApiProblem::validation([$choice['field'] => ['Escolha Aprovar ou Reprovar.']]),
        };

        ApprovalVote::create([
            'approval_round_id' => $round->id, 'task_projection_id' => $task->id, 'position' => (int) $task->approval_position,
            'user_id' => $user->id, 'user_name' => $user->name, 'vote' => $vote,
            'justification' => MultiApproval::justification((array) $stage->form->schema, $processed->data, $choice['field']), 'voted_at' => now('UTC'),
        ]);
        $approvals = $round->approvals + ($vote === ApprovalVote::APPROVE ? 1 : 0);
        $rejections = $round->rejections + ($vote === ApprovalVote::REJECT ? 1 : 0);
        $outcome = MultiApproval::outcome($round->rule, $round->total, $approvals, $rejections);
        $round->update(['approvals' => $approvals, 'rejections' => $rejections]);
        AuditLogger::record('approval.voted', 'approval_round', $round->id, [
            'stageKey' => $round->stage_key, 'stageName' => $round->stage_name, 'position' => (int) $task->approval_position, 'total' => $round->total,
        ], $instance->id, $user, context: ['stage_key' => $round->stage_key, 'task_id' => $task->id, 'object_name' => $round->stage_name]);

        $vars = [MultiApproval::variable($round->stage_key, 'decidida') => $outcome !== null];
        if ($outcome !== null) {
            $round->update(['status' => ApprovalRound::DECIDED, 'result' => $outcome, 'decided_at' => now('UTC')]);
            AuditLogger::record('approval.decided', 'approval_round', $round->id, [
                'stageKey' => $round->stage_key, 'stageName' => $round->stage_name, 'result' => $outcome, 'approvals' => $approvals, 'rejections' => $rejections, 'total' => $round->total,
                'rule' => MultiApproval::ruleLabel($round->rule, $round->total),
            ], $instance->id, $user, context: ['stage_key' => $round->stage_key, 'object_name' => $round->stage_name]);
            $vars += [
                MultiApproval::variable($round->stage_key, 'resultado') => $outcome,
                MultiApproval::variable($round->stage_key, 'aprovacoes') => $approvals,
                MultiApproval::variable($round->stage_key, 'reprovacoes') => $rejections,
            ];
            $this->cancelRemaining($round, $task, $instance);
            $this->notifyDecided($round, $instance, $user);
        }

        return $vars;
    }

    /** As tarefas que sobraram saem da caixa de quem não respondeu: "decisão já tomada". */
    private function cancelRemaining(ApprovalRound $round, TaskProjection $except, ProcessInstance $instance): void
    {
        foreach (TaskProjection::where('approval_round_id', $round->id)->where('id', '!=', $except->id)->whereIn('status', [TaskProjection::OPEN, TaskProjection::CLAIMED])->get() as $other) {
            $other->update(['status' => TaskProjection::CANCELLED, 'row_version' => $other->row_version + 1]);
            AuditLogger::record('approval.vote_cancelled', 'task_projection', $other->id, [
                'reason' => self::CANCEL_REASON, 'stageName' => $round->stage_name, 'userId' => $other->assignee_id, 'userName' => $other->assignee?->name,
            ], $instance->id, context: ['stage_key' => $round->stage_key, 'object_name' => $other->name]);
            $this->notifyCancelled($round, $other);
        }
    }

    /**
     * Aprovação decidida: o solicitante recebe e-mail e sino com o resultado agregado ("Aprovado por 2 de 3"), sem o voto de ninguém.
     */
    private function notifyDecided(ApprovalRound $round, ProcessInstance $instance, User $actor): void
    {
        if ($instance->requester_id === $actor->id) {
            return; // quem fez a ação não é avisado do que fez
        }
        $instance->loadMissing('catalog');
        $approved = $round->result === MultiApproval::RESULT_APPROVED;
        $summary = $approved ? 'Aprovada por '.$round->approvals.' de '.$round->total : 'Reprovada por '.$round->rejections.' de '.$round->total;
        $title = 'Aprovação concluída: '.$round->stage_name.($approved ? ' (aprovada)' : ' (reprovada)');
        app(Notifier::class)->notifyUsers([$instance->requester_id], 'approval_decided', $title, $instance->id, null, 'approval.decided:'.$round->id, stageKey: $round->stage_key, mail: [
            'event' => 'approval.decided', 'subject' => $title.' · '.$instance->number,
            'body' => 'A etapa «'.$round->stage_name.'» da solicitação '.$instance->number.' ('.($instance->catalog->name ?? '').') foi decidida. '.$summary.'. Acompanhe (login necessário): '.app(Notifier::class)->link('/instances/'.$instance->id),
        ]);
    }

    /** A tarefa de quem não respondeu saiu da caixa: "decisão já tomada" (só sino). */
    private function notifyCancelled(ApprovalRound $round, TaskProjection $task): void
    {
        app(Notifier::class)->notifyUsers([$task->assignee_id], 'approval_cancelled', 'Decisão já tomada: '.$round->stage_name.' — sua resposta não é mais necessária', $task->process_instance_id, null, 'approval.cancelled:'.$task->id);
    }

    /** Tarefa da rodada que o motor removeu depois da decisão: registra o cancelamento com o motivo. */
    public function engineCancelled(TaskProjection $task): bool
    {
        $round = $task->approval_round_id ? ApprovalRound::find($task->approval_round_id) : null;
        if (! $round || ! $round->isDecided()) {
            return false;
        }
        $task->update(['status' => TaskProjection::CANCELLED, 'completed_at' => now(), 'row_version' => $task->row_version + 1]);
        AuditLogger::record('approval.vote_cancelled', 'task_projection', $task->id, [
            'reason' => self::CANCEL_REASON, 'stageName' => $round->stage_name, 'userId' => $task->assignee_id, 'userName' => $task->assignee?->name,
        ], $task->process_instance_id, context: ['stage_key' => $round->stage_key, 'object_name' => $task->name]);
        $this->notifyCancelled($round, $task);

        return true;
    }

    /**
     * Aprovadores da etapa, em ordem: pessoas ativas que podem executar tarefas.
     *
     * @param  array<string,mixed>  $cfg
     * @return list<string>
     */
    public function resolve(array $cfg, ProcessInstance $instance): array
    {
        $src = (array) $cfg['approvers'];
        $ids = match ($src['source']) {
            'list' => (array) ($src['users'] ?? []),
            'group' => ($group = $src['group'] ?? null) ? User::whereJsonContains('groups', $group)->orderBy('name')->pluck('id')->all() : [],
            default => $this->fromField((string) ($src['field'] ?? ''), (array) ($instance->data ?? [])),
        };
        $out = [];
        foreach ($ids as $id) {
            $id = strtolower((string) $id);
            if (in_array($id, $out, true) || ! Str::isUuid($id)) {
                continue;
            }
            $user = User::find($id);
            if ($user && $user->is_active !== false && $user->account_enabled !== false && $user->hasRole('task_worker')) {
                $out[] = $id;
            }
        }

        return array_slice($out, 0, MultiApproval::MAX_APPROVERS);
    }

    /** @return list<string> */
    private function fromField(string $field, array $data): array
    {
        $value = $data[$field] ?? null;

        return array_values(array_filter(is_array($value) ? $value : [$value], fn ($v) => is_string($v)));
    }
}
