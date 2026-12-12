<?php

namespace App\Ai;

use App\Approval\MultiApproval;
use App\Decision\DecisionTableService;
use App\Flow\AssignmentRule;
use App\Flow\FlowCatalogService;
use App\Flow\FlowGraph;
use App\Flow\FormSchemaService;
use App\Flow\StageService;
use App\Forms\FormioBuilder;
use App\Forms\FormioSchema;
use App\Models\BpmGroup;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion as Stage;
use App\Models\User;
use App\Packages\FormPackages;
use App\Support\ApiProblem;

/**
 * Aplica os itens selecionados de uma proposta pelos serviços do editor (ADR-0030). Deve rodar dentro de
 * DraftHistory::capture: qualquer erro desfaz tudo (nenhuma aplicação parcial) e o evento do histórico é um só.
 */
final class AiProposalApplier
{
    public function __construct(private readonly StageService $stages, private readonly FormSchemaService $forms, private readonly FlowCatalogService $catalogs) {}

    /**
     * @param  list<array<string,mixed>>  $ops  operações normalizadas dos itens selecionados, na ordem da proposta
     * @return list<string> ids das regras de decisão criadas (B15), para a conversa guardar no `applied`
     */
    public function apply(ProcessDefinitionVersion $version, User $user, array $ops): array
    {
        /** @var array<string,string> ref provisória → chave real da etapa */
        $refs = [];
        $resolve = function (?string $key) use (&$refs): ?string {
            if ($key === null || ! str_starts_with($key, 'new:')) {
                return $key;
            }

            return $refs[$key] ?? throw ApiProblem::validation(['proposal' => ['A proposta cita uma etapa nova que não foi aplicada.']]);
        };

        // B15: as regras novas nascem antes de quem as referencia; a criação é do serviço do editor e a
        // regra é um objeto próprio — o Desfazer do rascunho não a desfaz (por isso o item vem desmarcado)
        $tables = [];
        $createdTables = [];
        foreach ($ops as $op) {
            if ($op['op'] !== 'create_decision_table') {
                continue;
            }
            $payload = array_intersect_key($op, array_flip(['name', 'description', 'inputs', 'output', 'rows']));
            $payload['defaultRow'] = ['result' => $op['defaultResult']];
            $created = app(DecisionTableService::class)->create($payload, $user);
            $tables[$op['ref']] = $created->id;
            $createdTables[] = $created->id;
        }
        $resolveTable = function (array $assignment) use ($tables): array {
            $id = $assignment['decisionTableId'] ?? null;
            if (is_string($id) && str_starts_with($id, 'table:')) {
                $assignment['decisionTableId'] = $tables[$id] ?? throw ApiProblem::validation(['proposal' => ['A regra criada nesta proposta não foi aplicada.']]);
            }

            return $assignment;
        };

        foreach ($ops as $op) {
            if ($op['op'] !== 'add_stage') {
                continue;
            }
            $stage = $this->stages->add($version, $op['type'], $resolve($op['after'] ?? null), $op['name'], $user);
            $refs[$op['ref']] = $stage->stage_key;
            if (! empty($op['assignment'])) {
                $stage = $this->assign($stage, $resolveTable((array) $op['assignment']), $user);
            }
            $this->extras($stage, $op, $user);
        }
        foreach ($ops as $op) {
            if ($op['op'] === 'set_flow_info') {
                // dados do fluxo ficam no catálogo, fora do histórico do rascunho; a mesma auditoria do PATCH /flows/{key}
                $this->catalogs->update($version->catalog, array_intersect_key($op, ['description' => 1, 'icon' => 1]));
            } elseif ($op['op'] === 'set_assignee') {
                $this->assign($this->stage($version, $resolve($op['stage'])), $resolveTable($op), $user);
            } elseif ($op['op'] === 'set_gateway_decision') {
                $resolved = $resolveTable($op);
                $this->merge($this->stage($version, $resolve($op['stage'])), ['decision' => ['mode' => 'decision_table', 'decisionTableId' => $resolved['decisionTableId'], 'inputs' => (array) $op['inputs']]], $user);
            } elseif ($op['op'] === 'set_stage_visibility') {
                $this->merge($this->stage($version, $resolve($op['stage'])), ['visibility' => $op['visibility']], $user);
            } elseif ($op['op'] === 'add_form_field') {
                $this->addField($this->stage($version, $resolve($op['stage'])), $op['field'] + (isset($op['parent']) ? ['parent' => $op['parent']] : []), $user);
            } elseif ($op['op'] === 'add_lookup_field') {
                $this->addLookupField($this->stage($version, $resolve($op['stage'])), $op, $user);
            } elseif ($op['op'] === 'use_form_package') {
                $this->addPackage($this->stage($version, $resolve($op['stage'])), (string) $op['package'], $user);
            } elseif ($op['op'] === 'update_form_field') {
                $this->updateField($this->stage($version, $op['stage']), $op, $user);
            } elseif ($op['op'] === 'rename_stage') {
                $this->stages->update($this->stage($version, $op['stage']), array_intersect_key($op, ['name' => 1, 'description' => 1]), $user);
            } elseif ($op['op'] === 'set_stage_sla') {
                $this->sla($this->stage($version, $resolve($op['stage'])), $op, $user);
            } elseif ($op['op'] === 'set_stage_return') {
                $this->merge($this->stage($version, $resolve($op['stage'])), ['allowReturn' => $op['allowReturn'] === true], $user);
            } elseif ($op['op'] === 'set_stage_notification') {
                $this->notification($this->stage($version, $resolve($op['stage'])), $op, $user);
            } elseif ($op['op'] === 'set_multi_approval') {
                $this->multiApproval($this->stage($version, $resolve($op['stage'])), $op, $user);
            }
        }
        // B16: o layout reorganiza o formulário depois que os campos novos (e os blocos) já entraram
        foreach ($ops as $op) {
            if ($op['op'] === 'layout_form') {
                $this->layoutForm($this->stage($version, $resolve($op['stage'])), $op, $user);
            }
        }
        $this->routes($version, $ops, $resolve, $user);
        foreach ($ops as $op) {
            if ($op['op'] === 'remove_form_field') {
                $this->removeField($this->stage($version, $op['stage']), (string) $op['key'], $user);
            }
        }
        foreach ($ops as $op) {
            if ($op['op'] === 'remove_stage') {
                // as rotas da etapa são reconectadas pelo serviço (predecessores → sucessor, mantendo as condições)
                $this->stages->delete($this->stage($version, $op['stage']), $user);
            }
        }

        return $createdTables;
    }

