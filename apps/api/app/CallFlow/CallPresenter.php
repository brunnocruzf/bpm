<?php

namespace App\CallFlow;

use App\Flow\FlowGraph;
use App\Flow\StageCatalog;
use App\Forms\FormioSchema;
use App\Models\AuditEvent;
use App\Models\InstanceLink;
use App\Models\ProcessInstance;
use App\Models\TaskProjection;
use App\Models\User;
use App\Runtime\Access;
use App\Runtime\StageVisibility;

/**
 * Apresentação das chamadas de fluxo (N12). Quem vê a mãe vê a situação da filha; o conteúdo e o link só vêm
 * para quem também pode ver a filha.
 */
final class CallPresenter
{
    /**
     * A mãe: uma entrada por filha aberta.
     *
     * @return list<array<string,mixed>>
     */
    public static function children(ProcessInstance $parent, User $viewer, ?array $hiddenKeys = null): array
    {
        $hiddenKeys ??= StageVisibility::hiddenKeys($viewer, $parent); // ADR-0029: a etapa que chama o fluxo pode estar oculta
        $out = [];
        foreach (InstanceLink::where('parent_instance_id', $parent->id)->orderBy('created_at')->get() as $link) {
            if (in_array($link->stage_key, $hiddenKeys, true)) {
                continue;
            }
            $child = $link->child_instance_id ? ProcessInstance::with('catalog')->find($link->child_instance_id) : null;
            $canOpen = $child !== null && Access::canViewInstance($viewer, $child);
            $flowName = $child?->catalog->name ?? $link->child_flow_key;
            $out[] = [
                'linkId' => $link->id, 'stageKey' => $link->stage_key, 'stageName' => $link->stage_name,
                'wait' => $link->wait, 'linkStatus' => $link->status,
                'child' => $child ? [
                    'number' => $child->number, 'flowKey' => $link->child_flow_key, 'flowName' => $flowName, 'version' => $link->child_version,
                    'status' => $child->status, 'resultLabel' => $child->result ? (StageCatalog::END_RESULTS[$child->result] ?? $child->result) : null,
                    'currentStages' => TaskProjection::where('process_instance_id', $child->id)->whereIn('status', TaskProjection::ACTIVE)
                        ->whereNotIn('stage_key', StageVisibility::hiddenKeys($viewer, $child))->pluck('name')->unique()->values()->all(),
                    'startedAt' => $child->started_at->toIso8601String(), 'endedAt' => $child->ended_at?->toIso8601String(),
                    'canOpen' => $canOpen, 'id' => $canOpen ? $child->id : null,
                    'sentData' => $canOpen ? self::sentData($child) : null,
                ] : null,
                'lockedText' => $child && ! $canOpen ? 'Você vê só a situação. Para abrir esta solicitação é preciso ter acesso ao fluxo «'.$flowName.'».' : null,
            ];
        }

        return $out;
    }

    /**
     * A filha: de qual solicitação e etapa ela foi aberta.
     *
     * @return array<string,mixed>|null
     */
    public static function parent(ProcessInstance $child, User $viewer): ?array
    {
        $link = InstanceLink::where('child_instance_id', $child->id)->first();
        $parent = $link ? ProcessInstance::with('catalog')->find($link->parent_instance_id) : null;
        if (! $link || ! $parent) {
            return null;
        }
        $canOpen = Access::canViewInstance($viewer, $parent);
        $stageName = StageVisibility::isVisible($viewer, $parent, (string) $link->stage_key) ? $link->stage_name : StageVisibility::MASKED_NAME;

        return [
            'number' => $parent->number, 'flowKey' => $parent->catalog->key, 'flowName' => $parent->catalog->name, 'stageName' => $stageName,
            'canOpen' => $canOpen, 'id' => $canOpen ? $parent->id : null,
            'text' => 'Aberta por outro fluxo',
        ];
    }

