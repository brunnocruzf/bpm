<?php

namespace App\Ai;

use App\Forms\FormioBuilder;
use App\Forms\FormioSchema;
use App\Forms\FormulaCompiler;
use InvalidArgumentException;

/**
 * Campos de formulário do agente de IA (B06): propriedades aceitas, validação, montagem do componente Form.io e textos legíveis.
 *
 * O agente nunca escreve JSON de Form.io: manda só as propriedades abaixo e o servidor monta o componente com `FormioBuilder`/padrão do
 * editor; o `FormioSchemaSanitizer` (via `FormSchemaService::save`) continua sendo a última palavra. Sem `custom`, `calculateValue`, regex
 * livre ou máscara livre.
 */
final class AiFieldSpec
{
    /** Tipos que o agente cria pelo add_form_field. Fora: person (diretório), axlookup (vai por add_lookup_field, B16), datagrid (repetidor) e layout. */
    public const TYPES = ['textfield', 'textarea', 'number', 'email', 'checkbox', 'datetime', 'currency', 'phoneNumber', 'time', 'select', 'radio', 'selectboxes', 'cpf', 'cnpj', 'cep', 'file', 'consent'];

    /** Tipos que a avaliação trata como "não suportados nesta fase" (e não como erro de digitação). */
    public const UNSUPPORTED_TYPES = ['person', 'axlookup', 'datagrid', 'panel', 'columns', 'fieldset', 'well', 'content', 'htmlelement'];

    public const OPTION_TYPES = ['select', 'radio', 'selectboxes'];

    public const TEXT_TYPES = ['textfield', 'textarea'];

    public const NUMERIC_TYPES = ['number', 'currency'];

    public const MAX_OPTIONS = 50;

    public const MAX_CONDITIONS = 10;

    /** Teto de opções enviadas ao provedor em um contexto; acima disso as listas vão cortadas e avisadas. */
    public const CONTEXT_OPTIONS_BUDGET = 300;

    public const CONTEXT_OPTIONS_PER_FIELD_WHEN_CUT = 10;

    /** Operadores de exibição (os do `FormioSchemaSanitizer`/`ConditionalEvaluator`) e como aparecem em português. */
    public const OPERATORS = [
        'isEqual' => 'é igual a',
        'isNotEqual' => 'é diferente de',
        'isEmpty' => 'está vazio',
        'isNotEmpty' => 'não está vazio',
        'includes' => 'contém',
        'notIncludes' => 'não contém',
        'lessThan' => 'é menor que',
        'greaterThan' => 'é maior que',
        'lessThanOrEqual' => 'é menor ou igual a',
        'greaterThanOrEqual' => 'é maior ou igual a',
    ];

    private const UNARY = ['isEmpty', 'isNotEmpty'];

    private const ORDERED = ['lessThan', 'greaterThan', 'lessThanOrEqual', 'greaterThanOrEqual'];

    private const COMMON = ['key', 'label', 'type', 'required', 'description', 'placeholder', 'visible'];

    /** Propriedades de `add_form_field.field`, por tipo (além de `COMMON`). */
    public static function allowedProps(string $type): array
    {
        $extra = match (true) {
            in_array($type, self::TEXT_TYPES, true) => ['minLength', 'maxLength'],
            in_array($type, self::NUMERIC_TYPES, true) => ['min', 'max', 'calculation'],
            in_array($type, self::OPTION_TYPES, true) => ['options'],
            $type === 'file' => ['multiple', 'maxSizeMb'],
            default => [],
        };

        return array_values(array_unique([...self::COMMON, ...$extra]));
    }

    /** `calculation` só vale em número e moeda. */
    public static function allowedUpdateProps(string $type): array
    {
        return array_values(array_diff(self::allowedProps($type), ['key', 'type', 'multiple', 'maxSizeMb']));
    }

