<?php

namespace App\Flow;

use App\Models\AuditEvent;
use App\Models\BpmGroup;
use App\Models\DraftTest;
use App\Models\NotificationMessage;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion;
use App\Models\TaskProjection;
use App\Models\User;
use App\Runtime\RuntimePresenter;

/** Resposta do "Testar rascunho": resumo (lista) e detalhe (etapas abertas, concluídas e linha do tempo). */
final class DraftTestPresenter
{
    /** @return array<string,mixed> */
    public static function summary(DraftTest $t, ?string $currentHash = null, ?ProcessInstance $instance = null): array
    {
        $instance ??= $t->process_instance_id ? ProcessInstance::find($t->process_instance_id) : null;
        $number = $instance?->number;

        return [
            'id' => $t->id,
            'number' => $number,
            'displayNumber' => self::display($number),
            'status' => $t->status,
            'createdBy' => ['id' => $t->user_id, 'name' => $t->user?->name],
            'createdAt' => $t->created_at?->toIso8601String(),
            'startedAt' => $t->started_at?->toIso8601String(),
            'endedAt' => $t->ended_at?->toIso8601String(),
            'draftVersion' => (int) $t->draftVersion->version,
            'draftHash' => $t->draft_hash,
            'draftChangedSince' => $currentHash !== null && $currentHash !== $t->draft_hash,
            'reusedDeployment' => $t->reused_deployment,
            'expiresAt' => $t->expires_at->toIso8601String(),
        ];
    }

    /**
     * Resumo para "Testar de novo": etapas percorridas e as que ficaram de fora (tarefas e fins; decisões e integrações
     * não têm projeção própria, então não entram), e quantos e-mails o teste gerou.
     *
     * @param  list<TaskProjection>  $tasks
     * @return array<string,mixed>|null
     */
    private static function coverage(DraftTest $t, ?ProcessInstance $instance, array $tasks): ?array
    {
        if (! $instance || ! ($snapshot = $t->snapshot)) {
            return null;
        }
        $graph = FlowGraph::load($snapshot);
        // a etapa de abertura é preenchida ao abrir, sem tarefa
        $visited = array_values(array_unique(array_filter([$graph->openingStage()?->stage_key, ...array_map(fn (TaskProjection $task) => $task->stage?->stage_key, $tasks), $instance->end_stage_key])));
        $notVisited = [];
        foreach ($graph->ordered() as $stage) {
            if (in_array($stage->stage_type, [ProcessStageVersion::USER_TASK, ProcessStageVersion::END], true) && ! in_array($stage->stage_key, $visited, true)) {
                $notVisited[] = ['stageKey' => $stage->stage_key, 'stageName' => $stage->name, 'type' => $stage->stage_type];
            }
        }

        return ['visited' => $visited, 'notVisited' => $notVisited, 'emails' => NotificationMessage::where('process_instance_id', $instance->id)->count()];
    }

    /** "CMP-T0003" → "T-0003": o número que a tela mostra (o completo fica só no campo number). */
    public static function display(?string $number): ?string
    {
        return $number && str_contains($number, '-T') ? 'T-'.substr($number, strrpos($number, '-T') + 2) : null;
    }

