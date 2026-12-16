<?php

namespace App\PublicApi;

use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion;
use App\Models\TaskProjection;
use App\Models\WebhookSubscription;
use App\Runtime\StageVisibility;
use App\Tenancy\TenantStamp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class WebhookOutbox
{
    public function publish(string $event, ProcessInstance $instance, ?TaskProjection $task = null, ?ProcessStageVersion $stage = null, ?string $executionId = null): void
    {
        $stage ??= $task?->stage;
        if ($instance->is_test || $instance->catalog->isTourExample()
            || ($stage && (StageVisibility::restrictedKey($instance, $stage->stage_key) || $stage->configValue('visibility') !== null))) {
            return;
        }

        $subscriptions = WebhookSubscription::where('enabled', true)
            ->whereJsonContains('events', $event)
            ->whereJsonContains('flow_ids', $instance->catalog_id)->get();
        if ($subscriptions->isEmpty()) {
            return;
        }

        $eventKey = $event.':'.($task->id ?? ($executionId === null ? $instance->id : hash('sha256', $instance->id.':'.$executionId)));
        $payload = [
            'event' => $event,
            'occurredAt' => now('UTC')->toIso8601String(),
            'instance' => PublicPayload::instance($instance),
            'fields' => (object) PublicPayload::fields($instance),
        ];
        if ($task) {
            $payload['task'] = PublicPayload::task($task);
        }
        if ($stage) {
            $payload['stageKey'] = $stage->stage_key;
        }

        foreach ($subscriptions as $subscription) {
            $id = (string) Str::uuid();
            DB::table('webhook_delivery')->insertOrIgnore([
                'id' => $id,
                'tenant_id' => app(TenantStamp::class)->id(),
                'subscription_id' => $subscription->id,
                'catalog_id' => $instance->catalog_id,
                'event' => $event,
                'event_key' => $eventKey,
                'destination' => $subscription->url,
                'body' => json_encode(['id' => $id] + $payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                'status' => 'pending',
                'available_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function recordOverdue(): void
    {
        TaskProjection::whereIn('status', [TaskProjection::OPEN, TaskProjection::CLAIMED])
            ->whereNull('webhook_overdue_at')->where('due_at', '<=', now())
            ->whereHas('instance', fn ($query) => $query->where('is_test', false)->where('status', ProcessInstance::RUNNING))
            ->lazyById(200)->each(function (TaskProjection $candidate) {
                DB::transaction(function () use ($candidate) {
                    $task = TaskProjection::whereKey($candidate->id)->lockForUpdate()->first();
                    if (! $task || $task->getAttribute('webhook_overdue_at') !== null
                        || ! in_array($task->status, [TaskProjection::OPEN, TaskProjection::CLAIMED], true)
                        || ! $task->due_at || $task->due_at->isFuture()
                        || $task->instance->status !== ProcessInstance::RUNNING || $task->instance->cancel_requested_at !== null) {
                        return;
                    }
                    $this->publish('task.overdue', $task->instance, $task);
                    $task->forceFill(['webhook_overdue_at' => now()])->save();
                });
            });
    }
}