    /**
     * @param  mixed  $options  vindo do provedor: lista de { label, value? } ou de textos
     * @return list<array{label:string,value:string}>
     *
     * @throws AiProposalRejected
     */
    public static function normalizeOptions(mixed $options): array
    {
        if (! is_array($options) || ! array_is_list($options) || count($options) < 2 || count($options) > self::MAX_OPTIONS) {
            throw new AiProposalRejected('invalid', 'Uma lista precisa de 2 a '.self::MAX_OPTIONS.' opções.');
        }
        $out = [];
        $values = [];
        $labels = [];
        foreach ($options as $o) {
            if (is_string($o)) {
                $o = ['label' => $o];
            }
            if (! is_array($o) || array_diff(array_keys($o), ['label', 'value']) !== []) {
                throw new AiProposalRejected('invalid', 'Cada opção tem só "label" e, se quiser, "value".');
            }
            $label = is_string($o['label'] ?? null) ? trim(strip_tags($o['label'])) : '';
            if ($label === '' || mb_strlen($label) > 200) {
                throw new AiProposalRejected('invalid', 'O rótulo de cada opção é obrigatório (até 200 caracteres).');
            }
            $rawValue = $o['value'] ?? null;
            if ($rawValue !== null && (! is_string($rawValue) && ! is_int($rawValue))) {
                throw new AiProposalRejected('invalid', 'O valor de uma opção é um texto simples.');
            }
            $value = $rawValue === null || $rawValue === '' ? self::slug($label) : trim(strip_tags((string) $rawValue));
            if ($value === '' || mb_strlen($value) > 120) {
                throw new AiProposalRejected('invalid', 'Não foi possível derivar um valor para a opção "'.$label.'".');
            }
            if (isset($values[mb_strtolower($value)]) || isset($labels[mb_strtolower($label)])) {
                throw new AiProposalRejected('invalid', 'Opção repetida na lista: "'.$label.'". Cada opção precisa de rótulo e valor únicos.');
            }
            $values[mb_strtolower($value)] = true;
            $labels[mb_strtolower($label)] = true;
            $out[] = ['label' => $label, 'value' => $value];
        }

        return $out;
    }