    /**
     * @param  array{pendingIntegrations?: list<array<string,mixed>>, waitingTimer?: array<string,mixed>|null}  $live  o que só o motor sabe agora
     * @return array<string,mixed>
     */
    public static function detail(DraftTest $t, ?string $currentHash = null, array $live = []): array
    {
        $instance = $t->process_instance_id ? ProcessInstance::find($t->process_instance_id) : null;
        $groups = BpmGroup::pluck('name', 'key')->all();
        $tasks = $instance ? TaskProjection::with('stage.form')->where('process_instance_id', $instance->id)->orderBy('created_at')->get() : collect();
        $users = User::whereIn('id', $tasks->pluck('assignee_id')->merge($tasks->pluck('completed_by'))->filter()->unique()->all())->pluck('name', 'id')->all();
        $would = fn (TaskProjection $task) => [
            'group' => $task->candidate_group ? ['key' => $task->candidate_group, 'name' => $groups[$task->candidate_group] ?? $task->candidate_group] : null,
            'users' => $task->assignee_id ? [['id' => $task->assignee_id, 'name' => $users[$task->assignee_id] ?? null]] : [],
        ];

        $startForm = null;
        if ($t->status === DraftTest::READY && ($snapshot = $t->snapshot) && ($opening = FlowGraph::load($snapshot)->openingStage())) {
            $startForm = ['stageKey' => $opening->stage_key, 'stageName' => $opening->name, 'schema' => $opening->form?->schema];
        }

        $timeline = [];
        if ($instance) {
            $timeline[] = ['at' => $instance->started_at->toIso8601String(), 'kind' => 'opened', 'summary' => 'Abriu a solicitação de teste '.self::display($instance->number).'.', 'stageKey' => null, 'ref' => $instance->id];
        }
        foreach ($tasks as $task) {
            $key = $task->stage?->stage_key;
            $timeline[] = ['at' => $task->created_at?->toIso8601String(), 'kind' => 'task_created', 'summary' => 'Chegou à etapa "'.$task->name.'".', 'stageKey' => $key, 'ref' => $task->id];
            if ($task->status === TaskProjection::COMPLETED) {
                $timeline[] = ['at' => $task->completed_at?->toIso8601String(), 'kind' => 'task_completed', 'summary' => 'Concluiu a etapa "'.$task->name.'" como testador.', 'stageKey' => $key, 'ref' => $task->id];
            }
        }
        if ($instance) {
            foreach (NotificationMessage::where('process_instance_id', $instance->id)->orderBy('created_at')->get() as $mail) {
                $original = (array) ($mail->test_original ?? []);
                $who = ($original['address'] ?? null) && ($original['state'] ?? null) !== NotificationMessage::SKIPPED
                    ? 'Na vida real iria para '.($original['label'] ?? $original['name'] ?? 'o responsável').'.'
                    : 'Na vida real não iria para ninguém.';
                $timeline[] = ['at' => $mail->created_at?->toIso8601String(), 'kind' => 'email',
                    'summary' => 'E-mail "'.$mail->subject.'" enviado só para você. '.$who, 'stageKey' => null, 'ref' => $mail->id];
            }
            // N13: a regra de decisão aplicada (versão publicada da regra, linha que casou)
            foreach (AuditEvent::where('process_instance_id', $instance->id)->where('action', 'decision_table.evaluated')->orderBy('occurred_at')->get() as $e) {
                $d = (array) $e->data;
                $timeline[] = ['at' => $e->occurred_at->toIso8601String(), 'kind' => 'decision_table.evaluated',
                    'summary' => 'Regra de decisão "'.($d['tableName'] ?? '').'" aplicada (v'.($d['version'] ?? '?').', '.(isset($d['rowNumber']) ? 'linha '.$d['rowNumber'] : 'linha padrão').'): '.($d['result'] ?? '').'. '.($d['summary'] ?? ''),
                    'stageKey' => $d['stageKey'] ?? null, 'ref' => $e->id];
            }
        }
        if ($instance?->ended_at && $instance->status === ProcessInstance::COMPLETED) {
            $timeline[] = ['at' => $instance->ended_at->toIso8601String(), 'kind' => 'ended', 'summary' => 'Chegou ao fim.', 'stageKey' => $instance->end_stage_key, 'ref' => null];
        }
        foreach ((array) $t->simulations as $s) {
            $stage = '"'.($s['stageName'] ?? $s['stageKey'] ?? '').'"';
            $summary = match ($s['kind'] ?? '') {
                'ax_resolved' => 'Respondeu a integração da etapa '.$stage.' com uma resposta simulada. O ERP não foi chamado.',
                'ax_failed' => 'Simulou falha na integração da etapa '.$stage.': '.($s['message'] ?? '').' Na vida real a solicitação ficaria parada nesta etapa até uma nova tentativa.',
                'timer_advanced' => 'Avançou o tempo da etapa '.$stage.'.',
                default => null,
            };
            if ($summary) {
                $timeline[] = ['at' => $s['at'] ?? null, 'kind' => $s['kind'], 'summary' => $summary, 'stageKey' => $s['stageKey'] ?? null, 'ref' => $s['jobId'] ?? null];
            }
        }
        if ($t->status === DraftTest::STOPPED) {
            $why = ['draft_published' => ': o rascunho foi publicado', 'draft_discarded' => ': o rascunho foi descartado', 'expired' => ': passou de '.(int) config('bpm.drafts.test_retention_days', 14).' dias'][$t->error['code'] ?? ''] ?? '';
            $timeline[] = ['at' => $t->ended_at?->toIso8601String(), 'kind' => 'stopped', 'summary' => 'Teste encerrado'.$why.'.', 'stageKey' => null, 'ref' => null];
        }
        usort($timeline, fn ($a, $b) => strcmp((string) $a['at'], (string) $b['at']));

        return [
            ...self::summary($t, $currentHash, $instance),
            'flow' => ['key' => $t->catalog?->key, 'name' => $t->catalog?->name],
            'result' => $instance?->result,
            'endStageKey' => $instance?->end_stage_key,
            'startForm' => $startForm,
            'currentTasks' => $tasks->filter(fn (TaskProjection $task) => in_array($task->status, [TaskProjection::OPEN, TaskProjection::CLAIMED], true))->map(fn (TaskProjection $task) => [
                'id' => $task->id, 'stageKey' => $task->stage?->stage_key, 'stageName' => $task->name, 'rowVersion' => $task->row_version,
                'schema' => $task->stage?->form?->schema, 'data' => $instance->data ?? (object) [], 'wouldAssignTo' => $would($task),
            ])->values()->all(),
            'completedStages' => $tasks->filter(fn (TaskProjection $task) => $task->status === TaskProjection::COMPLETED)->map(fn (TaskProjection $task) => [
                'taskId' => $task->id, 'stageKey' => $task->stage?->stage_key, 'stageName' => $task->name,
                'completedAt' => $task->completed_at?->toIso8601String(), 'actedAsTester' => true, 'wouldAssignTo' => $would($task),
            ])->values()->all(),
            'timeline' => $timeline,
            // o que foi preenchido em cada etapa, como na tarefa e na solicitação reais; só o dono vê o teste
            'history' => $instance && $t->user ? app(RuntimePresenter::class)->history($instance, $t->user) : [],
            'coverage' => self::coverage($t, $instance, $tasks->all()),
            'error' => $t->status === DraftTest::FAILED ? $t->error : null,
            'pendingIntegrations' => $live['pendingIntegrations'] ?? [],
            'failureTypes' => DraftTestService::FAILURE_TYPES,
            'waitingTimer' => $live['waitingTimer'] ?? null,
        ];
    }
}
