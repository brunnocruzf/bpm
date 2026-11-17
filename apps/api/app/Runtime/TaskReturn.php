<?php

namespace App\Runtime;

use App\Engine\EngineCommandDispatcher;
use App\Models\AuditEvent;
use App\Models\BpmGroup;
use App\Models\EngineCommand;
use App\Models\FormSubmission;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion;
use App\Models\ProcessTransitionVersion;
use App\Models\TaskProjection;
use App\Models\User;
use App\Notifications\Notifier;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use App\Support\Correlation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * M09: quem executa uma etapa com "Permite devolver" (config.allowReturn) devolve a solicitação a uma etapa
 * humana já concluída, com motivo. O engine muda de atividade pelo comando MOVE (changeState) no outbox;
 * a etapa de destino reabre com as respostas anteriores e vai a quem a concluiu antes, se ainda ativo, senão
 * ao grupo. As submissões anteriores não mudam: a nova resposta é uma revisão.
 *
 * Destinos indisponíveis (a lista diz o motivo):
 * - parallel_open: há outro caminho paralelo em aberto na solicitação, ou a etapa atual está dentro de um;
 * - parallel_branch: a etapa de destino fica dentro de caminhos paralelos (o engine não reabre só um ramo);
 * - integration: uma integração entre o destino e a etapa atual já rodou (repetir repetiria o efeito externo).
 *
 * Retrabalho (N04): task.returned (origem, destino) e task.reopened (a tarefa reaberta) bastam para contar depois.
 */
class TaskReturn
{
    public const MIN_REASON = 10;

    public const MAX_REASON = 500;

    public const REASONS = [
        'parallel_open' => 'Não disponível: há caminhos paralelos em aberto nesta solicitação.',
        'parallel_branch' => 'Não disponível: a etapa fica dentro de caminhos paralelos.',
        'integration' => 'Não disponível: depois dela já houve uma integração com outro sistema, e repeti-la repetiria o efeito.',
        'multi_approval' => 'Não disponível: a etapa é uma aprovação por várias pessoas, que não pode ser reaberta.',
    ];

    public function __construct(private readonly EngineCommandDispatcher $dispatcher) {}

    public static function enabled(TaskProjection $task): bool
    {
        return $task->stage?->configValue('allowReturn') === true;
    }

    /** Mostra o botão: etapa com a opção, tarefa em aberto e quem pergunta pode executá-la. */
    public static function canReturn(User $user, TaskProjection $task): bool
    {
        // a tarefa de um aprovador faz parte de uma rodada de votos: não se devolve a solicitação por ela (N11)
        return $task->approval_round_id === null && in_array($task->status, [TaskProjection::OPEN, TaskProjection::CLAIMED], true) && self::enabled($task) && Access::canWork($user, $task);
    }

