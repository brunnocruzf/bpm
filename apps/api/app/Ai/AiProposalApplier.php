<?php

namespace App\Ai;

use App\Flow\FlowGraph;
use App\Flow\FormSchemaService;
use App\Flow\StageService;
use App\Forms\FormioBuilder;
use App\Forms\FormioSchema;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion as Stage;
use App\Models\User;
use App\Support\ApiProblem;

/**
 * Aplica os itens selecionados de uma proposta pelos serviços do editor (ADR-0030). Deve rodar dentro de
 * DraftHistory::capture: qualquer erro desfaz tudo (nenhuma aplicação parcial) e o evento do histórico é um só.
 */
final class AiProposalApplier
{
    public function __construct(private readonly StageService $stages, private readonly FormSchemaService $forms) {}

    /**
     * @param  list<array<string,mixed>>  $ops  operações normalizadas dos itens selecionados, na ordem da proposta
     */
    public function apply(ProcessDefinitionVersion $version, User $user, array $ops): void
    {
        /** @var array<string,string> ref provisória → chave real da etapa */
        $refs = [];
        $resolve = function (?string $key) use (&$refs): ?string {
            if ($key === null || ! str_starts_with($key, 'new:')) {
                return $key;
            }

            return $refs[$key] ?? throw ApiProblem::validation(['proposal' => ['A proposta cita uma etapa nova que não foi aplicada.']]);
        };

        foreach ($ops as $op) {
            if ($op['op'] !== 'add_stage') {
                continue;
            }
            $stage = $this->stages->add($version, $op['type'], $resolve($op['after'] ?? null), $op['name'], $user);
            $refs[$op['ref']] = $stage->stage_key;
            if (! empty($op['assignment'])) {
                $this->assign($stage, $op['assignment']['mode'], $op['assignment']['group'] ?? null, $user);
            }
        }
        foreach ($ops as $op) {
            if ($op['op'] === 'set_assignee') {
                $this->assign($this->stage($version, $resolve($op['stage'])), $op['mode'], $op['group'] ?? null, $user);
            } elseif ($op['op'] === 'add_form_field') {
                $this->addField($this->stage($version, $resolve($op['stage'])), $op['field'], $user);
            } elseif ($op['op'] === 'update_form_field') {
                $this->updateField($this->stage($version, $op['stage']), $op, $user);
            } elseif ($op['op'] === 'rename_stage') {
                $this->stages->update($this->stage($version, $op['stage']), array_intersect_key($op, ['name' => 1, 'description' => 1]), $user);
            }
        }
        $this->routes($version, $ops, $resolve, $user);
    }

    private function stage(ProcessDefinitionVersion $version, ?string $key): Stage
    {
        return Stage::where('definition_version_id', $version->id)->where('stage_key', $key)->first()
            ?? throw ApiProblem::validation(['proposal' => ['Etapa citada pela proposta não existe mais.']]);
    }

    private function assign(Stage $stage, string $mode, ?string $group, User $user): void
    {
        $config = (array) $stage->config;
        if ($mode === 'group') {
            unset($config['assignment']);
            $this->stages->update($stage, ['lane' => $group, 'config' => $config], $user);

            return;
        }
        $config['assignment'] = ['mode' => $mode];
        $this->stages->update($stage, ['config' => $config], $user);
    }

    /** @param array{key:string,label:string,type:string,required:bool} $field */
    private function addField(Stage $stage, array $field, User $user): void
    {
        $form = $stage->form ?? throw ApiProblem::validation(['proposal' => ['A etapa "'.$stage->name.'" não tem formulário.']]);
        $o = ['required' => $field['required']];
        $component = match ($field['type']) {
            'textarea' => FormioBuilder::textarea($field['key'], $field['label'], $o),
            'number' => FormioBuilder::number($field['key'], $field['label'], $o),
            'checkbox' => FormioBuilder::checkbox($field['key'], $field['label'], $o),
            'datetime' => FormioBuilder::date($field['key'], $field['label'], $o),
            'email' => ['type' => 'email', 'key' => $field['key'], 'label' => $field['label'], 'input' => true, 'tableView' => true, 'validate' => ['required' => $field['required']]],
            default => FormioBuilder::text($field['key'], $field['label'], $o),
        };
        $schema = (array) $form->schema;
        $schema['components'] = [...(array) ($schema['components'] ?? []), $component];
        $this->forms->save($form, $schema, null, $user);
    }

