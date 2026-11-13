<?php

namespace App\Runtime;

use App\Flow\AssignmentRule;
use App\Models\BusinessCalendar;
use App\Models\ProcessInstance;
use App\Models\TaskEscalation;
use App\Models\TaskProjection;
use App\Notifications\Notifier;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;

class TaskEscalationRunner
{
    public function __construct(private readonly Notifier $notifier, private readonly BusinessTimeCalculator $time) {}

    public function run(): int
    {
        $count = 0;
        TaskProjection::whereIn('status', TaskProjection::ACTIVE)->whereNotNull('due_at')
            ->whereHas('instance', fn ($q) => $q->where('is_test', false)->whereIn('status', [ProcessInstance::RUNNING, ProcessInstance::STARTING]))
            ->with(['stage', 'instance.catalog.calendar.holidays', 'assignee.manager'])
            ->orderBy('due_at')->limit(1000)->get()
            ->each(function (TaskProjection $task) use (&$count) {
                foreach ((array) ($task->stage?->config['escalation'] ?? []) as $offset => $level) {
                    $levelNumber = $offset + 1;
                    if (! $task->due_at || TaskEscalation::where('task_projection_id', $task->id)->where('level', $levelNumber)->exists()) {
                        continue;
                    }
                    $trigger = (array) ($level['trigger'] ?? []);
                    $triggerAt = $task->due_at;
                    if (($trigger['mode'] ?? '') === 'business_hours_after') {
                        $calendar = $task->instance->catalog->calendar ?? BusinessCalendar::where('is_default', true)->with('holidays')->first();
                        if (! $calendar) {
                            continue;
                        }
                        $calendar->loadMissing('holidays');
                        $triggerAt = $this->time->dueAt($task->due_at, (int) ($trigger['value'] ?? 0), 'business_hours', $calendar);
                    }
                    if (now()->lt($triggerAt)) {
                        continue;
                    }
                    if ($this->execute($task, $levelNumber, (array) ($level['action'] ?? []))) {
                        $count++;
                    }
                }
            });

        return $count;
    }

    /** @param array<string,mixed> $action */
    private function execute(TaskProjection $candidate, int $level, array $action): bool
    {
        return DB::transaction(function () use ($candidate, $level, $action) {
            $task = TaskProjection::whereKey($candidate->id)->lockForUpdate()->first();
            if (! $task || ! in_array($task->status, TaskProjection::ACTIVE, true) || TaskEscalation::where('task_projection_id', $task->id)->where('level', $level)->exists()) {
                return false;
            }
            $task->setRelation('stage', $candidate->stage);
            $task->setRelation('instance', $candidate->instance);
            $type = (string) ($action['type'] ?? '');
            $details = [];
            if ($type === 'notify') {
                $recipient = (string) ($action['recipient'] ?? '');
                if ($recipient === 'manager') {
                    $manager = $candidate->assignee?->manager;
                    if ($manager && $manager->is_active !== false && $manager->email) {
                        $this->notifier->taskEscalation($task, $level, user: $manager);
                        $details['recipient'] = 'user:'.$manager->id;
                    } else {
                        $group = $this->fallbackGroup($task);
                        if (! $group) {
                            return false;
                        }
                        $this->notifier->taskEscalation($task, $level, groupKey: $group);
                        $details = ['recipient' => 'group:'.$group, 'reason' => 'manager_unavailable'];
                    }
                } elseif ($recipient === 'group' && ! empty($action['groupKey'])) {
                    $this->notifier->taskEscalation($task, $level, groupKey: (string) $action['groupKey']);
                    $details['recipient'] = 'group:'.$action['groupKey'];
                } else {
                    // Dono do processo só existe depois da política de papéis por fluxo (M20).
                    $group = $this->fallbackGroup($task);
                    if (! $group) {
                        return false;
                    }
                    $this->notifier->taskEscalation($task, $level, groupKey: $group);
                    $details = ['recipient' => 'group:'.$group, 'reason' => 'process_owner_unavailable_until_m20'];
                }
            } elseif ($type === 'reassign' && ! empty($action['groupKey'])) {
                $group = (string) $action['groupKey'];
                $task->update(['candidate_group' => $group, 'assignee_id' => null, 'status' => TaskProjection::OPEN, 'claimed_at' => null, 'row_version' => $task->row_version + 1]);
                $details['group'] = $group;
            } else {
                // A rota usa M02; até que M02 publique a conclusão/rota automática, mantém o nível elegível para retry.
                return false;
            }

            TaskEscalation::create(['task_projection_id' => $task->id, 'level' => $level, 'action' => $type, 'details' => $details, 'triggered_at' => now()]);
            AuditLogger::record('task.escalated', 'task_projection', $task->id, ['level' => $level, 'action' => $type, ...$details], $task->process_instance_id);

            return true;
        });
    }

    private function fallbackGroup(TaskProjection $task): ?string
    {
        $assignment = AssignmentRule::of($task->stage);

        return $assignment['fallbackGroup'] ?? $task->candidate_group ?? $task->stage->lane;
    }
}