    /**
     * Etapas humanas já concluídas nesta solicitação (a conclusão mais recente de cada uma), da mais recente para a mais antiga.
     *
     * @return list<array<string,mixed>>
     */
    public function targets(TaskProjection $origin, ?User $viewer = null): array
    {
        $instance = $origin->instance;
        $hidden = $viewer ? StageVisibility::hiddenKeys($viewer, $instance) : []; // ADR-0029: não se devolve a uma etapa que o usuário não vê
        $stages = ProcessStageVersion::where('definition_version_id', $instance->definition_version_id)->get()->keyBy('id');
        $transitions = ProcessTransitionVersion::where('definition_version_id', $instance->definition_version_id)->get();
        $originStage = $stages[$origin->stage_version_id] ?? null;
        if (! $originStage) {
            return [];
        }
        $inside = $this->parallelRegions($stages, $transitions);
        $parallelOpen = isset($inside[$originStage->id]) || TaskProjection::where('process_instance_id', $instance->id)
            ->whereIn('status', TaskProjection::ACTIVE)->where('id', '!=', $origin->id)->exists();
        $ran = $this->integrationsRan($instance);
        $reachesOrigin = $this->walk($originStage->id, $transitions, backwards: true);

        $done = TaskProjection::with('completedByUser')->where('process_instance_id', $instance->id)
            ->where('status', TaskProjection::COMPLETED)->where('stage_key', '!=', $origin->stage_key)
            ->orderByDesc('completed_at')->get()->unique('stage_key');

        $openingStage = FormSubmission::where('process_instance_id', $instance->id)->orderBy('created_at')->value('stage_version_id');
        $out = [];
        foreach ($done as $task) {
            $stage = $stages[$task->stage_version_id] ?? null;
            if (! $stage || $stage->stage_type !== ProcessStageVersion::USER_TASK || in_array($task->stage_key, $hidden, true)) {
                continue;
            }
            $between = array_intersect_key($this->walk($stage->id, $transitions, backwards: false), $reachesOrigin);
            $integration = $stages->only(array_keys($between))->where('stage_type', ProcessStageVersion::SERVICE_TASK)
                ->contains(fn ($s) => $ran === true || isset($ran[$s->id]));
            $reason = $parallelOpen ? 'parallel_open' : (isset($inside[$stage->id]) ? 'parallel_branch' : ($integration ? 'integration' : ($task->approval_round_id !== null ? 'multi_approval' : null)));
            $isOpening = $task->stage_version_id === $openingStage && $task->completed_by === $instance->requester_id;
            $reopen = $task->completedByUser && self::eligible($task->completedByUser, $task->candidate_group, $isOpening) ? $task->completedByUser : null;
            $out[] = [
                'stageKey' => $task->stage_key,
                'stageName' => $task->name,
                'completedByName' => $task->completedByUser?->name,
                'completedAt' => $task->completed_at?->toIso8601String(),
                'reopensTo' => $reopen ? ['id' => $reopen->id, 'name' => $reopen->name] : null,
                'groupName' => $task->candidate_group ? (BpmGroup::where('key', $task->candidate_group)->value('name') ?? $task->candidate_group) : null,
                'available' => $reason === null,
                'unavailableReason' => $reason,
                'unavailableText' => $reason ? self::REASONS[$reason] : null,
                'isOpening' => $isOpening,
            ];
        }

        return $out;
    }

    public function request(User $user, TaskProjection $task, string $targetStageKey, string $reason): TaskProjection
    {
        if (! Access::canWork($user, $task)) {
            throw ApiProblem::forbidden('Só quem pode executar esta etapa pode devolver a solicitação.');
        }
        if (! self::enabled($task)) {
            throw ApiProblem::conflict('Esta etapa não permite devolver a solicitação.', 'task_return_disabled');
        }
        $reason = trim(strip_tags($reason));
        $length = mb_strlen($reason);
        if ($length < self::MIN_REASON || $length > self::MAX_REASON) {
            throw ApiProblem::validation(['reason' => ['Escreva o motivo com 10 a 500 caracteres.']]);
        }
        $target = collect($this->targets($task, $user))->firstWhere('stageKey', $targetStageKey);
        if (! $target) {
            throw ApiProblem::validation(['targetStageKey' => ['Escolha uma etapa já concluída desta solicitação.']]);
        }
        if (! $target['available']) {
            throw ApiProblem::conflict((string) $target['unavailableText'], 'task_return_unavailable', ['unavailableReason' => $target['unavailableReason']]);
        }
        $toStage = ProcessStageVersion::where('definition_version_id', $task->instance->definition_version_id)->where('stage_key', $targetStageKey)->firstOrFail();

        $command = DB::transaction(function () use ($user, $task, $target, $toStage, $reason) {
            $task = TaskProjection::with('instance', 'stage')->whereKey($task->id)->lockForUpdate()->firstOrFail();
            if (! in_array($task->status, [TaskProjection::OPEN, TaskProjection::CLAIMED], true) || ! $task->instance->engine_process_instance_id) {
                throw ApiProblem::conflict('Esta tarefa já foi concluída, devolvida ou não está mais disponível.', 'task_unavailable');
            }
            $task->update(['status' => TaskProjection::COMPLETING, 'row_version' => $task->row_version + 1]);
            $event = AuditLogger::record('task.returned', 'task_projection', $task->id, [
                'fromStageKey' => $task->stage_key, 'fromStageName' => $task->name,
                'toStageKey' => $target['stageKey'], 'toStageName' => $target['stageName'],
                'reason' => $reason, 'reopensTo' => $target['reopensTo']['id'] ?? null, 'reopensToName' => $target['reopensTo']['name'] ?? null,
            ], $task->process_instance_id, $user);

            return EngineCommand::create([
                'causation_id' => $event->id,
                'command' => EngineCommand::MOVE,
                'idempotency_key' => 'move:'.$task->engine_task_id,
                'process_instance_id' => $task->process_instance_id,
                'task_projection_id' => $task->id,
                'payload' => [
                    'engineProcessInstanceId' => $task->instance->engine_process_instance_id,
                    'engineTaskId' => $task->engine_task_id,
                    'fromActivityId' => $task->stage->element_id,
                    'toActivityId' => $toStage->element_id,
                    'toStageKey' => $toStage->stage_key,
                    'reopenUserId' => $target['reopensTo']['id'] ?? null,
                    'reopenIsOpening' => $target['isOpening'],
                    'returnEventId' => $event->id,
                ],
                'state' => EngineCommand::PENDING,
                'correlation_id' => Correlation::id(),
                'available_at' => now(),
            ]);
        });
        $this->dispatcher->dispatch($command);

        return $task->fresh();
    }