    /**
     * Muda só rótulo, ajuda, exemplo e obrigatoriedade do campo existente; o resto do componente (chave, tipo, validações) fica intacto e o
     * schema segue pelo sanitizador do FormSchemaService, como qualquer salvamento do editor.
     *
     * @param  array<string,mixed>  $op
     */
    private function updateField(Stage $stage, array $op, User $user): void
    {
        $form = $stage->form ?? throw ApiProblem::validation(['proposal' => ['A etapa "'.$stage->name.'" não tem formulário.']]);
        $schema = (array) $form->schema;
        $components = (array) ($schema['components'] ?? []);
        if (! $this->patch($components, (string) $op['key'], $op)) {
            throw ApiProblem::validation(['proposal' => ['O campo "'.$op['key'].'" não existe mais na etapa "'.$stage->name.'".']]);
        }
        $schema['components'] = $components;
        $this->forms->save($form, $schema, null, $user);
    }

    /**
     * @param  list<array<string,mixed>>  $components
     * @param  array<string,mixed>  $op
     */
    private function patch(array &$components, string $key, array $op): bool
    {
        foreach ($components as $i => $c) {
            $type = $c['type'] ?? '';
            if (($c['key'] ?? null) === $key && in_array($type, FormioSchema::INPUTS, true)) {
                foreach (['label', 'description', 'placeholder'] as $prop) {
                    if (array_key_exists($prop, $op)) {
                        $components[$i][$prop] = $op[$prop];
                    }
                }
                if (array_key_exists('required', $op)) {
                    $components[$i]['validate'] = [...(array) ($c['validate'] ?? []), 'required' => $op['required']];
                }

                return true;
            }
            if ($type === 'columns') {
                foreach ((array) ($c['columns'] ?? []) as $j => $col) {
                    $inner = (array) ($col['components'] ?? []);
                    if ($this->patch($inner, $key, $op)) {
                        $components[$i]['columns'][$j]['components'] = $inner;

                        return true;
                    }
                }
            } elseif (in_array($type, FormioSchema::LAYOUT, true)) {
                $inner = (array) ($c['components'] ?? []);
                if ($this->patch($inner, $key, $op)) {
                    $components[$i]['components'] = $inner;

                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<array<string,mixed>>  $ops
     * @param  callable(?string):?string  $resolve
     */
    private function routes(ProcessDefinitionVersion $version, array $ops, callable $resolve, User $user): void
    {
        $changes = [];
        foreach ($ops as $op) {
            if (in_array($op['op'], ['set_route', 'remove_route'], true)) {
                $changes[$resolve($op['from'])][] = $op;
            }
        }
        foreach ($changes as $fromKey => $list) {
            $graph = FlowGraph::load($version);
            $from = $graph->byKey((string) $fromKey) ?? throw ApiProblem::validation(['proposal' => ['Etapa de origem não existe mais.']]);
            $keyById = [];
            foreach ($graph->stages as $s) {
                $keyById[$s->id] = $s->stage_key;
            }
            $items = [];
            foreach ($graph->out[$from->id] as $t) {
                $items[$keyById[$t->target_stage_id]] = ['target' => $keyById[$t->target_stage_id], 'condition' => $t->condition, 'isDefault' => (bool) $t->is_default, 'label' => $t->label];
            }
            foreach ($list as $op) {
                $target = $resolve($op['to']);
                if ($op['op'] === 'remove_route') {
                    unset($items[$target]);

                    continue;
                }
                if (! $from->isGateway()) {
                    $items = []; // uma tarefa tem um único próximo passo: a rota nova substitui a anterior
                }
                $items[$target] = ['target' => $target, 'condition' => $op['condition'], 'isDefault' => (bool) $op['default'], 'label' => $op['label']];
            }
            $this->stages->setTransitions($from, array_values($items), $user);
        }
    }
}
