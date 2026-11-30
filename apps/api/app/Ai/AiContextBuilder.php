<?php

namespace App\Ai;

use App\Flow\AssignmentRule;
use App\Flow\FlowGraph;
use App\Forms\FormioSchema;
use App\Models\BpmGroup;
use App\Models\DefinitionVersionEvent;
use App\Models\ProcessDefinitionVersion;

/**
 * O que vai ao provedor (ADR-0030, RN-17): só a definição do rascunho (etapas, rotas, nomes de grupos e campos dos
 * formulários). Nunca solicitações, respostas de formulário, anexos, dados de pessoas, e-mails ou segredos.
 */
final class AiContextBuilder
{
    /** Revisão do rascunho: a última alteração real (registros de edição assumida/liberada não contam). */
    public static function revision(ProcessDefinitionVersion $version): int
    {
        return (int) DefinitionVersionEvent::where('definition_version_id', $version->id)->where('area', '!=', DefinitionVersionEvent::AREA_EDIT)->max('seq');
    }

    /** @return array<string,mixed> */
    public function build(ProcessDefinitionVersion $version): array
    {
        $graph = FlowGraph::load($version);
        $keyById = [];
        $stages = [];
        foreach ($graph->ordered() as $s) {
            $keyById[$s->id] = $s->stage_key;
            $fields = [];
            if ($s->form) {
                foreach (FormioSchema::dataComponents((array) ($s->form->schema['components'] ?? [])) as $c) {
                    $fields[] = ['key' => $c['key'], 'label' => (string) ($c['label'] ?? $c['key']), 'type' => $c['type'], 'required' => (bool) ($c['validate']['required'] ?? false),
                        'description' => (string) ($c['description'] ?? ''), 'placeholder' => (string) ($c['placeholder'] ?? '')];
                }
            }
            $stages[] = [
                'key' => $s->stage_key, 'name' => $s->name, 'description' => (string) ($s->description ?? ''), 'type' => $s->stage_type, 'group' => $s->lane,
                'assignment' => AssignmentRule::of($s)['mode'] ?? AssignmentRule::GROUP, 'fields' => $fields,
            ];
        }
        $routes = [];
        foreach ($graph->transitions as $t) {
            $routes[] = [
                'from' => $keyById[$t->source_stage_id] ?? null, 'to' => $keyById[$t->target_stage_id] ?? null, 'label' => $t->label,
                'condition' => $t->condition, 'default' => (bool) $t->is_default,
            ];
        }

        return [
            'flow' => ['name' => $version->catalog->name ?? null],
            'stages' => $stages,
            'routes' => $routes,
            'groups' => BpmGroup::orderBy('key')->get(['key', 'name'])->map(fn ($g) => ['key' => $g->key, 'name' => $g->name])->all(),
        ];
    }
}