    /** A mãe espera uma filha: "Esperando outro fluxo". @return array<string,mixed>|null */
    public static function waiting(ProcessInstance $parent, array $hiddenKeys = []): ?array
    {
        $link = InstanceLink::where('parent_instance_id', $parent->id)->where('wait', true)->where('status', '!=', InstanceLink::FINISHED)->latest('created_at')->first();
        if (! $link || in_array($link->stage_key, $hiddenKeys, true) || in_array($parent->status, [ProcessInstance::COMPLETED, ProcessInstance::CANCELLED], true)) {
            return null;
        }

        return ['label' => 'Esperando outro fluxo', 'stageKey' => $link->stage_key, 'stageName' => $link->stage_name, 'childFlowKey' => $link->child_flow_key];
    }

    /**
     * Eventos da linha do tempo: na mãe, cada filha como bloco; na filha, a origem.
     *
     * @return list<array<string,mixed>>
     */
    public static function timeline(ProcessInstance $i, User $viewer, ?array $hiddenKeys = null): array
    {
        $hiddenKeys ??= StageVisibility::hiddenKeys($viewer, $i);
        $hiddenLinks = $hiddenKeys === [] ? [] : InstanceLink::where('parent_instance_id', $i->id)->whereIn('stage_key', $hiddenKeys)->pluck('id')->all();
        $events = [];
        $blocks = collect(self::children($i, $viewer, $hiddenKeys))->keyBy('linkId');
        foreach (AuditEvent::where('process_instance_id', $i->id)->whereIn('action', ['call_flow.started', 'call_flow.finished', 'call_flow.child_cancelled'])->orderBy('occurred_at')->get() as $e) {
            if (in_array($e->entity_id, $hiddenLinks, true)) {
                continue;
            }
            $d = (array) $e->data;
            $block = $blocks[$e->entity_id] ?? null;
            $number = $d['childNumber'] ?? ($block['child']['number'] ?? '');
            [$title, $detail] = match ($e->action) {
                'call_flow.started' => ['Chamou o fluxo «'.($d['childFlowName'] ?? '').'»', 'Solicitação filha '.$number.($d['wait'] ?? true ? ' · a etapa espera ela terminar' : ' · segue sem esperar')],
                'call_flow.finished' => ['Solicitação filha '.$number.' concluída', 'Etapa «'.($d['stageName'] ?? '').'»'.(($d['outputs'] ?? []) ? ' · trouxe '.count($d['outputs']).' campo(s)' : '')],
                default => ['Solicitação filha '.$number.' cancelada', 'Etapa «'.($d['stageName'] ?? '').'» espera uma providência'],
            };
            $events[] = ['at' => $e->occurred_at->toIso8601String(), 'type' => $e->action, 'title' => $title, 'detail' => $detail, 'child' => $block['child'] ?? null];
        }
        if ($origin = self::parent($i, $viewer)) {
            $events[] = ['at' => $i->started_at->toIso8601String(), 'type' => 'call_flow.parent', 'title' => 'Solicitação aberta por chamada de fluxo', 'detail' => $origin['number'].' · '.$origin['flowName'], 'parent' => $origin];
        }

        return $events;
    }

    /** Campos que a mãe enviou na abertura da filha, com o rótulo do formulário. @return list<array{key:string,label:string,value:mixed}> */
    private static function sentData(ProcessInstance $child): array
    {
        $opening = FlowGraph::load($child->definitionVersion)->openingStage();
        $labels = [];
        foreach (FormioSchema::dataComponents((array) ($opening?->form?->schema['components'] ?? [])) as $c) {
            $labels[$c['key']] = (string) ($c['label'] ?? $c['key']);
        }
        $out = [];
        foreach ((array) $child->data as $key => $value) {
            if (isset($labels[$key]) && is_scalar($value)) {
                $out[] = ['key' => (string) $key, 'label' => $labels[$key], 'value' => $value];
            }
        }

        return $out;
    }
}
