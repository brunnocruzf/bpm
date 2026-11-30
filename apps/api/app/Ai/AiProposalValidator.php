<?php

namespace App\Ai;

use App\Flow\ConditionCompiler;
use App\Forms\FormioSchema;
use InvalidArgumentException;

/**
 * Valida o documento de operações do provedor (ADR-0030) contra a definição do rascunho e o transforma nos itens da
 * proposta. Tudo ou nada: qualquer referência a etapa, campo, operador, grupo ou tipo inexistente recusa a proposta inteira.
 * Nunca executa texto livre: só as operações da lista fechada abaixo.
 */
final class AiProposalValidator
{
    public const OPS = ['add_stage', 'set_route', 'remove_route', 'set_assignee', 'add_form_field', 'update_form_field', 'rename_stage', 'note'];

    private const STAGE_TYPES = ['user_task', 'exclusive_gateway', 'parallel_gateway', 'end'];

    private const MODES = ['group', 'requester', 'requester_manager'];

    private const FIELD_TYPES = ['textfield', 'textarea', 'number', 'email', 'checkbox', 'datetime'];

    private const MODE_NAMES = ['requester' => 'Quem abriu a solicitação', 'requester_manager' => 'Gestor de quem abriu'];

    private const MAX_OPERATIONS = 25;

    /** @var array<string,array{name:string,description?:string,new?:true,type:string,group:?string,assignment:string,fields:list<array<string,mixed>>}> chave (ou ref) → etapa */
    private array $stages = [];

    /** @var array<string,string> */
    private array $groups = [];

    /** @var array<string,string> ref → id do item que a cria */
    private array $refItem = [];

    /** @var array<string,string> campo → rótulo (para descrever condições) */
    private array $fieldLabels = [];

    /** @var list<array{from:?string,to:?string,label:?string,condition:?array,default:bool}> */
    private array $routes = [];

    /**
     * @param  list<mixed>  $operations
     * @param  array<string,mixed>  $context  AiContextBuilder::build
     * @return list<array<string,mixed>> itens da proposta (com `op` normalizada e `dependsOn`)
     *
     * @throws AiProposalRejected
     */
    public function validate(array $operations, array $context): array
    {
        if ($operations === []) {
            throw new AiProposalRejected('invalid', 'A resposta não trouxe nenhuma mudança.');
        }
        if (count($operations) > self::MAX_OPERATIONS) {
            throw new AiProposalRejected('invalid', 'A proposta tem mudanças demais para revisar de uma vez.');
        }
        $this->load($context);
        foreach ($operations as $op) {
            if (! is_array($op) || ! in_array($op['op'] ?? null, self::OPS, true)) {
                throw new AiProposalRejected('unsupported', 'A resposta pede algo que o agente não faz.');
            }
        }
        // referências provisórias primeiro: uma rota ou campo pode citar uma etapa criada mais adiante na lista
        foreach ($operations as $i => $op) {
            if ($op['op'] === 'add_stage') {
                $this->declareStage($op, 'i'.($i + 1));
            }
        }
        $items = [];
        foreach ($operations as $i => $op) {
            $item = match ($op['op']) {
                'add_stage' => $this->stageItem($op),
                'set_route' => $this->routeItem($op),
                'remove_route' => $this->removeRouteItem($op),
                'set_assignee' => $this->assigneeItem($op),
                'update_form_field' => $this->updateFieldItem($op),
                'rename_stage' => $this->renameStageItem($op),
                'add_form_field' => $this->fieldItem($op),
                default => $this->textItem($op),
            };
            $items[] = ['id' => 'i'.($i + 1), 'selected' => true, 'pending' => [], ...$item];
        }
        // decisão nova só fica completa com condição nas saídas: sem item `condition` partindo dela, avisa antes de aplicar
        foreach ($items as $n => $item) {
            if ($item['type'] === 'stage' && $item['preview']['kind'] === 'exclusive_gateway'
                && ! collect($items)->contains(fn ($o) => $o['type'] === 'condition' && $o['preview']['stageKey'] === $item['preview']['stageKey'])) {
                $items[$n]['pending'][] = 'Defina a condição de cada saída da decisão.';
            }
        }

        return $items;
    }