    /** Minúsculas, sem acento, `_` entre palavras. */
    public static function slug(string $label): string
    {
        $text = mb_strtolower(trim($label));
        $text = strtr($text, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n']);

        return trim((string) preg_replace('/[^a-z0-9]+/', '_', $text), '_');
    }

    /**
     * Valida a regra de exibição. `$fields` são os campos do mesmo formulário (chave => ['label','type','options'?]).
     *
     * @param  array<string,array<string,mixed>>  $fields
     * @return array{show:bool,conjunction:string,conditions:list<array{field:string,operator:string,value:mixed}>}
     *
     * @throws AiProposalRejected
     */
    public static function normalizeVisible(mixed $visible, string $ownKey, array $fields): array
    {
        if (! is_array($visible) || array_diff(array_keys($visible), ['show', 'conjunction', 'conditions']) !== []) {
            throw new AiProposalRejected('invalid', 'A regra de exibição tem só "show", "conjunction" e "conditions".');
        }
        $show = $visible['show'] ?? true;
        if (! is_bool($show)) {
            throw new AiProposalRejected('invalid', 'A regra de exibição precisa dizer se mostra ou esconde com verdadeiro ou falso.');
        }
        $conjunction = $visible['conjunction'] ?? 'all';
        if (! in_array($conjunction, ['all', 'any'], true)) {
            throw new AiProposalRejected('invalid', 'A conjunção da regra de exibição é "all" (todas) ou "any" (qualquer uma).');
        }
        $conditions = $visible['conditions'] ?? null;
        if (! is_array($conditions) || ! array_is_list($conditions) || $conditions === [] || count($conditions) > self::MAX_CONDITIONS) {
            throw new AiProposalRejected('invalid', 'A regra de exibição precisa de 1 a '.self::MAX_CONDITIONS.' condições.');
        }
        $out = [];
        foreach ($conditions as $c) {
            if (! is_array($c) || array_diff(array_keys($c), ['field', 'operator', 'value']) !== []) {
                throw new AiProposalRejected('invalid', 'Cada condição de exibição tem "field", "operator" e "value".');
            }
            $field = $c['field'] ?? null;
            if (! is_string($field) || $field === '' || ! isset($fields[$field])) {
                throw new AiProposalRejected('invalid', 'A regra de exibição cita um campo que não existe neste formulário.');
            }
            if ($field === $ownKey) {
                throw new AiProposalRejected('invalid', 'Um campo não pode depender de si mesmo para aparecer.');
            }
            $operator = $c['operator'] ?? null;
            if (! is_string($operator) || ! array_key_exists($operator, self::OPERATORS)) {
                throw new AiProposalRejected('invalid', 'Operador de exibição inexistente. Use: '.implode(', ', array_keys(self::OPERATORS)).'.');
            }
            $value = $c['value'] ?? null;
            if (in_array($operator, self::UNARY, true)) {
                $value = null;
            } else {
                if (is_string($value)) {
                    $value = trim(strip_tags($value));
                    if (mb_strlen($value) > 200) {
                        throw new AiProposalRejected('invalid', 'O valor da condição de exibição é longo demais.');
                    }
                } elseif (! is_int($value) && ! is_float($value) && ! is_bool($value)) {
                    throw new AiProposalRejected('invalid', 'A condição de exibição precisa de um valor simples (texto, número ou verdadeiro/falso).');
                }
                if (in_array($operator, self::ORDERED, true) && ! is_numeric($value)) {
                    throw new AiProposalRejected('invalid', 'Comparações de maior/menor exigem um valor numérico.');
                }
                $value = self::resolveOptionValue($fields[$field], $operator, $value);
            }
            $out[] = ['field' => $field, 'operator' => $operator, 'value' => $value];
        }

        return ['show' => $show, 'conjunction' => $conjunction, 'conditions' => $out];
    }

    /**
     * Para campos de lista conhecidos, aceita o rótulo no lugar do valor e recusa o que não existe nas opções.
     *
     * @param  array<string,mixed>  $field
     */
    private static function resolveOptionValue(array $field, string $operator, mixed $value): mixed
    {
        $options = $field['options'] ?? null;
        if (! is_array($options) || $options === [] || ! empty($field['optionsTruncated']) || ! is_string($value)) {
            return $value;
        }
        if (! in_array($operator, ['isEqual', 'isNotEqual', 'includes', 'notIncludes'], true)) {
            return $value;
        }
        foreach ($options as $o) {
            if (($o['value'] ?? null) === $value) {
                return $value;
            }
        }
        foreach ($options as $o) {
            if (mb_strtolower((string) ($o['label'] ?? '')) === mb_strtolower($value)) {
                return (string) $o['value'];
            }
        }
        throw new AiProposalRejected('invalid', 'O valor "'.$value.'" não existe nas opções do campo "'.($field['label'] ?? '').'".');
    }

    /**
     * Valida a fórmula e devolve a forma normalizada. `$fields` são os campos do mesmo formulário (chave => ['label','type','calculation'?]).
     *
     * @param  array<string,array<string,mixed>>  $fields
     * @return array<string,mixed>
     *
     * @throws AiProposalRejected
     */
    public static function normalizeCalculation(mixed $calculation, string $ownKey, string $ownType, array $fields): array
    {
        if (! in_array($ownType, self::NUMERIC_TYPES, true)) {
            throw new AiProposalRejected('invalid', 'Só campos de número ou moeda podem ser calculados.');
        }
        // `FormulaCompiler::normalize` lê um objeto com "field" como referência simples, então a soma de coluna é barrada antes
        if (is_array($calculation) && self::usesOp($calculation, 'sumColumn')) {
            throw new AiProposalRejected('invalid', 'O agente não monta soma de coluna de tabela; faça essa fórmula no editor.');
        }
        try {
            $formula = FormulaCompiler::normalize($calculation);
        } catch (InvalidArgumentException $e) {
            throw new AiProposalRejected('invalid', 'Fórmula inválida: '.$e->getMessage());
        }
        foreach (self::formulaFields($formula) as [$ref, $needs]) {
            if (! isset($fields[$ref])) {
                throw new AiProposalRejected('invalid', 'A fórmula cita o campo "'.$ref.'", que não existe neste formulário.');
            }
            $type = (string) ($fields[$ref]['type'] ?? '');
            $ok = $needs === 'date' ? $type === 'datetime' : in_array($type, self::NUMERIC_TYPES, true);
            if (! $ok) {
                throw new AiProposalRejected('invalid', 'O campo "'.($fields[$ref]['label'] ?? $ref).'" não serve na fórmula: '.($needs === 'date' ? 'a diferença entre datas usa campos de data.' : 'só entram campos de número ou moeda.'));
            }
        }
        // ciclo entre campos calculados (inclusive consigo mesmo)
        $graph = [];
        foreach ($fields as $key => $f) {
            if (! empty($f['calculation']) && is_array($f['calculation']) && $key !== $ownKey) {
                $graph[$key] = array_column(self::formulaFields($f['calculation']), 0);
            }
        }
        $graph[$ownKey] = array_column(self::formulaFields($formula), 0);
        if (($with = self::cycleWith($ownKey, $graph)) !== null) {
            $ownLabel = (string) ($fields[$ownKey]['label'] ?? $ownKey);
            throw new AiProposalRejected('invalid', $with === $ownKey
                ? 'A fórmula do campo "'.$ownLabel.'" usa o próprio campo; ajuste a fórmula.'
                : 'A fórmula do campo "'.$ownLabel.'" forma um ciclo com o campo calculado "'.($fields[$with]['label'] ?? $with).'"; ajuste uma das duas.');
        }

        return $formula;
    }

    /** @param array<string,mixed> $formula */
    private static function usesOp(array $formula, string $op): bool
    {
        if (($formula['op'] ?? null) === $op) {
            return true;
        }
        foreach ((array) ($formula['args'] ?? []) as $arg) {
            if (is_array($arg) && self::usesOp($arg, $op)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string,mixed>  $formula
     * @return list<array{0:string,1:string}> [chave, 'number'|'date']
     */
    public static function formulaFields(array $formula): array
    {
        if (isset($formula['field'])) {
            return [[(string) $formula['field'], 'number']];
        }
        if (($formula['op'] ?? '') === 'dateDiffDays') {
            return [[(string) $formula['from'], 'date'], [(string) $formula['to'], 'date']];
        }
        $out = [];
        foreach ((array) ($formula['args'] ?? []) as $arg) {
            $out = [...$out, ...self::formulaFields((array) $arg)];
        }

        return $out;
    }

    /**
     * Primeiro campo calculado encontrado fechando um ciclo a partir de `$start` (o próprio campo, se ele se cita), ou null.
     *
     * @param  array<string,list<string>>  $graph
     * @param  list<string>  $path
     */
    private static function cycleWith(string $start, array $graph, array $path = []): ?string
    {
        if (in_array($start, $path, true)) {
            return $start;
        }
        foreach ($graph[$start] ?? [] as $next) {
            if (isset($graph[$next]) && self::cycleWith($next, $graph, [...$path, $start]) !== null) {
                return $next;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ montagem

    /**
     * Monta o componente Form.io de um campo novo (já validado). `visible` e `calculation` entram normalizados.
     *
     * @param  array<string,mixed>  $spec
     * @return array<string,mixed>
     */
    public static function component(array $spec): array
    {
        $key = (string) $spec['key'];
        $label = (string) $spec['label'];
        $type = (string) $spec['type'];
        $required = (bool) ($spec['required'] ?? false);
        $o = ['required' => $required];
        foreach (['minLength', 'maxLength'] as $p) {
            if (isset($spec[$p])) {
                $o[$p] = (int) $spec[$p];
            }
        }
        foreach (['description', 'placeholder'] as $p) {
            if (isset($spec[$p]) && $spec[$p] !== '') {
                $o[$p] = (string) $spec[$p];
            }
        }
        $options = isset($spec['options']) ? array_column((array) $spec['options'], 'label', 'value') : [];

        $component = match ($type) {
            'textarea' => FormioBuilder::textarea($key, $label, $o),
            'number' => FormioBuilder::number($key, $label, $o),
            'checkbox' => FormioBuilder::checkbox($key, $label, $o),
            'datetime' => FormioBuilder::date($key, $label, $o),
            'time' => FormioBuilder::time($key, $label, $o),
            'select' => FormioBuilder::select($key, $label, $options, $o),
            'radio' => FormioBuilder::radio($key, $label, $options, $o),
            'selectboxes' => self::selectboxes($key, $label, (array) $spec['options'], $o),
            'file' => FormioBuilder::file($key, $label, $o + array_filter([
                'multiple' => $spec['multiple'] ?? null,
                'fileMaxSize' => isset($spec['maxSizeMb']) ? $spec['maxSizeMb'].'MB' : null,
            ], fn ($v) => $v !== null)),
            'email' => self::plain('email', $key, $label, $o),
            'currency' => self::plain('currency', $key, $label, $o) + ['currency' => 'BRL', 'decimalLimit' => 2, 'delimiter' => true, 'properties' => ['tmsaDisplay' => 'currency']],
            'phoneNumber' => self::plain('phoneNumber', $key, $label, $o) + ['inputMask' => '(99) 99999-9999'],
            'cpf' => self::plain('cpf', $key, $label, $o + ['description' => 'Informe os 11 números do CPF.']) + ['inputMask' => '999.999.999-99', 'properties' => ['tmsaSensitive' => 'true']],
            'cnpj' => self::plain('cnpj', $key, $label, $o + ['description' => 'Informe os 14 números do CNPJ.']) + ['inputMask' => '99.999.999/9999-99'],
            'cep' => self::plain('cep', $key, $label, $o) + ['inputMask' => '99999-999', 'lookupSource' => '', 'fillMap' => []],
            'consent' => self::plain('consent', $key, $label, $o + ['description' => 'Ao enviar, o sistema registra o seu nome, a data e a hora desta ciência. Não é assinatura digital.']),
            default => FormioBuilder::text($key, $label, $o),
        };
        if (isset($spec['min']) || isset($spec['max'])) {
            $component['validate'] = [...(array) ($component['validate'] ?? []), ...array_filter(['min' => $spec['min'] ?? null, 'max' => $spec['max'] ?? null], fn ($v) => $v !== null)];
        }
        if (! empty($spec['visible'])) {
            $component['conditional'] = self::conditional((array) $spec['visible']);
        }
        if (! empty($spec['calculation'])) {
            $component['calculation'] = $spec['calculation'];
            $component['disabled'] = true;
        }

        return $component;
    }

    /** @param array<string,mixed> $o */
    private static function plain(string $type, string $key, string $label, array $o): array
    {
        $c = ['type' => $type, 'key' => $key, 'label' => $label, 'input' => true, 'tableView' => true,
            'validate' => array_filter(['required' => (bool) ($o['required'] ?? false), 'minLength' => $o['minLength'] ?? null, 'maxLength' => $o['maxLength'] ?? null], fn ($v) => $v !== null)];
        foreach (['description', 'placeholder'] as $p) {
            if (isset($o[$p])) {
                $c[$p] = $o[$p];
            }
        }

        return $c;
    }

    /** @param list<array{label:string,value:string}> $options @param array<string,mixed> $o */
    private static function selectboxes(string $key, string $label, array $options, array $o): array
    {
        $c = self::plain('selectboxes', $key, $label, $o);
        $c['inline'] = false;
        $c['values'] = array_map(fn ($opt) => ['label' => $opt['label'], 'value' => $opt['value']], $options);

        return $c;
    }

    /**
     * @param  array<string,mixed>  $visible
     * @return array<string,mixed>
     */
    public static function conditional(array $visible): array
    {
        return [
            'show' => (bool) ($visible['show'] ?? true),
            'conjunction' => ($visible['conjunction'] ?? 'all') === 'any' ? 'any' : 'all',
            'conditions' => array_map(fn ($c) => ['component' => $c['field'], 'operator' => $c['operator'], 'value' => $c['value'] ?? null], (array) $visible['conditions']),
        ];
    }

    // ------------------------------------------------------------------ leitura (contexto)

    /**
     * Lê um componente do schema e devolve só o que o agente precisa: `options`, `validate` reduzido, `visible` e `calculation`.
     *
     * @param  array<string,mixed>  $c
     * @return array<string,mixed>
     */
    public static function read(array $c): array
    {
        $out = [];
        $type = (string) ($c['type'] ?? '');
        $values = FormioSchema::optionValues($c);
        if ($values !== []) {
            $list = match ($type) {
                'select' => (array) ($c['data']['values'] ?? []),
                default => (array) ($c['values'] ?? []),
            };
            $out['options'] = array_values(array_map(fn ($o) => ['label' => (string) ($o['label'] ?? $o['value'] ?? ''), 'value' => (string) ($o['value'] ?? '')], $list));
        }
        $validate = array_intersect_key((array) ($c['validate'] ?? []), array_flip(['minLength', 'maxLength', 'min', 'max']));
        $validate = array_filter($validate, fn ($v) => is_numeric($v));
        if ($validate !== []) {
            $out['validate'] = array_map(fn ($v) => $v + 0, $validate);
        }
        $visible = self::readVisible($c['conditional'] ?? null);
        if ($visible !== null) {
            $out['visible'] = $visible;
        }
        if (! empty($c['calculation']) && is_array($c['calculation'])) {
            $out['calculation'] = $c['calculation'];
        }

        return $out;
    }

    /** @return array{show:bool,conjunction:string,conditions:list<array{field:string,operator:string,value:mixed}>}|null */
    public static function readVisible(mixed $cond): ?array
    {
        if (! is_array($cond)) {
            return null;
        }
        if (! empty($cond['conditions']) && is_array($cond['conditions'])) {
            return [
                'show' => ($cond['show'] ?? true) !== false,
                'conjunction' => ($cond['conjunction'] ?? 'all') === 'any' ? 'any' : 'all',
                'conditions' => array_values(array_map(fn ($r) => [
                    'field' => (string) ($r['component'] ?? ''), 'operator' => (string) ($r['operator'] ?? ''), 'value' => $r['value'] ?? null,
                ], array_filter($cond['conditions'], 'is_array'))),
            ];
        }
        if (! empty($cond['when'])) {
            return ['show' => ($cond['show'] ?? true) !== false, 'conjunction' => 'all', 'conditions' => [['field' => (string) $cond['when'], 'operator' => 'isEqual', 'value' => (string) ($cond['eq'] ?? '')]]];
        }

        return null;
    }

    // ------------------------------------------------------------------ textos legíveis

    /**
     * @param  array{show:bool,conjunction:string,conditions:list<array<string,mixed>>}|null  $visible
     * @param  array<string,string>  $labels  chave => rótulo do campo
     * @param  array<string,array<string,string>>  $optionLabels  chave do campo => [valor => rótulo da opção]
     */
    public static function describeVisible(?array $visible, array $labels, array $optionLabels = []): ?string
    {
        if ($visible === null) {
            return null;
        }
        $parts = [];
        foreach ($visible['conditions'] as $c) {
            $label = $labels[$c['field']] ?? $c['field'];
            $op = self::OPERATORS[$c['operator']] ?? $c['operator'];
            $raw = $c['value'] ?? null;
            $value = in_array($c['operator'], self::UNARY, true) ? '' : ' '.(is_bool($raw) ? ($raw ? 'Sim' : 'Não') : ($optionLabels[$c['field']][(string) $raw] ?? (string) $raw));
            $parts[] = $label.' '.$op.$value;
        }
        $glue = $visible['conjunction'] === 'any' ? ' ou ' : ' e ';

        return ($visible['show'] ? 'Aparece quando ' : 'Fica escondido quando ').implode($glue, $parts);
    }

    /**
     * @param  array<string,mixed>|null  $calculation
     * @param  array<string,string>  $labels
     */
    public static function describeCalculation(?array $calculation, array $labels): ?string
    {
        return $calculation === null ? null : '= '.self::formulaText($calculation, $labels, true);
    }

    /** @param list<string> $items */
    private static function joinAnd(array $items): string
    {
        if (count($items) <= 1) {
            return (string) ($items[0] ?? '');
        }
        $last = array_pop($items);

        return implode(', ', $items).' e '.$last;
    }

    /** Nome do tipo como a paleta do editor mostra (nunca o identificador interno). */
    public static function typeName(string $type): string
    {
        return [
            'textfield' => 'Texto', 'textarea' => 'Texto longo', 'number' => 'Número', 'currency' => 'Moeda', 'email' => 'E-mail', 'phoneNumber' => 'Telefone',
            'checkbox' => 'Caixa de seleção', 'datetime' => 'Data e hora', 'time' => 'Hora', 'select' => 'Lista suspensa', 'radio' => 'Opção única',
            'selectboxes' => 'Várias opções', 'cpf' => 'CPF', 'cnpj' => 'CNPJ', 'cep' => 'CEP', 'file' => 'Anexo', 'consent' => 'Ciência',
            'person' => 'Pessoa', 'axlookup' => 'Consulta', 'datagrid' => 'Tabela', 'panel' => 'Painel', 'columns' => 'Colunas', 'fieldset' => 'Grupo de campos',
            'well' => 'Caixa de destaque', 'content' => 'Conteúdo', 'htmlelement' => 'Texto formatado',
        ][$type] ?? $type;
    }

    /** Nome da propriedade em português para as mensagens. */
    public static function propName(string $prop): string
    {
        return [
            'minLength' => 'mínimo de caracteres', 'maxLength' => 'máximo de caracteres', 'min' => 'valor mínimo', 'max' => 'valor máximo', 'options' => 'opções',
            'visible' => 'regra de exibição', 'calculation' => 'fórmula', 'multiple' => 'vários arquivos', 'maxSizeMb' => 'tamanho máximo do arquivo',
            'description' => 'texto de ajuda', 'placeholder' => 'texto de exemplo', 'required' => 'obrigatoriedade', 'pattern' => 'expressão regular', 'custom' => 'código',
            'inputMask' => 'máscara', 'searchable' => 'busca global', 'validate' => 'validação livre',
        ][$prop] ?? $prop;
    }

    /** @param array<string,mixed> $f @param array<string,string> $labels */
    private static function formulaText(array $f, array $labels, bool $top = false): string
    {
        if (isset($f['field'])) {
            return $labels[$f['field']] ?? (string) $f['field'];
        }
        if (array_key_exists('number', $f)) {
            return rtrim(rtrim(number_format((float) $f['number'], 6, ',', ''), '0'), ',');
        }
        $op = (string) ($f['op'] ?? '');
        $args = array_map(fn ($a) => self::formulaText((array) $a, $labels), (array) ($f['args'] ?? []));
        $symbols = ['add' => ' + ', 'subtract' => ' − ', 'multiply' => ' × ', 'divide' => ' ÷ '];
        if (isset($symbols[$op])) {
            $text = implode($symbols[$op], $args);

            return $top ? $text : '('.$text.')';
        }

        return match ($op) {
            'min' => 'o menor entre '.self::joinAnd($args),
            'max' => 'o maior entre '.self::joinAnd($args),
            'round' => 'arredondar('.($args[0] ?? '').', '.($f['decimals'] ?? 0).' casas)',
            'dateDiffDays' => 'dias entre '.($labels[$f['from'] ?? ''] ?? $f['from'] ?? '').' e '.($labels[$f['to'] ?? ''] ?? $f['to'] ?? ''),
            default => '?',
        };
    }

    /** @param array<string,mixed> $validate @return string|null */
    public static function describeValidate(array $validate, string $type): ?string
    {
        $parts = [];
        $unit = in_array($type, self::TEXT_TYPES, true) ? ' caracteres' : '';
        $min = $validate['minLength'] ?? $validate['min'] ?? null;
        $max = $validate['maxLength'] ?? $validate['max'] ?? null;
        if ($min !== null && $max !== null) {
            $parts[] = 'mínimo '.$min.' e máximo '.$max.$unit;
        } elseif ($min !== null) {
            $parts[] = 'mínimo '.$min.$unit;
        } elseif ($max !== null) {
            $parts[] = 'máximo '.$max.$unit;
        }

        return $parts === [] ? null : implode('; ', $parts);
    }
}