    /** O MOVE desta instância que ainda espera a tarefa da etapa de destino nascer na projeção. */
    public static function pendingFor(ProcessInstance $instance, ProcessStageVersion $stage): ?EngineCommand
    {
        return EngineCommand::where('command', EngineCommand::MOVE)->where('process_instance_id', $instance->id)
            ->whereIn('state', [EngineCommand::SENDING, EngineCommand::RECONCILIATION_REQUIRED, EngineCommand::CONFIRMED])
            ->where('payload->toActivityId', $stage->element_id)->whereNull('payload->reopenedTaskId')
            ->orderByDesc('created_at')->first();
    }

    /**
     * Responsável da etapa reaberta: quem a concluiu antes, se ainda ativo, executor e no grupo da etapa (na abertura, o
     * solicitante não precisa estar no grupo); senão a regra da etapa (o grupo). Conferido de novo quando a tarefa nasce.
     *
     * @param  array{mode:string, assigneeId:?string, group:?string, field:?string, reason:?string}  $assignment
     * @return array{mode:string, assigneeId:?string, group:?string, field:?string, reason:?string}
     */
    public static function assignment(EngineCommand $move, array $assignment): array
    {
        $user = ($id = $move->payload['reopenUserId'] ?? null) ? User::find($id) : null;
        if ($user && self::eligible($user, $assignment['group'], ! empty($move->payload['reopenIsOpening']))) {
            $assignment['assigneeId'] = $user->id;
        }

        return $assignment;
    }

    /** A tarefa da etapa de destino nasceu: liga ao MOVE, audita a reabertura e avisa quem a recebe. */
    public static function reopened(TaskProjection $task, EngineCommand $move, string $causationId): void
    {
        $move->update(['payload' => [...$move->payload, 'reopenedTaskId' => $task->id]]);
        $returned = AuditEvent::find($move->payload['returnEventId'] ?? null);
        $task->loadMissing('assignee');
        $event = AuditLogger::record('task.reopened', 'task_projection', $task->id, [
            'returnEventId' => $returned?->id, 'fromStageName' => $returned->data['fromStageName'] ?? null, 'byName' => $returned?->actor_name,
            'reason' => $returned->data['reason'] ?? null, 'to' => $task->assignee_id, 'toName' => $task->assignee?->name, 'group' => $task->candidate_group,
            'previous' => $task->assignee_id !== null && $task->assignee_id === ($move->payload['reopenUserId'] ?? null),
        ], $task->process_instance_id, context: ['object_name' => $task->name, 'causation_id' => $causationId]);
        app(Notifier::class)->taskReturned($task, $event->id);
    }

    /**
     * Na tarefa reaberta: de onde veio a devolução, quem devolveu e o motivo.
     *
     * @return array{fromStageName:?string, byName:?string, reason:?string, at:string}|null
     */
    public static function reopenInfo(TaskProjection $task): ?array
    {
        $e = AuditEvent::where('action', 'task.reopened')->where('entity_type', 'task_projection')->where('entity_id', $task->id)->first();

        return $e ? ['fromStageName' => $e->data['fromStageName'] ?? null, 'byName' => $e->data['byName'] ?? null, 'reason' => $e->data['reason'] ?? null, 'at' => $e->occurred_at->toIso8601String()] : null;
    }