    /** @param array<string,mixed> $context */
    private function load(array $context): void
    {
        foreach ($context['groups'] ?? [] as $g) {
            $this->groups[$g['key']] = $g['name'];
        }
        foreach ($context['stages'] ?? [] as $s) {
            $this->stages[$s['key']] = ['description' => $s['description'] ?? '', 'name' => $s['name'], 'type' => $s['type'], 'group' => $s['group'], 'assignment' => $s['assignment'], 'fields' => $s['fields']];
            foreach ($s['fields'] as $f) {
                $this->fieldLabels[$f['key']] = $f['label'];
            }
        }
        $this->routes = $context['routes'] ?? [];
    }

    /** @param array<string,mixed> $op */
    private function declareStage(array $op, string $itemId): void
    {
        $ref = $op['ref'] ?? null;
        if (! is_string($ref) || ! preg_match('/^new:\d{1,3}$/', $ref) || isset($this->stages[$ref])) {
            throw new AiProposalRejected('invalid', 'Etapa nova com referência inválida ou repetida.');
        }
        $name = is_string($op['name'] ?? null) ? trim($op['name']) : '';
        if ($name === '' || mb_strlen($name) > 120) {
            throw new AiProposalRejected('invalid', 'Etapa nova sem nome válido.');
        }
        if (! in_array($op['type'] ?? null, self::STAGE_TYPES, true)) {
            throw new AiProposalRejected('invalid', 'Tipo de etapa que o editor não oferece.');
        }
        $this->stages[$ref] = ['new' => true, 'name' => $name, 'type' => $op['type'], 'group' => null, 'assignment' => 'group', 'fields' => []];
        $this->refItem[$ref] = $itemId;
    }

    private function stage(mixed $key, string $what = 'Etapa'): array
    {
        if (! is_string($key) || ! isset($this->stages[$key])) {
            throw new AiProposalRejected('invalid', $what.' inexistente no rascunho.');
        }

        return $this->stages[$key];
    }