    /** Tira um campo do formulário (em qualquer nível, inclusive dentro de um repetidor) e salva pelo mesmo caminho do editor. */
    private function removeField(Stage $stage, string $key, User $user): void
    {
        $form = $stage->form ?? throw ApiProblem::validation(['proposal' => ['A etapa "'.$stage->name.'" não tem formulário.']]);
        $schema = (array) $form->schema;
        $components = (array) ($schema['components'] ?? []);
        if (! $this->dropComponent($components, $key)) {
            throw ApiProblem::validation(['proposal' => ['O campo "'.$key.'" não existe mais na etapa "'.$stage->name.'".']]);
        }
        $schema['components'] = $components;
        $this->forms->save($form, $schema, null, $user);
    }

    /** @param list<array<string,mixed>> $components */
    private function dropComponent(array &$components, string $key): bool
    {
        foreach ($components as $i => $c) {
            $type = $c['type'] ?? '';
            if (($c['key'] ?? null) === $key && in_array($type, FormioSchema::INPUTS, true)) {
                array_splice($components, $i, 1);

                return true;
            }
            if ($type === 'columns') {
                foreach ((array) ($c['columns'] ?? []) as $j => $col) {
                    $inner = (array) ($col['components'] ?? []);
                    if ($this->dropComponent($inner, $key)) {
                        $components[$i]['columns'][$j]['components'] = $inner;

                        return true;
                    }
                }
            } elseif (in_array($type, [...FormioSchema::LAYOUT, 'datagrid'], true)) {
                $inner = (array) ($c['components'] ?? []);
                if ($this->dropComponent($inner, $key)) {
                    $components[$i]['components'] = $inner;

                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Acrescenta um campo dentro de um repetidor existente (em qualquer nível do formulário).
     *
     * @param  list<array<string,mixed>>  $components
     * @param  array<string,mixed>  $child
     */
    private function insertIntoGrid(array &$components, string $parent, array $child): bool
    {
        foreach ($components as $i => $c) {
            $type = $c['type'] ?? '';
            if ($type === 'datagrid' && ($c['key'] ?? null) === $parent) {
                $components[$i]['components'] = [...(array) ($c['components'] ?? []), $child];

                return true;
            }
            if ($type === 'columns') {
                foreach ((array) ($c['columns'] ?? []) as $j => $col) {
                    $inner = (array) ($col['components'] ?? []);
                    if ($this->insertIntoGrid($inner, $parent, $child)) {
                        $components[$i]['columns'][$j]['components'] = $inner;

                        return true;
                    }
                }
            } elseif (in_array($type, FormioSchema::LAYOUT, true)) {
                $inner = (array) ($c['components'] ?? []);
                if ($this->insertIntoGrid($inner, $parent, $child)) {
                    $components[$i]['components'] = $inner;

                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Descrição, integração e espera de uma etapa recém-criada. `StageService::update` substitui a config inteira (passando pelo
     * sanitizador do tipo), então sempre se parte da config atual da etapa.
     *
     * @param  array<string,mixed>  $op
     */
    private function extras(Stage $stage, array $op, User $user): void
    {
        if (! empty($op['description'])) {
            $this->stages->update($stage, ['description' => $op['description']], $user);
        }
        if (! empty($op['operation'])) {
            $this->stages->update($stage, ['config' => [...(array) $stage->config, 'operation' => $op['operation']]], $user);
        }
        if (! empty($op['timer'])) {
            // a config de uma espera só tem o modo e a duração (ou o campo de data)
            $this->stages->update($stage, ['config' => $op['timer']], $user);
        }
        // B14: o StageService::add já criou a configuração inicial da chamada de fluxo e da aprovação; aqui vai o que a proposta pediu
        if (! empty($op['callFlow'])) {
            $this->merge($stage, ['callFlow' => $op['callFlow']], $user);
        }
        if (! empty($op['multiApproval'])) {
            $approvers = (array) ($op['multiApproval']['approvers'] ?? []);
            if (($approvers['source'] ?? null) === 'group' && is_string($approvers['group'] ?? null)) {
                $this->assertGroupsNotArchived([$approvers['group']]);
            }
            $this->merge($stage, ['multiApproval' => $op['multiApproval']], $user);
        }
    }

    /**
     * Grava chaves da configuração da etapa sem tocar nas vizinhas (prazo, lembrete, visibilidade, e-mail, devolução...), pelo mesmo
     * `StageService::update` do editor (sanitização e regras da etapa).
     *
     * @param  array<string,mixed>  $changes
     */
    private function merge(Stage $stage, array $changes, User $user): void
    {
        $this->stages->update($stage, ['config' => array_replace((array) $stage->config, $changes)], $user);
    }

    /**
     * E-mail ao responsável: liga ou desliga, troca só o que a proposta trouxe (assunto, corpo, regra de grupo) e preserva o resto,
     * inclusive o aviso na reatribuição. Sem assunto ou corpo gravado, o sanitizador usa o texto padrão.
     *
     * @param  array<string,mixed>  $op
     */
    private function notification(Stage $stage, array $op, User $user): void
    {
        $current = (array) ($stage->configValue('notifyAssignee') ?? []);
        $this->merge($stage, ['notifyAssignee' => [
            'enabled' => $op['enabled'] === true,
            'groupPolicy' => $op['groupPolicy'] ?? ($current['groupPolicy'] ?? 'members'),
            'onReassign' => (bool) ($current['onReassign'] ?? true),
            'subject' => $op['subject'] ?? ($current['subject'] ?? null),
            'body' => $op['body'] ?? ($current['body'] ?? null),
        ]], $user);
    }

    /**
     * Aprovação por várias pessoas: aplica só as propriedades que a proposta trouxe sobre a configuração atual (ou a inicial, quando a
     * tarefa ainda não é aprovação). A aprovação simples e o resto da configuração ficam como estão.
     *
     * @param  array<string,mixed>  $op
     */
    private function multiApproval(Stage $stage, array $op, User $user): void
    {
        $patch = array_intersect_key($op, array_flip(['approvers', 'mode', 'rule', 'rejectEndsNow', 'showWho', 'decisionField']));
        if (($patch['approvers']['source'] ?? null) === 'group' && is_string($patch['approvers']['group'] ?? null)) {
            $this->assertGroupsNotArchived([$patch['approvers']['group']]);
        }
        $this->merge($stage, ['multiApproval' => array_replace(MultiApproval::of($stage) ?? MultiApproval::defaults(), $patch)], $user);
    }

    /**
     * Prazo da tarefa: grava valor e unidade, remove o prazo antigo em dias (a validação recusa os dois juntos) e, se pedido, o lembrete.
     * Não toca escalonamento, ação no vencimento, plano de ação nem o resto da configuração.
     *
     * @param  array<string,mixed>  $op
     */
    private function sla(Stage $stage, array $op, User $user): void
    {
        $config = (array) $stage->config;
        unset($config['slaDays']);
        $config['slaValue'] = $op['value'];
        $config['slaUnit'] = $op['unit'];
        if (isset($op['reminders'])) {
            $config['reminders'] = [
                'enabled' => (bool) $op['reminders']['enabled'],
                'before' => ['mode' => 'percent', 'value' => (int) $op['reminders']['beforePercent']],
                'overdue' => (bool) ($config['reminders']['overdue'] ?? true),
            ];
        }
        $this->stages->update($stage, ['config' => $config], $user);
    }

    private function stage(ProcessDefinitionVersion $version, ?string $key): Stage
    {
        return Stage::where('definition_version_id', $version->id)->where('stage_key', $key)->first()
            ?? throw ApiProblem::validation(['proposal' => ['Etapa citada pela proposta não existe mais.']]);
    }

    /**
     * Atribuição nova a grupo arquivado depois da proposta montada (08): a leitura histórica continua
     * valendo, mas aplicar não pode atribuir a quem foi arquivado no meio do caminho.
     *
     * @param  list<string>  $groupKeys
     */
    private function assertGroupsNotArchived(array $groupKeys): void
    {
        $archived = BpmGroup::archivedAmong($groupKeys);
        if ($archived === []) {
            return;
        }
        $group = BpmGroup::where('key', $archived[0])->firstOrFail(['name', 'archived_name']);
        $name = $group->archived_name ?? $group->name;
        throw ApiProblem::validation(['proposal' => ['O grupo "'.$name.'" foi arquivado depois que a proposta foi montada e não pode receber atribuição nova.']]);
    }

    /**
     * Grava a regra completa de "Quem executa" via `StageService::update` (que passa por `AssignmentRule::normalize`). Quando o
     * modo continua o mesmo, preserva `excludeFields` e `requiredUnless`; mudar de modo troca a regra inteira; modo `group`
     * remove `config.assignment` e grava `lane`.
     *
     * @param  array<string,mixed>  $assignment
     */
    private function assign(Stage $stage, array $assignment, User $user): Stage
    {
        $groupKeys = array_filter([
            $assignment['group'] ?? null,
            $assignment['fallbackGroup'] ?? null,
            ...array_map(fn ($g) => is_string($g) ? $g : null, array_values((array) ($assignment['resultGroupMap'] ?? []))),
        ], fn ($g) => is_string($g) && $g !== '');
        $this->assertGroupsNotArchived(array_values(array_unique($groupKeys)));
        $config = (array) $stage->config;
        $mode = (string) ($assignment['mode'] ?? 'group');
        if ($mode === AssignmentRule::GROUP) {
            unset($config['assignment']);
            $this->stages->update($stage, ['lane' => $assignment['group'] ?? null, 'config' => $config], $user);

            return $stage->fresh();
        }
        $existing = AssignmentRule::of($stage);
        $rule = $assignment;
        unset($rule['op'], $rule['stage'], $rule['group']);
        if ($existing !== null && $existing['mode'] === $mode) {
            if (! empty($existing['excludeFields']) && $mode !== AssignmentRule::REQUESTER) {
                $rule['excludeFields'] = $existing['excludeFields'];
            }
            if (! empty($existing['requiredUnless']) && $mode === AssignmentRule::FIELD) {
                $rule['requiredUnless'] = $existing['requiredUnless'];
            }
        }
        $config['assignment'] = AssignmentRule::normalize($rule);
        $this->stages->update($stage, ['config' => $config], $user);

        return $stage->fresh();
    }

    /** @param array<string,mixed> $field campo normalizado (chave, rótulo, tipo e as propriedades do tipo), com `parent` quando entra num repetidor */
    private function addField(Stage $stage, array $field, User $user): void
    {
        $form = $stage->form ?? throw ApiProblem::validation(['proposal' => ['A etapa "'.$stage->name.'" não tem formulário.']]);
        $component = AiFieldSpec::component($field);
        $schema = (array) $form->schema;
        if (! empty($field['parent'])) {
            // dentro de um repetidor que já existe
            $components = (array) ($schema['components'] ?? []);
            if (! $this->insertIntoGrid($components, (string) $field['parent'], $component)) {
                throw ApiProblem::validation(['proposal' => ['A tabela "'.$field['parent'].'" não existe mais na etapa "'.$stage->name.'".']]);
            }
            $schema['components'] = $components;
        } else {
            $schema['components'] = [...(array) ($schema['components'] ?? []), $component];
        }
        $this->forms->save($form, $schema, null, $user);
    }

    /**
     * Acrescenta o bloco pronto do pacote ao fim do formulário (B16): o mesmo componente que a paleta do
     * editor insere (`FormPackages::blocks()`, espelho de `actionPlanGrid` no front). O salvamento passa
     * pelo `FormSchemaService`, como qualquer campo do editor.
     */
    private function addPackage(Stage $stage, string $package, User $user): void
    {
        $form = $stage->form ?? throw ApiProblem::validation(['proposal' => ['A etapa "'.$stage->name.'" não tem formulário.']]);
        $block = FormPackages::blocks()[$package] ?? throw ApiProblem::validation(['proposal' => ['O pacote "'.$package.'" não tem bloco pronto.']]);
        $schema = (array) $form->schema;
        $schema['components'] = [...(array) ($schema['components'] ?? []), $block];
        $this->forms->save($form, $schema, null, $user);
    }

    /**
     * Acrescenta o campo de consulta externa (B16) montado como o editor faz (`FormioBuilder::lookup`):
     * fonte e mapa de preenchimento já validados na proposta.
     *
     * @param  array<string,mixed>  $op
     */
    private function addLookupField(Stage $stage, array $op, User $user): void
    {
        $form = $stage->form ?? throw ApiProblem::validation(['proposal' => ['A etapa "'.$stage->name.'" não tem formulário.']]);
        $component = FormioBuilder::lookup(
            (string) $op['field']['key'],
            (string) $op['field']['label'],
            (string) $op['source'],
            (array) $op['fill'],
            ['required' => (bool) ($op['field']['required'] ?? false)],
        );
        $schema = (array) $form->schema;
        $schema['components'] = [...(array) ($schema['components'] ?? []), $component];
        $this->forms->save($form, $schema, null, $user);
    }

    /**
     * Reorganiza o formulário em painéis por seção (B16): move os componentes existentes (idênticos ao
     * original, só muda a posição), sem tocar em nenhum campo. Os não citados vão para o fim, na ordem
     * atual, junto com os componentes estáticos.
     *
     * @param  array<string,mixed>  $op
     */
    private function layoutForm(Stage $stage, array $op, User $user): void
    {
        $form = $stage->form ?? throw ApiProblem::validation(['proposal' => ['A etapa "'.$stage->name.'" não tem formulário.']]);
        $schema = (array) $form->schema;
        $leaves = [];
        $this->flattenLeaves((array) ($schema['components'] ?? []), $leaves);
        $byKey = [];
        $usedKeys = [];
        foreach ($leaves as $leaf) {
            if (isset($leaf['key'])) {
                $usedKeys[(string) $leaf['key']] = true;
            }
            if (in_array($leaf['type'] ?? '', FormioSchema::INPUTS, true) && isset($leaf['key'])) {
                $byKey[(string) $leaf['key']] = $leaf;
            }
        }
        $cited = [];
        $components = [];
        foreach ((array) $op['sections'] as $section) {
            $picked = [];
            foreach ((array) $section['fieldKeys'] as $key) {
                $component = $byKey[$key] ?? throw ApiProblem::validation(['proposal' => ['O campo "'.$key.'" não existe mais na etapa "'.$stage->name.'".']]);
                $picked[] = $component;
                $cited[$key] = true;
            }
            $columns = (int) ($section['columns'] ?? 1);
            $inner = $columns > 1 ? [FormioBuilder::columns(self::splitColumns($picked, $columns))] : $picked;
            $title = (string) ($section['title'] ?? '');
            $panelKey = 'panel_'.substr(md5($title), 0, 8);
            for ($n = 2, $base = $panelKey; isset($usedKeys[$panelKey]); $n++) {
                $panelKey = $base.'_'.$n;
            }
            $usedKeys[$panelKey] = true;
            $components[] = FormioBuilder::panel($title, $inner, ['key' => $panelKey]);
        }
        foreach ($leaves as $leaf) {
            $key = $leaf['key'] ?? null;
            if ($key === null || ! isset($cited[$key])) {
                $components[] = $leaf;
            }
        }
        $schema['components'] = $components;
        $this->forms->save($form, $schema, null, $user);
    }

    /**
     * Folhas do formulário em ordem de documento: desce nos contêineres de layout, não desce no repetidor
     * (a tabela inteira é uma folha; as colunas dela vivem em escopo próprio).
     *
     * @param  list<array<string,mixed>>  $components
     * @param  list<array<string,mixed>>  $leaves
     */
    private function flattenLeaves(array $components, array &$leaves): void
    {
        foreach ($components as $c) {
            $type = (string) ($c['type'] ?? '');
            if ($type === 'columns') {
                foreach ((array) ($c['columns'] ?? []) as $col) {
                    $this->flattenLeaves((array) ($col['components'] ?? []), $leaves);
                }
            } elseif (in_array($type, FormioSchema::LAYOUT, true)) {
                $this->flattenLeaves(FormioSchema::children($c), $leaves);
            } else {
                $leaves[] = $c;
            }
        }
    }

    /**
     * Divide os campos em `columns` grupos sequenciais e equilibrados (a ordem de leitura é preservada).
     *
     * @param  list<array<string,mixed>>  $components
     * @return list<list<array<string,mixed>>>
     */
    private static function splitColumns(array $components, int $columns): array
    {
        $perColumn = max(1, (int) ceil(count($components) / $columns));
        $cols = array_chunk($components, $perColumn);
        while (count($cols) < $columns) {
            $cols[] = [];
        }

        return array_slice($cols, 0, $columns);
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
                $validate = (array) ($c['validate'] ?? []);
                if (array_key_exists('required', $op)) {
                    $validate['required'] = $op['required'];
                }
                foreach (['minLength', 'maxLength', 'min', 'max'] as $limit) {
                    if (array_key_exists($limit, $op)) {
                        if ($op[$limit] === null) {
                            unset($validate[$limit]);
                        } else {
                            $validate[$limit] = $op[$limit];
                        }
                    }
                }
                if ($validate !== (array) ($c['validate'] ?? [])) {
                    $components[$i]['validate'] = $validate;
                }
                if (array_key_exists('options', $op)) {
                    $list = array_map(fn ($o) => ['label' => $o['label'], 'value' => $o['value']], (array) $op['options']);
                    if ($type === 'select') {
                        $components[$i]['data'] = [...(array) ($c['data'] ?? []), 'values' => $list];
                    } else {
                        $components[$i]['values'] = $list;
                    }
                }
                if (array_key_exists('visible', $op)) {
                    if ($op['visible'] === null) {
                        unset($components[$i]['conditional']);
                    } else {
                        $components[$i]['conditional'] = AiFieldSpec::conditional((array) $op['visible']);
                    }
                }
                if (array_key_exists('calculation', $op)) {
                    if ($op['calculation'] === null) {
                        unset($components[$i]['calculation']);
                        $components[$i]['disabled'] = false;
                    } else {
                        $components[$i]['calculation'] = $op['calculation'];
                        $components[$i]['disabled'] = true;
                        $components[$i]['validate'] = [...(array) ($components[$i]['validate'] ?? []), 'required' => false];
                    }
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
            } elseif (in_array($type, [...FormioSchema::LAYOUT, 'datagrid'], true)) {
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