    /** Respostas anteriores da etapa reaberta (a última submissão dela), para preencher o formulário. @return array<string,mixed>|null */
    public static function previousAnswers(TaskProjection $task): ?array
    {
        $last = FormSubmission::where('process_instance_id', $task->process_instance_id)->where('stage_version_id', $task->stage_version_id)
            ->orderByDesc('revision')->first();

        return $last ? (array) $last->payload : null;
    }

    /** Ativo, executor e no grupo candidato (mesma regra do M13); o solicitante que reabre a abertura dispensa o grupo. */
    private static function eligible(User $user, ?string $group, bool $isOpening): bool
    {
        return $user->is_active !== false && $user->hasRole('task_worker') && ($isOpening || $group === null || $user->inGroup($group));
    }

    /**
     * Integrações que já rodaram nesta solicitação, por etapa; true quando não dá para saber a etapa
     * (no "Testar rascunho" a integração simulada é auditada na instância): aí qualquer integração no caminho bloqueia.
     *
     * @return array<string,bool>|true
     */
    private function integrationsRan(ProcessInstance $instance): array|bool
    {
        $events = AuditEvent::where('process_instance_id', $instance->id)->whereIn('action', ['integration.completed', 'integration.failed'])->get(['entity_type', 'entity_id']);
        if ($events->contains('entity_type', 'process_instance')) {
            return true;
        }

        return $events->where('entity_type', 'process_stage_version')->pluck('entity_id')->filter()->mapWithKeys(fn ($id) => [(string) $id => true])->all();
    }

    /**
     * Etapas alcançáveis a partir de uma (para frente) ou que chegam a ela (para trás), incluindo ela.
     *
     * @param  Collection<int, ProcessTransitionVersion>  $transitions
     * @return array<string,true>
     */
    private function walk(string $from, Collection $transitions, bool $backwards): array
    {
        $seen = [$from => true];
        $queue = [$from];
        while ($queue) {
            $id = array_shift($queue);
            $next = $backwards
                ? $transitions->where('target_stage_id', $id)->pluck('source_stage_id')
                : $transitions->where('source_stage_id', $id)->pluck('target_stage_id');
            foreach ($next as $n) {
                if (! isset($seen[$n])) {
                    $seen[$n] = true;
                    $queue[] = $n;
                }
            }
        }

        return $seen;
    }

    /**
     * Etapas dentro de caminhos paralelos: depois de um gateway paralelo que abre (mais de uma saída) e antes do que fecha
     * (mais de uma entrada), contando aninhamento.
     *
     * @param  Collection<string, ProcessStageVersion>  $stages
     * @param  Collection<int, ProcessTransitionVersion>  $transitions
     * @return array<string,true>
     */
    private function parallelRegions(Collection $stages, Collection $transitions): array
    {
        $out = $transitions->countBy('source_stage_id');
        $in = $transitions->countBy('target_stage_id');
        $inside = [];
        foreach ($stages->where('stage_type', ProcessStageVersion::PARALLEL_GATEWAY) as $split) {
            if (($out[$split->id] ?? 0) < 2) {
                continue;
            }
            $queue = $transitions->where('source_stage_id', $split->id)->map(fn ($t) => [$t->target_stage_id, 1])->values()->all();
            $seen = [];
            while ($queue) {
                [$id, $depth] = array_shift($queue);
                $stage = $stages[$id] ?? null;
                if (! $stage || isset($seen["$id|$depth"]) || $depth > 10) {
                    continue;
                }
                $seen["$id|$depth"] = true;
                if ($stage->stage_type === ProcessStageVersion::PARALLEL_GATEWAY) {
                    $depth -= ($in[$id] ?? 0) > 1 ? 1 : 0;
                    if ($depth === 0) {
                        continue; // o gateway que fecha não está dentro
                    }
                    $depth += ($out[$id] ?? 0) > 1 ? 1 : 0;
                }
                $inside[$id] = true;
                foreach ($transitions->where('source_stage_id', $id) as $t) {
                    $queue[] = [$t->target_stage_id, $depth];
                }
            }
        }

        return $inside;
    }
}