    /** @return list<string> */
    private function deps(string ...$keys): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($k) => $this->refItem[$k] ?? null, $keys))));
    }

    /**
     * @param  array<string,mixed>  $assignment
     * @return array{kind:string,name:?string,key?:string}
     */
    private function assignee(array $assignment, string $stageType): array
    {
        $mode = $assignment['mode'] ?? 'group';
        if (! in_array($mode, self::MODES, true)) {
            throw new AiProposalRejected('invalid', 'Modo de "Quem executa" inexistente.');
        }
        if ($stageType !== 'user_task') {
            throw new AiProposalRejected('invalid', 'Só tarefas têm "Quem executa".');
        }
        if ($mode === 'group') {
            $group = $assignment['group'] ?? null;
            if (! is_string($group) || ! isset($this->groups[$group])) {
                throw new AiProposalRejected('invalid', 'Grupo inexistente: o agente não cria grupos, peça a quem administra.');
            }

            return ['kind' => 'group', 'name' => $this->groups[$group], 'key' => $group];
        }

        return ['kind' => $mode, 'name' => self::MODE_NAMES[$mode]];
    }

    /**
     * O que a pessoa ainda precisa definir depois de aplicar (o FlowValidator vai apontar): o agente nunca escolhe grupo de contingência.
     *
     * @param  array{kind:string,name:?string}|null  $assignee
     * @return list<string>
     */
    private function assigneePending(?array $assignee): array
    {
        return match (true) {
            $assignee === null => [],
            in_array($assignee['kind'], ['requester', 'requester_manager'], true) => ['Exige um grupo de contingência existente em "Quem executa".'],
            $assignee['name'] === null => ['Defina o grupo responsável pela etapa.'],
            default => [],
        };
    }

    /**
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function stageItem(array $op): array
    {
        $ref = $op['ref'];
        $stage = $this->stages[$ref];
        $after = $op['after'] ?? null;
        if ($after !== null) {
            $afterStage = $this->stage($after, 'Etapa de referência');
            if ($afterStage['type'] === 'end') {
                throw new AiProposalRejected('invalid', 'Não dá para inserir uma etapa depois de um fim.');
            }
        }
        $assignee = null;
        if (isset($op['assignment'])) {
            $assignee = $this->assignee((array) $op['assignment'], $stage['type']);
            $this->stages[$ref]['assignment'] = $assignee['kind'];
            $this->stages[$ref]['group'] = $assignee['key'] ?? null;
        } elseif ($stage['type'] === 'user_task') {
            $assignee = ['kind' => 'group', 'name' => null];
        }
        $types = ['user_task' => 'Tarefa', 'exclusive_gateway' => 'Decisão', 'parallel_gateway' => 'Caminhos paralelos', 'end' => 'Fim'];

        return [
            'type' => 'stage', 'change' => 'new', 'label' => 'Nova etapa: "'.$stage['name'].'"', 'pending' => $this->assigneePending($assignee),
            'description' => $types[$stage['type']].($after !== null ? ' depois de "'.$this->stages[$after]['name'].'"' : '').($assignee && $assignee['name'] ? ', executada por '.$assignee['name'] : '').'.',
            'preview' => ['stageKey' => $ref, 'name' => $stage['name'], 'kind' => $stage['type'], 'afterStageKey' => $after, 'assignee' => $assignee ? ['kind' => $assignee['kind'], 'name' => $assignee['name']] : null],
            'dependsOn' => $this->deps(...array_filter([$after])), 'op' => ['op' => 'add_stage', 'ref' => $ref, 'name' => $stage['name'], 'type' => $stage['type'], 'after' => $after, 'assignment' => isset($op['assignment']) ? ['mode' => $assignee['kind'], 'group' => $assignee['key'] ?? null] : null],
        ];
    }

    /**
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function routeItem(array $op): array
    {
        $from = $this->stage($op['from'] ?? null, 'Etapa de origem');
        $to = $this->stage($op['to'] ?? null, 'Etapa de destino');
        if ($op['from'] === $op['to'] || $from['type'] === 'end' || $to['type'] === 'start') {
            throw new AiProposalRejected('invalid', 'Rota inválida entre "'.$from['name'].'" e "'.$to['name'].'".');
        }
        $label = isset($op['label']) && is_string($op['label']) ? mb_substr(trim(strip_tags($op['label'])), 0, 120) : null;
        $default = (bool) ($op['default'] ?? false);
        $condition = null;
        if (! empty($op['condition'])) {
            if ($from['type'] !== 'exclusive_gateway') {
                throw new AiProposalRejected('invalid', 'Só uma decisão pode ter condição nas saídas.');
            }
            try {
                $condition = ConditionCompiler::normalize($op['condition']);
            } catch (InvalidArgumentException $e) {
                throw new AiProposalRejected('invalid', $e->getMessage());
            }
            foreach ($condition['rules'] ?? [] as $rule) {
                if (! isset($this->fieldLabels[$rule['field']])) {
                    throw new AiProposalRejected('invalid', 'Campo inexistente na condição: '.$rule['field'].'.');
                }
            }
        }
        if ($default && $from['type'] !== 'exclusive_gateway') {
            throw new AiProposalRejected('invalid', 'Só uma decisão tem "caso contrário".');
        }
        $existing = collect($this->routes)->first(fn ($r) => $r['from'] === $op['from'] && $r['to'] === $op['to']);
        $norm = ['op' => 'set_route', 'from' => $op['from'], 'to' => $op['to'], 'label' => $label, 'condition' => $condition, 'default' => $default];
        $deps = $this->deps($op['from'], $op['to']);
        if ($condition === null && ! $default) {
            return [
                'type' => 'route', 'change' => $existing ? 'changed' : 'new', 'label' => 'Rota: "'.$from['name'].'" → "'.$to['name'].'"',
                'description' => 'Liga "'.$from['name'].'" a "'.$to['name'].'"'.($label ? ' (rótulo "'.$label.'")' : '').'.',
                'preview' => ['fromKey' => $op['from'], 'toKey' => $op['to'], 'fromName' => $from['name'], 'toName' => $to['name']], 'dependsOn' => $deps, 'op' => $norm,
            ];
        }
        $outgoing = fn (array $routes) => array_values(array_map(fn ($r) => ['label' => $r['label'] ?: ($r['default'] ? 'Caso contrário' : ConditionCompiler::describe($r['condition'], $this->fieldLabels)), 'toName' => $this->stages[$r['to']]['name'] ?? $r['to']],
            array_filter($routes, fn ($r) => $r['from'] === $op['from'])));
        $before = $outgoing($this->routes);
        $afterRoutes = array_values(array_filter($this->routes, fn ($r) => ! ($r['from'] === $op['from'] && $r['to'] === $op['to'])));
        $afterRoutes[] = ['from' => $op['from'], 'to' => $op['to'], 'label' => $label, 'condition' => $condition, 'default' => $default];

        return [
            'type' => 'condition', 'change' => $existing ? 'changed' : 'new', 'label' => 'Condição em "'.$from['name'].'"',
            'description' => ($default ? 'Caso contrário' : ConditionCompiler::describe($condition, $this->fieldLabels)).' → "'.$to['name'].'".',
            'preview' => ['stageKey' => $op['from'], 'before' => $before, 'after' => $outgoing($afterRoutes)], 'dependsOn' => $deps, 'op' => $norm,
        ];
    }

    /**
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function removeRouteItem(array $op): array
    {
        $from = $this->stage($op['from'] ?? null, 'Etapa de origem');
        $to = $this->stage($op['to'] ?? null, 'Etapa de destino');
        if (! collect($this->routes)->contains(fn ($r) => $r['from'] === $op['from'] && $r['to'] === $op['to'])) {
            throw new AiProposalRejected('invalid', 'A rota de "'.$from['name'].'" para "'.$to['name'].'" não existe.');
        }

        return [
            'type' => 'route', 'change' => 'removed', 'label' => 'Rota "'.$from['name'].' → '.$to['name'].'" removida',
            'description' => 'Tira a ligação entre "'.$from['name'].'" e "'.$to['name'].'".',
            'preview' => ['fromKey' => $op['from'], 'toKey' => $op['to'], 'fromName' => $from['name'], 'toName' => $to['name']], 'dependsOn' => [],
            'op' => ['op' => 'remove_route', 'from' => $op['from'], 'to' => $op['to']],
        ];
    }

    /**
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function assigneeItem(array $op): array
    {
        $stage = $this->stage($op['stage'] ?? null);
        $after = $this->assignee($op, $stage['type']);
        $beforeKind = $stage['assignment'];
        $before = ['kind' => $beforeKind, 'name' => $beforeKind === 'group' ? ($stage['group'] ? ($this->groups[$stage['group']] ?? $stage['group']) : null) : self::MODE_NAMES[$beforeKind] ?? null];

        return [
            'type' => 'assignee', 'change' => 'changed', 'label' => 'Quem executa "'.$stage['name'].'"', 'pending' => $this->assigneePending($after),
            'description' => 'Passa a ser '.$after['name'].'.', 'preview' => ['stageKey' => $op['stage'], 'before' => $before, 'after' => ['kind' => $after['kind'], 'name' => $after['name']]],
            'dependsOn' => $this->deps($op['stage']), 'op' => ['op' => 'set_assignee', 'stage' => $op['stage'], 'mode' => $after['kind'], 'group' => $after['key'] ?? null],
        ];
    }

    /**
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function fieldItem(array $op): array
    {
        $stage = $this->stage($op['stage'] ?? null);
        $field = (array) ($op['field'] ?? []);
        $key = (string) ($field['key'] ?? '');
        $label = is_string($field['label'] ?? null) ? trim(strip_tags($field['label'])) : '';
        if ($stage['type'] !== 'user_task') {
            throw new AiProposalRejected('invalid', 'Só tarefas têm formulário.');
        }
        if (! preg_match(FormioSchema::KEY_PATTERN, $key) || in_array($key, FormioSchema::RESERVED_KEYS, true) || $label === '' || mb_strlen($label) > 120) {
            throw new AiProposalRejected('invalid', 'Campo de formulário inválido.');
        }
        if (! in_array($field['type'] ?? null, self::FIELD_TYPES, true)) {
            throw new AiProposalRejected('invalid', 'Tipo de campo que o formulário não oferece.');
        }
        if (collect($stage['fields'])->contains(fn ($f) => $f['key'] === $key)) {
            throw new AiProposalRejected('invalid', 'O campo "'.$key.'" já existe na etapa "'.$stage['name'].'".');
        }
        $required = (bool) ($field['required'] ?? false);
        $this->stages[$op['stage']]['fields'][] = ['key' => $key, 'label' => $label, 'type' => $field['type'], 'required' => $required, 'new' => true];
        $this->fieldLabels[$key] = $label;

        return [
            'type' => 'form_field', 'change' => 'new', 'label' => 'Campo "'.$label.'"',
            'description' => 'Na etapa "'.$stage['name'].'"'.($required ? ', obrigatório' : '').'.',
            'preview' => ['stageKey' => $op['stage'], 'stageName' => $stage['name'], 'field' => ['key' => $key, 'label' => $label, 'type' => $field['type'], 'required' => $required]],
            'dependsOn' => $this->deps($op['stage']), 'op' => ['op' => 'add_form_field', 'stage' => $op['stage'], 'field' => ['key' => $key, 'label' => $label, 'type' => $field['type'], 'required' => $required]],
        ];
    }

    /**
     * Edita só texto e obrigatoriedade de um campo que já existe. A chave (key), o tipo, as validações e qualquer outra
     * propriedade do schema nunca mudam: condições de rota, regras de decisão, mapeamentos e respostas referenciam a chave.
     *
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function updateFieldItem(array $op): array
    {
        if (array_diff(array_keys($op), ['op', 'stage', 'key', 'label', 'description', 'placeholder', 'required']) !== []) {
            throw new AiProposalRejected('invalid', 'O agente só altera rótulo, texto de ajuda, texto de exemplo e obrigatoriedade de um campo; a chave e o resto do campo não mudam.');
        }
        $stageKey = $op['stage'] ?? null;
        $stage = $this->stage($stageKey);
        if (isset($this->stages[$stageKey]['new']) || $stage['type'] !== 'user_task') {
            throw new AiProposalRejected('invalid', 'Só dá para editar campos de uma tarefa que já existe no rascunho.');
        }
        $index = collect($stage['fields'])->search(fn ($f) => $f['key'] === ($op['key'] ?? null));
        if ($index === false || ! empty($stage['fields'][$index]['new'])) {
            throw new AiProposalRejected('invalid', 'Campo inexistente na etapa "'.$stage['name'].'".');
        }
        $current = $stage['fields'][$index];
        $changes = [];
        foreach (['label' => 120, 'description' => 500, 'placeholder' => 500] as $prop => $max) {
            if (! array_key_exists($prop, $op)) {
                continue;
            }
            $value = is_string($op[$prop]) ? trim(strip_tags($op[$prop])) : null;
            if ($value === null || mb_strlen($value) > $max || ($prop === 'label' && $value === '')) {
                throw new AiProposalRejected('invalid', 'Texto inválido para '.['label' => 'o rótulo', 'description' => 'o texto de ajuda', 'placeholder' => 'o texto de exemplo'][$prop].' (até '.$max.' caracteres'.($prop === 'label' ? ', não vazio' : '').').');
            }
            $changes[$prop] = $value;
        }
        if (array_key_exists('required', $op)) {
            if (! is_bool($op['required'])) {
                throw new AiProposalRejected('invalid', 'Obrigatoriedade inválida.');
            }
            $changes['required'] = $op['required'];
        }
        $changes = array_filter($changes, fn ($v, $k) => ($current[$k] ?? ($k === 'required' ? false : '')) !== $v, ARRAY_FILTER_USE_BOTH);
        if ($changes === []) {
            throw new AiProposalRejected('invalid', 'O campo "'.$current['label'].'" já está assim: a mudança não altera nada.');
        }
        $before = array_intersect_key($current, $changes);
        $this->stages[$stageKey]['fields'][$index] = $changes + $current;
        $this->fieldLabels[$current['key']] = $changes['label'] ?? $current['label'];
        $names = ['label' => 'rótulo', 'description' => 'texto de ajuda', 'placeholder' => 'texto de exemplo', 'required' => 'obrigatoriedade'];
        $parts = [];
        foreach ($changes as $prop => $value) {
            $parts[] = $prop === 'required' ? ($value ? 'passa a ser obrigatório' : 'deixa de ser obrigatório') : $names[$prop].' de "'.$before[$prop].'" para "'.$value.'"';
        }
        $after = $changes + $current;

        return [
            'type' => 'form_field', 'change' => 'changed', 'pending' => [], 'label' => 'Campo "'.$current['label'].'"',
            'description' => 'Na etapa "'.$stage['name'].'": '.implode('; ', $parts).'.',
            'preview' => [
                'stageKey' => $stageKey, 'stageName' => $stage['name'],
                'field' => ['key' => $current['key'], 'label' => $after['label'], 'type' => $current['type'], 'required' => $after['required']],
                'changes' => array_keys($changes), 'before' => $before, 'after' => $changes,
            ],
            'dependsOn' => [], 'op' => ['op' => 'update_form_field', 'stage' => $stageKey, 'key' => $current['key']] + $changes,
        ];
    }

    /**
     * Renomeia a etapa e/ou muda a descrição; a chave da etapa não muda.
     *
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function renameStageItem(array $op): array
    {
        if (array_diff(array_keys($op), ['op', 'stage', 'name', 'description']) !== []) {
            throw new AiProposalRejected('invalid', 'O agente só altera o nome e a descrição de uma etapa; a chave não muda.');
        }
        $stageKey = $op['stage'] ?? null;
        $stage = $this->stage($stageKey);
        if (isset($this->stages[$stageKey]['new'])) {
            throw new AiProposalRejected('invalid', 'Só dá para renomear uma etapa que já existe no rascunho.');
        }
        $changes = [];
        foreach (['name' => 120, 'description' => 2000] as $prop => $max) {
            if (! array_key_exists($prop, $op)) {
                continue;
            }
            $value = is_string($op[$prop]) ? trim(strip_tags($op[$prop])) : null;
            if ($value === null || mb_strlen($value) > $max || ($prop === 'name' && $value === '')) {
                throw new AiProposalRejected('invalid', 'Texto inválido para '.($prop === 'name' ? 'o nome' : 'a descrição').' da etapa (até '.$max.' caracteres'.($prop === 'name' ? ', não vazio' : '').').');
            }
            $changes[$prop] = $value;
        }
        $changes = array_filter($changes, fn ($v, $k) => ($stage[$k] ?? '') !== $v, ARRAY_FILTER_USE_BOTH);
        if ($changes === []) {
            throw new AiProposalRejected('invalid', 'A etapa "'.$stage['name'].'" já está assim: a mudança não altera nada.');
        }
        $before = array_intersect_key($stage, $changes);
        $this->stages[$stageKey] = $changes + $stage;
        $parts = [];
        if (isset($changes['name'])) {
            $parts[] = 'passa a se chamar "'.$changes['name'].'"';
        }
        if (isset($changes['description'])) {
            $parts[] = 'nova descrição';
        }

        return [
            'type' => 'stage', 'change' => 'changed', 'pending' => [], 'label' => 'Etapa "'.$stage['name'].'"',
            'description' => ucfirst(implode('; ', $parts)).'.',
            'preview' => [
                'stageKey' => $stageKey, 'name' => $changes['name'] ?? $stage['name'], 'kind' => $stage['type'], 'afterStageKey' => null, 'assignee' => null,
                'changes' => array_keys($changes), 'before' => $before, 'after' => $changes,
            ],
            'dependsOn' => [], 'op' => ['op' => 'rename_stage', 'stage' => $stageKey] + $changes,
        ];
    }

    /**
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    private function textItem(array $op): array
    {
        $text = is_string($op['text'] ?? null) ? trim(strip_tags($op['text'])) : '';
        if ($text === '' || mb_strlen($text) > 500) {
            throw new AiProposalRejected('invalid', 'Observação inválida.');
        }

        return ['type' => 'text', 'change' => 'new', 'label' => 'Observação', 'description' => $text, 'preview' => (object) [], 'dependsOn' => [], 'op' => ['op' => 'note', 'text' => $text]];
    }
}
