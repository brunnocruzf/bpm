<?php

namespace App\Approval;

use App\Models\ApprovalRound;
use App\Models\ApprovalVote;
use App\Models\AuditEvent;
use App\Models\ProcessInstance;
use App\Models\TaskProjection;
use App\Models\User;
use App\Runtime\StageVisibility;

/**
 * Apresentação das rodadas de aprovação múltipla (N11). O voto de cada pessoa fica oculto até a decisão:
 * antes dela só quem votou vê o próprio voto; os demais veem apenas quem já respondeu.
 */
final class ApprovalPresenter
{
    /** Resumo da tarefa de um aprovador, para a caixa de tarefas. @return array<string,mixed>|null */
    public static function brief(TaskProjection $t): ?array
    {
        if (! $t->approval_round_id) {
            return null;
        }
        $round = ApprovalRound::find($t->approval_round_id);

        return $round ? [
            'roundId' => $round->id, 'position' => (int) $t->approval_position, 'total' => $round->total,
            'label' => 'Aprovação '.(int) $t->approval_position.' de '.$round->total,
        ] : null;
    }

    /** A tarefa do aprovador: posição, a regra e quem já respondeu. @return array<string,mixed>|null */
    public static function task(TaskProjection $t, User $viewer): ?array
    {
        $round = $t->approval_round_id ? ApprovalRound::find($t->approval_round_id) : null;
        if (! $round) {
            return null;
        }
        $voters = self::voters($round, $viewer);
        $roster = $round->show_who || $round->isDecided() ? array_map(fn (array $v) => [
            'userId' => $v['userId'], 'name' => $v['name'], 'status' => $v['status'], 'respondedAt' => $v['respondedAt'], 'isYou' => $v['userId'] === $viewer->id,
        ], $voters) : null;

        return [
            'roundId' => $round->id, 'position' => (int) $t->approval_position, 'total' => $round->total,
            'label' => 'Aprovação '.(int) $t->approval_position.' de '.$round->total,
            'mode' => $round->mode, 'ruleLabel' => MultiApproval::ruleLabel($round->rule, $round->total),
            'ruleText' => 'Esta etapa tem '.$round->total.($round->total === 1 ? ' aprovador. ' : ' aprovadores. ').MultiApproval::ruleText($round->rule, $round->total, ! empty($round->rule['rejectEndsNow'])),
            'showWho' => $round->show_who, 'decided' => $round->isDecided(), 'decisionField' => $round->decision_field,
            'answered' => $round->approvals + $round->rejections,
            'roster' => $roster,
            'note' => $round->isDecided() ? null : 'O voto de cada pessoa só aparece depois da decisão.',
        ];
    }

    /**
     * Painel de votos da solicitação: uma entrada por rodada aberta ou decidida.
     *
     * @return list<array<string,mixed>>
     */
    public static function panel(ProcessInstance $i, User $viewer, ?array $hiddenKeys = null): array
    {
        $hiddenKeys ??= StageVisibility::hiddenKeys($viewer, $i); // ADR-0029
        $out = [];
        foreach (ApprovalRound::where('process_instance_id', $i->id)->whereIn('status', [ApprovalRound::OPEN, ApprovalRound::DECIDED])->orderBy('created_at')->get() as $round) {
            if (in_array($round->stage_key, $hiddenKeys, true)) {
                continue;
            }
            $isApprover = in_array($viewer->id, (array) $round->approvers, true) || TaskProjection::where('approval_round_id', $round->id)->where('assignee_id', $viewer->id)->exists();
            $decided = $round->isDecided();
            $hideRoster = ! $decided && ! $round->show_who && $isApprover;
            $voters = self::voters($round, $viewer);
            $out[] = [
                'id' => $round->id, 'stageKey' => $round->stage_key, 'stageName' => $round->stage_name, 'status' => $round->status,
                'mode' => $round->mode, 'rule' => $round->rule, 'ruleLabel' => MultiApproval::ruleLabel($round->rule, $round->total),
                'total' => $round->total, 'answered' => $round->approvals + $round->rejections, 'decided' => $decided,
                'result' => $round->result,
                'approvals' => $decided ? $round->approvals : null, 'rejections' => $decided ? $round->rejections : null,
                'summary' => $decided ? ($round->result === MultiApproval::RESULT_APPROVED ? 'Aprovado por '.$round->approvals.' de '.$round->total : 'Reprovado por '.$round->rejections.' de '.$round->total) : null,
                'decidedAt' => $round->decided_at?->toIso8601String(),
                'voters' => $hideRoster ? null : $voters,
            ];
        }

        return $out;
    }

