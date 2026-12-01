<?php

namespace App\Runtime;

use App\Approval\ApprovalPresenter;
use App\Authorization\Permissions;
use App\CallFlow\CallPresenter;
use App\Flow\SimpleApproval;
use App\Flow\StageCatalog;
use App\Forms\SubmissionContext;
use App\Forms\SubmissionProcessor;
use App\Models\Attachment;
use App\Models\AuditEvent;
use App\Models\BpmGroup;
use App\Models\EngineCommand;
use App\Models\FormSubmission;
use App\Models\InstanceComment;
use App\Models\ProcessInstance;
use App\Models\TaskDraft;
use App\Models\TaskProjection;
use App\Models\User;
use App\Support\SensitiveData;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class RuntimePresenter
{
    /** @var array<string,string>|null */
    private ?array $groupNames = null;

    public function __construct(
        private readonly SubmissionProcessor $processor,
        private readonly SupplierActionService $actions,
    ) {}

    /** @return array<string,mixed> */
    public function instanceSummary(ProcessInstance $i, ?User $viewer = null, ?array $hiddenKeys = null): array
    {
        $hiddenKeys ??= $viewer ? StageVisibility::hiddenKeys($viewer, $i) : []; // ADR-0029: etapa oculta não aparece em "onde está"
        $active = $i->relationLoaded('tasks') ? $i->tasks->filter(fn ($t) => $t->isActive()) : $i->tasks()->whereIn('status', TaskProjection::ACTIVE)->with('assignee')->get();
        $active = $active->reject(fn ($t) => in_array($t->stage_key, $hiddenKeys, true));

        return [
            'id' => $i->id,
            'number' => $i->number,
            'flow' => ['key' => $i->catalog->key, 'name' => $i->catalog->name, 'category' => $i->catalog->category],
            'tourExample' => $i->catalog->isTourExample(),
            'version' => $i->definitionVersion?->version,
            'requesterName' => $i->requester_name,
            'requesterArea' => $i->requester_area,
            'startedAt' => $i->started_at->toIso8601String(),
            'dueAt' => $i->due_at?->toIso8601String(),
            'endedAt' => $i->ended_at?->toIso8601String(),
            'status' => $i->status,
            'result' => $i->result,
            'resultLabel' => $i->result ? (StageCatalog::END_RESULTS[$i->result] ?? $i->result) : null,
            'processing' => $i->status === ProcessInstance::STARTING || $active->contains(fn ($t) => $t->status === TaskProjection::COMPLETING),
            'currentTasks' => $active->filter(fn ($t) => $t->status !== TaskProjection::COMPLETING)->values()->map(fn ($t) => [
                'id' => $t->id,
                'name' => $t->name,
                'candidateGroup' => $t->candidate_group,
                'candidateGroupName' => $this->groupName($t->candidate_group),
                'assigneeName' => $t->assignee?->name,
                'dueAt' => $t->due_at?->toIso8601String(),
                'overdue' => $t->due_at !== null && $t->due_at->isPast(),
            ])->all(),
            'ageDays' => (int) $i->started_at->diffInDays($i->ended_at ?? now()),
        ];
    }

    /** @return array<string,mixed> */
    public function instanceDetail(ProcessInstance $i, User $user): array
    {
        $i->load('catalog', 'definitionVersion', 'tasks.assignee', 'tasks.completedByUser');
        // ADR-0029: o que é de etapa oculta para este usuário não sai daqui (tarefas, respostas, aprovações, anexos, diagrama)
        $hidden = StageVisibility::hiddenKeys($user, $i);
        $hiddenTaskIds = StageVisibility::hiddenTaskIds($i, $hidden);
        $visibleTasks = $i->tasks->reject(fn ($t) => in_array($t->stage_key, $hidden, true));
        $submissions = FormSubmission::where('process_instance_id', $i->id)->with('stage')->orderBy('created_at')->get()
            ->reject(fn ($s) => in_array($s->stage?->stage_key, $hidden, true));
        $completedElements = $visibleTasks->where('status', TaskProjection::COMPLETED)->map(fn ($t) => $t->stage_key)->unique()->values()->all();
        $activeElements = $visibleTasks->filter(fn ($t) => $t->isActive())->map(fn ($t) => $t->stage_key)->unique()->values()->all();

        return [
            ...$this->instanceSummary($i, $user, $hidden),
            'tasks' => $visibleTasks->values()->map(fn ($t) => $this->taskSummary($t, $user, false))->all(),
            'submissions' => $submissions->values()->map(fn ($s) => [
                'id' => $s->id,
                'stageKey' => $s->stage?->stage_key,
                'stageName' => $s->stage?->name,
                'authorName' => $s->author_name,
                'revision' => $s->revision,
                'createdAt' => $s->created_at->toIso8601String(),
            ])->all(),
            'history' => $this->history($i, $user, null, $hidden),
            'approvals' => ApprovalPresenter::panel($i, $user, $hidden), // N11
            'calls' => CallPresenter::children($i, $user, $hidden), // N12: filhas abertas por "Chamar fluxo"
            'calledBy' => CallPresenter::parent($i, $user),
            'waiting' => CallPresenter::waiting($i, $hidden),
            'comments' => app(InstanceComments::class)->present($i, $user),
            'attachments' => $i->attachments()->orderBy('created_at')->get()
                ->reject(fn ($a) => $a->task_projection_id !== null && in_array($a->task_projection_id, $hiddenTaskIds, true))
                ->values()->map(fn ($a) => AttachmentService::present($a))->all(),
            'supplierActions' => $this->actions->present($i, true),
            'diagram' => [
                'bpmnXml' => StageVisibility::maskDiagram((string) $i->definitionVersion->bpmn_xml, $i, $hidden),
                'activeElements' => $activeElements,
                'completedElements' => array_values(array_diff($completedElements, $activeElements)),
                'endElement' => $i->end_stage_key,
            ],
            'pendingCommands' => EngineCommand::where('process_instance_id', $i->id)->whereNotIn('state', [EngineCommand::CONFIRMED])
                ->when($hiddenTaskIds !== [], fn ($q) => $q->where(fn ($w) => $w->whereNull('task_projection_id')->orWhereNotIn('task_projection_id', $hiddenTaskIds)))
                ->get(['id', 'command', 'state', 'attempts'])->toArray(),
            'cancel' => app(InstanceCancellation::class)->info($i, $user),
            'cancellation' => app(InstanceCancellation::class)->present($i),
        ];
    }

    /** @return array<string,mixed> */
    public function taskSummary(TaskProjection $t, User $user, bool $withInstance = true): array
    {
        $simple = SimpleApproval::forStage($t->stage);
        $summary = [
            'id' => $t->id,
            'name' => $t->name,
            'stageKey' => $t->stage_key,
            'status' => $t->status,
            'candidateGroup' => $t->candidate_group,
            'candidateGroupName' => $this->groupName($t->candidate_group),
            'tourExample' => $t->instance?->catalog?->isTourExample() ?? false,
            'assignee' => $t->assignee ? ['id' => $t->assignee->id, 'name' => $t->assignee->name] : null,
            'completedBy' => $t->completedByUser?->name,
            'dueAt' => $t->due_at?->toIso8601String(),
            'createdAt' => ($t->engine_created_at ?? $t->created_at)?->toIso8601String(),
            'completedAt' => $t->completed_at?->toIso8601String(),
            'ageHours' => (int) ($t->engine_created_at ?? $t->created_at)->diffInHours($t->completed_at ?? now()),
            'overdue' => $t->isActive() && $t->due_at !== null && $t->due_at->isPast(),
            'rowVersion' => $t->row_version,
            'canWork' => Access::canWork($user, $t),
            'canClaim' => Access::canClaim($user, $t),
            'canRelease' => $t->status === TaskProjection::CLAIMED && $t->candidate_group !== null && ($t->assignee_id === $user->id || Permissions::allows($user, Permissions::PROCESSES_MANAGE)),
            'canReassign' => in_array($t->status, [TaskProjection::OPEN, TaskProjection::CLAIMED], true) && Permissions::allows($user, Permissions::PROCESSES_MANAGE),
            // por que não pode trabalhar/assumir/reatribuir (texto pronto em português; null quando pode)
            'workBlock' => Access::workBlock($user, $t),
            'claimBlock' => Access::claimBlock($user, $t),
            'reassignBlock' => in_array($t->status, [TaskProjection::OPEN, TaskProjection::CLAIMED], true)
                ? (Permissions::allows($user, Permissions::PROCESSES_MANAGE) ? null : ['code' => 'reassign_forbidden', 'message' => 'Só quem administra processos pode reatribuir tarefas.'])
                : ['code' => 'task_closed', 'message' => 'Esta tarefa já foi concluída ou cancelada.'],
            'canPass' => TaskPassing::block($user, $t) === null,
            'canReturn' => TaskReturn::canReturn($user, $t),
            // M12: etapa de aprovação simples, e se o usuário pode concluir esta tarefa em lote
            'simpleApproval' => $simple['ok'],
            'canCompleteInBatch' => $simple['ok'] && in_array($t->status, [TaskProjection::OPEN, TaskProjection::CLAIMED], true) && Access::canWork($user, $t),
            'approval' => ApprovalPresenter::brief($t), // N11: "Aprovação 2 de 3"
        ];
        if ($withInstance) {
            $i = $t->instance;
            $summary['instance'] = [
                'id' => $i->id,
                'number' => $i->number,
                'flowKey' => $i->catalog->key,
                'flowName' => $i->catalog->name,
                'tourExample' => $i->catalog->isTourExample(),
                'requesterName' => $i->requester_name,
                'requesterArea' => $i->requester_area,
                'startedAt' => $i->started_at->toIso8601String(),
                'dueAt' => $i->due_at?->toIso8601String(),
                'status' => $i->status,
            ];
        }

        return $summary;
    }

    /** @return array<string,mixed> */
    public function taskDetail(TaskProjection $t, User $user): array
    {
        $t->load('instance.catalog', 'stage.form', 'assignee');
        $instance = $t->instance;
        $stage = $t->stage;
        $form = $stage->form;

        $ctx = new SubmissionContext(
            user: $user,
            instance: $instance,
            contextData: $instance->data ?? [],
            instanceInfo: ['number' => $instance->number, 'requesterName' => $instance->requester_name, 'requesterArea' => $instance->requester_area, 'startedAt' => $instance->started_at->toIso8601String()],
            preview: true,
        );
        $prefill = $form ? $this->processor->prefill($form->schema, $ctx) : [];
        $draft = TaskDraft::where('task_projection_id', $t->id)->where('user_id', $user->id)->first();
        $submission = $t->status === TaskProjection::COMPLETED || $t->status === TaskProjection::COMPLETING
            ? FormSubmission::where('task_projection_id', $t->id)->latest('created_at')->first() : null;
        $mode = $stage->configValue('actionPlan.mode');
        // M09: etapa reaberta por devolução abre com as respostas anteriores (a nova resposta é uma revisão)
        $returnedFrom = TaskReturn::reopenInfo($t);
        if ($returnedFrom && ! $submission) {
            $prefill = [...$prefill, ...(TaskReturn::previousAnswers($t) ?? [])];
        }

        return [
            ...$this->taskSummary($t, $user),
            'description' => $stage->description,
            'form' => $form ? ['id' => $form->id, 'formKey' => $form->form_key, 'title' => $form->title, 'schema' => $form->schema] : null,
            'data' => $submission->payload ?? $prefill,
            'draft' => $draft?->payload,
            'submission' => $submission ? ['id' => $submission->id, 'authorName' => $submission->author_name, 'createdAt' => $submission->created_at->toIso8601String(), 'revision' => $submission->revision] : null,
            'history' => $this->history($instance, $user, $t),
            'actionPlan' => $mode ? ['mode' => $mode, 'actions' => $this->actions->present($instance)] : null,
            'attachments' => $instance->attachments()->where('task_projection_id', $t->id)->get()->map(fn ($a) => AttachmentService::present($a))->all(),
            'timeline' => $this->timeline($instance, $user),
            'approval' => ApprovalPresenter::task($t, $user), // N11: posição, regra e quem já respondeu
            'passedByYou' => TaskPassing::passedBy($user, $t),
            'returnedFrom' => $returnedFrom,
        ];
    }

    /** @return list<array<string,mixed>> */
    public function history(ProcessInstance $instance, User $user, ?TaskProjection $exclude = null, ?array $hiddenKeys = null): array
    {
        $hiddenKeys ??= StageVisibility::hiddenKeys($user, $instance); // ADR-0029
        $instance->loadMissing('definitionVersion');
        $stages = $instance->definitionVersion->stages()->get()->keyBy('stage_key');
        $canSensitive = Permissions::allows($user, Permissions::DATA_SENSITIVE);
        $submissions = FormSubmission::with(['stage', 'form'])
            ->where('process_instance_id', $instance->id)
            ->when($exclude, fn ($q) => $q->where(function ($q) use ($exclude) {
                $q->whereNull('task_projection_id')->orWhere('task_projection_id', '!=', $exclude->id);
            }))
            ->orderBy('created_at')->get();
        $attachments = Attachment::where('process_instance_id', $instance->id)->get();
        $history = [];
        $hiddenVotes = ApprovalPresenter::hiddenSubmissionTasks($instance, $user); // N11: o voto só aparece depois da decisão

        foreach ($submissions as $submission) {
            if ($submission->task_projection_id && in_array($submission->task_projection_id, $hiddenVotes, true)) {
                continue;
            }
            if (in_array($submission->stage?->stage_key, $hiddenKeys, true)) {
                continue;
            }
            $allowed = $canSensitive || $submission->author_id === $user->id;
            $payload = SensitiveData::maskPayload((array) ($submission->form->schema ?? []), (array) $submission->payload, $allowed);
            $history[] = [
                'id' => $submission->id,
                'kind' => 'form',
                'stageKey' => $submission->stage?->stage_key,
                'stageName' => $submission->stage->name,
                'authorName' => $submission->author_name,
                'createdAt' => $submission->created_at->toIso8601String(),
                'revision' => $submission->revision,
                'form' => [
                    'title' => $submission->form->title,
                    'schema' => $submission->form->schema ?? [],
                    'hash' => $submission->form_schema_hash,
                ],
                'payload' => $payload,
                'metadata' => ['lookups' => (array) ($submission->metadata['lookups'] ?? [])],
                'attachments' => $this->submissionAttachments($attachments, $submission, $payload),
            ];
        }

        $submissionTaskIds = $submissions->pluck('task_projection_id')->filter()->all();
        foreach (TaskProjection::where('process_instance_id', $instance->id)->where('status', TaskProjection::COMPLETED)
            ->whereNotIn('id', $submissionTaskIds)->whereNotIn('stage_key', $hiddenKeys)->orderBy('completed_at')->get() as $task) {
            $history[] = $this->systemHistoryEntry(
                'task:'.$task->id,
                $task->stage_key,
                data_get($stages->get($task->stage_key), 'name', $task->name),
                $task->completed_at ?? $task->updated_at,
            );
        }

        foreach (AuditEvent::where('process_instance_id', $instance->id)
            ->whereIn('action', ['integration.completed', 'integration.failed', 'engine.command_failed'])
            ->orderBy('occurred_at')->get() as $event) {
            $stageKey = $event->stage_key ?: (string) ($event->data['stageKey'] ?? '');
            if ($stageKey !== '' && in_array($stageKey, $hiddenKeys, true)) {
                continue;
            }
            $history[] = $this->systemHistoryEntry(
                'event:'.$event->id,
                $stageKey,
                data_get($stages->get($stageKey), 'name', $stageKey !== '' ? $stageKey : 'Sistema'),
                $event->occurred_at,
            );
        }

        usort($history, fn (array $a, array $b) => strcmp($a['createdAt'], $b['createdAt']) ?: strcmp($a['id'], $b['id']));

        return $history;
    }

    /** @param Collection<int,Attachment> $attachments */
    private function submissionAttachments($attachments, FormSubmission $submission, array $payload): array
    {
        $ids = [];
        array_walk_recursive($payload, function ($value, $key) use (&$ids) {
            if ($key === 'attachmentId' && is_string($value)) {
                $ids[] = $value;
            }
        });

        return $attachments->filter(fn (Attachment $a) => in_array($a->id, $ids, true) && ($a->task_projection_id === null || $a->task_projection_id === $submission->task_projection_id))
            ->map(fn (Attachment $a) => AttachmentService::present($a))->values()->all();
    }

    /** @return array<string,mixed> */
    private function systemHistoryEntry(string $id, string $stageKey, string $stageName, \DateTimeInterface $at): array
    {
        return [
            'id' => $id,
            'kind' => 'system',
            'stageKey' => $stageKey,
            'stageName' => $stageName,
            'authorName' => 'Sistema',
            'createdAt' => $at->format(\DateTimeInterface::ATOM),
            'revision' => null,
        ];
    }

    /** @return list<array<string,mixed>> */
    public function timeline(ProcessInstance $i, ?User $viewer = null, ?array $hiddenKeys = null): array
    {
        $hiddenKeys ??= $viewer ? StageVisibility::hiddenKeys($viewer, $i) : []; // ADR-0029
        $hiddenTaskIds = StageVisibility::hiddenTaskIds($i, $hiddenKeys);
        $approval = ApprovalPresenter::timeline($i, $viewer, $hiddenKeys); // N11: votos, sem o sentido do voto até a decisão
        /** @var list<array{at:string,type:string,title:string,detail:string,taskId?:string,commentId?:string}> $events */
        $events = [[
            'at' => $i->started_at->toIso8601String(), 'type' => 'started',
            'title' => "Solicitação {$i->number} aberta", 'detail' => trim($i->requester_name.($i->requester_area ? ' · '.$i->requester_area : '')),
        ]];
        $reopened = AuditEvent::where('process_instance_id', $i->id)->where('action', 'task.reopened')->pluck('entity_id')->flip();
        $moving = EngineCommand::where('process_instance_id', $i->id)->where('command', EngineCommand::MOVE)
            ->whereNotIn('state', [EngineCommand::CONFIRMED, EngineCommand::FAILED])->pluck('task_projection_id')->flip();
        foreach ($i->tasks()->with('assignee', 'completedByUser')->get() as $t) {
            if (in_array($t->stage_key, $hiddenKeys, true)) {
                continue;
            }
            if (in_array($t->id, $approval['taskIds'], true)) {
                continue; // a tarefa de um aprovador aparece como voto da rodada
            }
            if (! isset($reopened[$t->id])) { // a reaberta aparece como "Etapa … reaberta" (task.reopened)
                $events[] = [
                    'at' => ($t->engine_created_at ?? $t->created_at)->toIso8601String(), 'type' => 'task_created', 'taskId' => $t->id,
                    'title' => "Etapa \"{$t->name}\" disponível", 'detail' => $t->candidate_group ? 'Grupo: '.$this->groupName($t->candidate_group) : 'Responsável direto',
                ];
            }
            if (isset($moving[$t->id])) {
                continue; // devolução em processamento: o "Solicitação devolvida" já está na linha do tempo
            }
            if ($t->status === TaskProjection::COMPLETED || $t->status === TaskProjection::COMPLETING) {
                $events[] = [
                    'at' => ($t->completed_at ?? $t->updated_at)->toIso8601String(), 'type' => $t->status === TaskProjection::COMPLETING ? 'task_processing' : 'task_completed', 'taskId' => $t->id,
                    'title' => $t->status === TaskProjection::COMPLETING ? "Etapa \"{$t->name}\": processando conclusão" : "Etapa \"{$t->name}\" concluída",
                    'detail' => $t->completedByUser->name ?? '',
                ];
            } elseif ($t->status === TaskProjection::CANCELLED) {
                $events[] = ['at' => $t->updated_at->toIso8601String(), 'type' => 'task_cancelled', 'taskId' => $t->id, 'title' => "Etapa \"{$t->name}\" cancelada", 'detail' => ''];
            }
        }
        $labels = [
            'task.assignment_fallback' => 'Responsável indisponível: tarefa enviada ao grupo de contingência',
            'task.requester_only_member' => 'Quem abriu a solicitação era o único que poderia executar a etapa: tarefa enviada ao grupo de contingência',
            'task.requester_blocked' => 'Quem abriu a solicitação tentou executar a própria etapa: recusado',
            'task.claimed' => 'Tarefa assumida', 'task.released' => 'Tarefa liberada', 'task.reassigned' => 'Tarefa reatribuída',
            'supplier_action.completed' => 'Ação do plano concluída', 'integration.completed' => 'Integração executada', 'integration.failed' => 'Falha de integração (nova tentativa agendada)',
            'engine.command_failed' => 'Falha ao comunicar com o engine',
            'instance.cancel_requested' => 'Cancelamento pedido', 'instance.cancelled' => 'Solicitação cancelada',
            'task.returned' => 'Solicitação devolvida', 'task.reopened' => 'Etapa reaberta',
            'decision_table.evaluated' => 'Regra de decisão aplicada',
            'instance.migrated' => 'Solicitação passou para outra versão', 'instance.migration_undone' => 'Solicitação voltou para a versão anterior',
        ];
        foreach (AuditEvent::where('process_instance_id', $i->id)->whereIn('action', array_keys($labels))->orderBy('occurred_at')->get() as $e) {
            if (StageVisibility::eventHidden($e, $hiddenKeys, $hiddenTaskIds)) {
                continue;
            }
            $detail = $e->action === 'instance.cancel_requested' ? trim(($e->actor_name ?? '').' · Motivo: '.($e->data['reason'] ?? ''), ' ·') : ($e->actor_name ?? '');
            $title = $labels[$e->action];
            if ($e->action === 'task.reassigned' && ($e->data['by'] ?? null) === 'self') { // M13
                $title = 'Tarefa passada a um colega';
                $detail = 'de '.($e->data['fromName'] ?? $e->actor_name).' para '.($e->data['toName'] ?? '').' · Motivo: "'.($e->data['justification'] ?? '').'"';
            } elseif ($e->action === 'task.returned') { // M09
                $detail = ($e->actor_name ?? '').' · de "'.($e->data['fromStageName'] ?? '').'" para "'.($e->data['toStageName'] ?? '').'" · Motivo: "'.($e->data['reason'] ?? '').'"';
            } elseif ($e->action === 'task.reopened') {
                $name = TaskProjection::whereKey($e->entity_id)->value('name') ?? '';
                $title = "Etapa \"{$name}\" reaberta";
                $detail = match (true) {
                    ! empty($e->data['previous']) => $e->data['toName'].', que a concluiu antes',
                    ! empty($e->data['toName']) => (string) $e->data['toName'],
                    default => 'Grupo: '.$this->groupName($e->data['group'] ?? null),
                };
            }
            if (in_array($e->action, ['instance.migrated', 'instance.migration_undone'], true)) { // N14
                $events[] = [
                    'at' => $e->occurred_at->toIso8601String(), 'type' => $e->action,
                    'title' => $e->action === 'instance.migrated' ? 'Passou para a versão '.($e->data['toVersion'] ?? '?') : 'Voltou para a versão '.($e->data['toVersion'] ?? '?'),
                    'detail' => 'Versão anterior: '.($e->data['fromVersion'] ?? '?').'. As tarefas abertas, os rascunhos e os prazos já calculados continuam como estavam.',
                    'data' => ['fromVersion' => $e->data['fromVersion'] ?? null, 'toVersion' => $e->data['toVersion'] ?? null, 'migrationId' => $e->data['migrationId'] ?? null],
                ];

                continue;
            }
            if ($e->action === 'decision_table.evaluated') { // N13
                $d = (array) $e->data;
                $events[] = [
                    'at' => $e->occurred_at->toIso8601String(), 'type' => $e->action,
                    'title' => 'Regra de decisão aplicada: '.($d['result'] ?? ''),
                    'detail' => ($d['tableName'] ?? '').' · v'.($d['version'] ?? '?').', '.(isset($d['rowNumber']) ? 'linha '.$d['rowNumber'] : 'linha padrão'),
                    'data' => array_intersect_key($d, array_flip(['tableId', 'tableName', 'version', 'rowNumber', 'inputs', 'result', 'summary', 'stageKey', 'stageName'])),
                ];

                continue;
            }
            $events[] = ['at' => $e->occurred_at->toIso8601String(), 'type' => $e->action, 'title' => $title, 'detail' => $detail];
        }
        foreach (InstanceComment::where('process_instance_id', $i->id)->whereNull('hidden_at')->orderBy('created_at')->get() as $comment) {
            $events[] = [
                'at' => Carbon::parse((string) $comment->created_at)->toIso8601String(),
                'type' => 'instance.commented',
                'title' => 'Comentário de '.$comment->author_name,
                'detail' => mb_strimwidth($comment->body, 0, 180, '…'),
                'commentId' => $comment->id,
            ];
        }
        array_push($events, ...$approval['events']);
        if ($viewer) {
            array_push($events, ...CallPresenter::timeline($i, $viewer, $hiddenKeys)); // N12
        }
        if ($i->ended_at) {
            $events[] = ['at' => $i->ended_at->toIso8601String(), 'type' => 'ended', 'title' => 'Solicitação encerrada', 'detail' => StageCatalog::END_RESULTS[$i->result] ?? (string) $i->result];
        }
        usort($events, fn ($a, $b) => strcmp($a['at'], $b['at']));

        return $events;
    }

    public function groupName(?string $key): ?string
    {
        if ($key === null) {
            return null;
        }
        $this->groupNames ??= BpmGroup::pluck('name', 'key')->all();

        return $this->groupNames[$key] ?? $key;
    }
}
