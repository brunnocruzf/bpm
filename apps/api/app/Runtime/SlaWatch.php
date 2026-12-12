<?php

namespace App\Runtime;

use App\Models\ProcessInstance;
use App\Models\TaskProjection;
use App\Notifications\Notifier;
use App\Support\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SlaWatch
{
    public function __construct(private readonly Notifier $notifier, private readonly TaskEscalationRunner $escalations) {}

    public function run(): int
    {
        $count = 0;
        TaskProjection::whereIn('status', TaskProjection::ACTIVE)->whereNotNull('due_at')
            ->whereHas('stage', fn ($q) => $q->whereNotNull('config'))
            ->with(['stage', 'instance.catalog'])->orderBy('due_at')->limit(1000)->get()
            ->each(function (TaskProjection $candidate) use (&$count) {
                $stage = $candidate->stage;
                $cfg = (array) ($stage?->config['reminders'] ?? []);
                if (! $stage || ! $candidate->due_at || $cfg === []) {
                    return;
                }
                $instance = $candidate->instance;
                if (! $instance || $instance->status === ProcessInstance::CANCELLED) {
                    return;
                }

                DB::transaction(function () use ($candidate, $cfg, $instance, &$count) {
                    $task = TaskProjection::whereKey($candidate->id)->lockForUpdate()->first();
                    if (! $task || ! in_array($task->status, TaskProjection::ACTIVE, true) || ! $task->due_at) {
                        return;
                    }
                    $task->setRelation('stage', $candidate->stage);
                    $reminder = false;
                    if (! $task->reminded_at && ! empty($cfg['enabled']) && now()->lt($task->due_at)) {
                        $trigger = $this->reminderAt($task, (array) ($cfg['before'] ?? []));
                        $reminder = $trigger !== null && now()->greaterThanOrEqualTo($trigger);
                    }
                    if ($reminder) {
                        $task->reminded_at = now();
                        $task->save();
                        $this->notifier->taskDeadline($task, 'reminder');
                        AuditLogger::record('task.reminder_sent', 'task_projection', $task->id, ['dueAt' => $task->due_at->toIso8601String()], $instance->id);
                        $count++;
                    }
                    if (! $task->overdue_notified_at && ! empty($cfg['overdue']) && now()->greaterThanOrEqualTo($task->due_at)) {
                        $task->overdue_notified_at = now();
                        $task->save();
                        $this->notifier->taskDeadline($task, 'overdue');
                        AuditLogger::record('task.overdue_notified', 'task_projection', $task->id, ['dueAt' => $task->due_at->toIso8601String()], $instance->id);
                        $count++;
                    }
                });
            });

        return $count + $this->escalations->run();
    }

    /** @param array{mode?:string,value?:int} $before */
    private function reminderAt(TaskProjection $task, array $before): ?Carbon
    {
        $due = $task->due_at;
        if (($before['mode'] ?? null) === 'hours') {
            return $due->copy()->subHours((int) ($before['value'] ?? 0));
        }
        if (($before['mode'] ?? null) !== 'percent') {
            return null;
        }
        $start = $task->engine_created_at ?? $task->created_at;
        if (! $start || $due->lessThanOrEqualTo($start)) {
            return null;
        }
        $duration = $start->diffInSeconds($due);

        return $start->copy()->addSeconds((int) floor($duration * ((int) ($before['value'] ?? 80) / 100)));
    }
}