    /**
     * Quem responde: uma linha por aprovador, na ordem. O voto só aparece depois da decisão (ou para o próprio autor).
     *
     * @return list<array<string,mixed>>
     */
    private static function voters(ApprovalRound $round, User $viewer): array
    {
        $tasks = TaskProjection::where('approval_round_id', $round->id)->orderBy('approval_position')->get();
        $names = User::whereIn('id', $tasks->pluck('assignee_id')->filter()->all())->pluck('name', 'id');
        $votes = ApprovalVote::where('approval_round_id', $round->id)->get()->keyBy('task_projection_id');
        $cancelled = $tasks->where('status', TaskProjection::CANCELLED)->isNotEmpty();
        $out = [];
        foreach ($tasks as $task) {
            $vote = $votes[$task->id] ?? null;
            $mine = $vote && $vote->user_id === $viewer->id;
            $show = $vote && ($round->isDecided() || $mine);
            $out[] = [
                'position' => (int) $task->approval_position,
                'userId' => $vote->user_id ?? $task->assignee_id,
                'name' => $vote->user_name ?? ($names[$task->assignee_id] ?? null) ?? 'Grupo '.$task->candidate_group,
                'status' => $vote ? 'responded' : ($task->status === TaskProjection::CANCELLED ? 'cancelled' : 'pending'),
                'respondedAt' => $vote?->voted_at->toIso8601String(),
                'vote' => $show ? $vote->vote : null,
                'justification' => $show ? $vote->justification : null,
                'cancelReason' => $task->status === TaskProjection::CANCELLED && ! $vote ? ApprovalRounds::CANCEL_REASON : null,
                'taskId' => $mine || $task->assignee_id === $viewer->id ? $task->id : null,
            ];
        }
        // aprovadores cuja tarefa o motor ainda não criou (modo sequencial)
        foreach (array_slice((array) $round->approvers, $tasks->count()) as $k => $userId) {
            $out[] = [
                'position' => $tasks->count() + $k + 1, 'userId' => $userId, 'name' => User::whereKey($userId)->value('name') ?? 'Aprovador',
                'status' => $round->isDecided() || $cancelled ? 'cancelled' : 'pending', 'respondedAt' => null, 'vote' => null, 'justification' => null,
                'cancelReason' => $round->isDecided() ? ApprovalRounds::CANCEL_REASON : null, 'taskId' => null,
            ];
        }

        return $out;
    }

    /** Tarefas cujas respostas o usuário ainda não pode ver no histórico (voto de rodada em aberto de outra pessoa). @return list<string> */
    public static function hiddenSubmissionTasks(ProcessInstance $i, User $viewer): array
    {
        $open = ApprovalRound::where('process_instance_id', $i->id)->where('status', '!=', ApprovalRound::DECIDED)->pluck('id');
        if ($open->isEmpty()) {
            return [];
        }

        return TaskProjection::whereIn('approval_round_id', $open)->where(fn ($q) => $q->whereNull('completed_by')->orWhere('completed_by', '!=', $viewer->id))->pluck('id')->all();
    }

    /**
     * Eventos da linha do tempo da rodada (votos sem o sentido do voto até a decisão) e os ids das tarefas que eles substituem.
     *
     * @return array{events:list<array<string,mixed>>,taskIds:list<string>}
     */
    public static function timeline(ProcessInstance $i, ?User $viewer, ?array $hiddenKeys = null): array
    {
        $hiddenKeys ??= $viewer ? StageVisibility::hiddenKeys($viewer, $i) : []; // ADR-0029
        $rounds = ApprovalRound::where('process_instance_id', $i->id)->whereIn('status', [ApprovalRound::OPEN, ApprovalRound::DECIDED])->get()
            ->reject(fn (ApprovalRound $round) => in_array($round->stage_key, $hiddenKeys, true));
        $events = [];
        $taskIds = [];
        foreach ($rounds as $round) {
            $tasks = TaskProjection::where('approval_round_id', $round->id)->get();
            $taskIds = [...$taskIds, ...$tasks->pluck('id')->all()];
            $first = $tasks->min(fn (TaskProjection $t) => ($t->engine_created_at ?? $t->created_at)?->toIso8601String()) ?? $round->created_at->toIso8601String();
            $events[] = [
                'at' => $first, 'type' => 'approval.started', 'title' => 'Etapa "'.$round->stage_name.'" disponível para '.$round->total.($round->total === 1 ? ' aprovador' : ' aprovadores'),
                'detail' => 'regra: '.MultiApproval::ruleLabel($round->rule, $round->total).($round->mode === 'sequential' ? ' · um depois do outro' : ''), 'roundId' => $round->id,
            ];
            foreach (ApprovalVote::where('approval_round_id', $round->id)->orderBy('voted_at')->get() as $vote) {
                $show = $round->isDecided() || ($viewer && $vote->user_id === $viewer->id);
                $verb = $vote->vote === ApprovalVote::APPROVE ? 'aprovou' : 'reprovou';
                $events[] = [
                    'at' => $vote->voted_at->toIso8601String(), 'type' => 'approval.voted',
                    'title' => $show ? $vote->user_name.' '.$verb : $vote->user_name.' respondeu',
                    'detail' => $show && $vote->justification ? '«'.$vote->justification.'»' : '', 'roundId' => $round->id,
                ];
            }
            if ($round->isDecided()) {
                $events[] = [
                    'at' => $round->decided_at?->toIso8601String() ?? $round->created_at->toIso8601String(), 'type' => 'approval.decided',
                    'title' => 'Etapa "'.$round->stage_name.'" concluída: '.$round->result.' ('.($round->result === MultiApproval::RESULT_APPROVED ? $round->approvals : $round->rejections).' de '.$round->total.')',
                    'detail' => 'regra: '.MultiApproval::ruleLabel($round->rule, $round->total), 'roundId' => $round->id,
                ];
            }
        }
        if ($taskIds !== []) {
            $cancelled = AuditEvent::where('process_instance_id', $i->id)->where('action', 'approval.vote_cancelled')->orderBy('occurred_at')->get();
            $hiddenTaskIds = StageVisibility::hiddenTaskIds($i, $hiddenKeys);
            foreach ($cancelled as $e) {
                if (StageVisibility::eventHidden($e, $hiddenKeys, $hiddenTaskIds)) {
                    continue;
                }
                $events[] = [
                    'at' => $e->occurred_at->toIso8601String(), 'type' => 'approval.vote_cancelled',
                    'title' => 'Tarefa de '.($e->data['userName'] ?? 'um aprovador').' cancelada', 'detail' => 'motivo: '.($e->data['reason'] ?? ApprovalRounds::CANCEL_REASON),
                ];
            }
        }

        return ['events' => $events, 'taskIds' => $taskIds];
    }
}
