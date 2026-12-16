<?php

namespace App\PublicApi;

use App\Forms\FormioSchema;
use App\Models\FormSubmission;
use App\Models\ProcessInstance;
use App\Models\TaskProjection;
use App\Runtime\StageVisibility;
use App\Support\SensitiveData;

final class PublicPayload
{
    public static function instance(ProcessInstance $instance): array
    {
        return [
            'id' => $instance->id,
            'flowKey' => $instance->catalog->key,
            'number' => $instance->number,
            'status' => $instance->status,
            'startedAt' => $instance->started_at->toIso8601String(),
            'endedAt' => $instance->ended_at?->toIso8601String(),
        ];
    }

    public static function task(TaskProjection $task): array
    {
        return [
            'id' => $task->id,
            'instanceId' => $task->process_instance_id,
            'stageKey' => $task->stage_key,
            'status' => $task->status,
            'systemTask' => $task->stage?->configValue('systemTask') === true,
            'dueAt' => $task->due_at?->toIso8601String(),
            'completedAt' => $task->completed_at?->toIso8601String(),
        ];
    }

    public static function exposed(array $component): bool
    {
        return in_array($component['properties']['apiExposed'] ?? null, [true, 'true', '1'], true);
    }

    public static function eligible(array $component): bool
    {
        return in_array($component['type'] ?? null, ['textfield', 'textarea', 'number', 'currency', 'checkbox', 'radio', 'select', 'datetime', 'day', 'time'], true)
            && ! SensitiveData::isSensitive($component);
    }

    public static function fields(ProcessInstance $instance): array
    {
        $hidden = StageVisibility::rulesFor($instance->definition_version_id);
        $fields = [];
        foreach (FormSubmission::where('process_instance_id', $instance->id)->with(['stage', 'form'])
            ->orderBy('created_at')->orderBy('revision')->orderBy('id')->lazy(200) as $submission) {
            $stage = $submission->stage;
            if (! $stage || isset($hidden[$stage->stage_key]) || $stage->configValue('visibility') !== null) {
                continue;
            }
            unset($fields[$stage->stage_key]);
            foreach (FormioSchema::dataComponents($submission->form?->schema['components'] ?? []) as $component) {
                $key = $component['key'] ?? '';
                $value = $submission->payload[$key] ?? null;
                if (self::exposed($component) && self::eligible($component) && is_scalar($value)) {
                    $fields[$stage->stage_key][$key] = $value;
                }
            }
        }

        return $fields;
    }
}
