<?php

namespace App\Forms;

use App\Models\BpmGroup;
use App\PublicApi\PublicPayload;
use App\Runtime\InstanceSearch;
use App\Support\ApiProblem;
use App\Support\SensitiveData;
use InvalidArgumentException;

/**
 * Normaliza e restringe schemas Form.io produzidos pelo Builder.
 *
 * Regras de segurança do designer (seção 4.2/10 da especificação):
 *  - sem JavaScript livre (customConditional, calculateValue, validate.custom, logic...);
 *  - sem fontes de dados externas em selects (somente lista de valores);
 *  - HTML de conteúdo sanitizado por lista branca; rótulos como texto puro;
 *  - upload sempre via storage TMSA;
 *  - keys estáveis, válidas e únicas;
 *  - sem template do Form.io ({{ }} e {% %}) em textos e HTML: o construtor roda com eval ligado e o
 *    lodash executa o template como JavaScript (a dica, por exemplo, é interpolada em toda renderização);
 *  - campo simples sem vários valores (o SubmissionProcessor recusa lista).
 */
class FormioSchemaSanitizer
{
    private const FORBIDDEN_KEYS = [
        'customConditional', 'calculateValue', 'calculateServer', 'allowCalculateOverride', 'customDefaultValue',
        'logic', 'custom', 'onChange', 'redrawOn', 'refreshOn', 'dataSrcUrl', 'url', 'fileKey', 'dir', 'uploadOptions',
        'customOptions', 'template', 'selectValues', 'authenticate', 'headers', 'filter', 'searchField', 'valueProperty',
        'lazyLoad', 'encrypted', 'dbIndex', 'persistent_', 'protected', 'action', 'event', 'theme_',
        // JavaScript avaliado pelo Form.io: atalhos do calendário, widget (põe calendário em campo de texto) e addons
        'shortcutButtons', 'widget', 'addons',
        // atributos HTML livres no input; no texto longo, editores ricos (vêm de CDN) e upload de imagem para URL livre
        'attributes', 'editor', 'wysiwyg', 'as', 'isUploadEnabled', 'uploadUrl', 'uploadDir', 'uploadStorage',
        // dependem do servidor Form.io; mensagens de erro e nome de arquivo são templates
        'serverOverride', 'kickbox', 'errors', 'fileNameTemplate',
    ];

    private const TEXT_KEYS = ['label', 'description', 'tooltip', 'placeholder', 'legend', 'title', 'prefix', 'suffix', 'errorLabel', 'addAnother'];

    /** Condições de exibição por componente (o construtor também para em 10). */
    private const MAX_CONDITIONS = 10;

    private const CONDITION_OPERATORS = [
        'isEqual', 'isNotEqual', 'isEmpty', 'isNotEmpty', 'includes', 'notIncludes',
        'lessThan', 'greaterThan', 'lessThanOrEqual', 'greaterThanOrEqual',
    ];

    /** @var array<string, list<string>> */
    private array $errors = [];

    private int $count = 0;

    /**
     * @param  array<string,mixed>  $schema
     * @return array<string,mixed>
     */
    public function sanitize(array $schema): array
    {
        $this->errors = [];
        $this->count = 0;
        $limits = config('bpm.designer');

        if (strlen((string) json_encode($schema)) > $limits['max_schema_bytes']) {
            throw ApiProblem::validation(['schema' => ['O formulário excede o tamanho máximo permitido.']]);
        }

        $keys = [];
        $components = $this->sanitizeList((array) ($schema['components'] ?? []), 1, $keys, 'components');
        $this->validateCalculatedFields($components);

        if ($this->count > $limits['max_components']) {
            $this->errors['schema'][] = "O formulário excede {$limits['max_components']} componentes.";
        }
        if ($this->errors) {
            throw ApiProblem::validation($this->errors, 'Alguns campos do formulário têm configurações que o BPM não aceita. Corrija os itens apontados e salve de novo.');
        }

        return ['display' => 'form', 'components' => $components];
    }

    /**
     * @param  list<array<string,mixed>>  $components
     */
    private function validateCalculatedFields(array $components): void
    {
        $fields = $this->allDataComponents($components);
        $byKey = [];
        foreach ($fields as $field) {
            $byKey[(string) ($field['key'] ?? '')] = $field;
        }

        foreach ($fields as $field) {
            if (! array_key_exists('calculation', $field)) {
                continue;
            }
            $key = (string) ($field['key'] ?? '');
            $label = FormioSchema::messageLabel((string) ($field['label'] ?? $key), $key);
            try {
                $formula = FormulaCompiler::normalize($field['calculation']);
                $this->validateFormulaReferences($formula, $byKey, $label);
            } catch (InvalidArgumentException $e) {
                $this->errors[$key][] = "A fórmula do campo $label é inválida: {$e->getMessage()}";
            }
        }

        foreach (array_keys($byKey) as $key) {
            $this->assertNoCalculatedCycle($key, $byKey);
        }
    }

    /** @param list<array<string,mixed>> $components @return list<array<string,mixed>> */
    private function allDataComponents(array $components): array
    {
        $fields = [];
        foreach ($components as $component) {
            $type = (string) ($component['type'] ?? '');
            if (in_array($type, FormioSchema::LAYOUT, true)) {
                $fields = [...$fields, ...$this->allDataComponents(FormioSchema::children($component))];
            } elseif (in_array($type, FormioSchema::INPUTS, true)) {
                $fields[] = $component;
                if ($type === 'datagrid') {
                    $fields = [...$fields, ...$this->allDataComponents((array) ($component['components'] ?? []))];
                }
            }
        }

        return $fields;
    }

    /** @param array<string,array<string,mixed>> $fields @param array<string,bool> $visiting @param array<string,bool> $visited */
    private function assertNoCalculatedCycle(string $key, array $fields, array &$visiting = [], array &$visited = []): void
    {
        if (isset($visited[$key]) || ! array_key_exists('calculation', $fields[$key] ?? [])) {
            return;
        }
        if (isset($visiting[$key])) {
            $label = FormioSchema::messageLabel((string) ($fields[$key]['label'] ?? $key), $key);
            $this->errors[$key][] = "A fórmula do campo $label forma um ciclo com outro campo calculado.";

            return;
        }
        $visiting[$key] = true;
        foreach ($this->formulaFields((array) $fields[$key]['calculation']) as $reference) {
            if (isset($fields[$reference])) {
                $this->assertNoCalculatedCycle($reference, $fields, $visiting, $visited);
            }
        }
        unset($visiting[$key]);
        $visited[$key] = true;
    }

    /** @param array<string,mixed> $formula @return list<string> */
    private function formulaFields(array $formula): array
    {
        if (isset($formula['field'])) {
            return [(string) $formula['field']];
        }
        if (($formula['op'] ?? '') === 'dateDiffDays') {
            return [(string) $formula['from'], (string) $formula['to']];
        }
        if (($formula['op'] ?? '') === 'sumColumn') {
            return [(string) $formula['field']];
        }
        $fields = [];
        foreach ((array) ($formula['args'] ?? []) as $arg) {
            $fields = [...$fields, ...$this->formulaFields((array) $arg)];
        }

        return $fields;
    }

    /** @param array<string,mixed> $formula @param array<string,array<string,mixed>> $fields */
    private function validateFormulaReferences(array $formula, array $fields, string $label): void
    {
        if (isset($formula['field'])) {
            $field = (string) $formula['field'];
            if (! isset($fields[$field])) {
                throw new InvalidArgumentException("usa o campo «{$field}», que não existe mais neste formulário.");
            }

            return;
        }
        if (($formula['op'] ?? '') === 'dateDiffDays') {
            foreach ([$formula['from'], $formula['to']] as $field) {
                if (! isset($fields[$field])) {
                    throw new InvalidArgumentException("usa o campo «{$field}», que não existe mais neste formulário.");
                }
            }

            return;
        }
        if (($formula['op'] ?? '') === 'sumColumn') {
            $grid = $fields[$formula['field']] ?? null;
            if ($grid === null || ($grid['type'] ?? '') !== 'datagrid') {
                throw new InvalidArgumentException("usa a tabela «{$formula['field']}», que não existe neste formulário.");
            }
            $children = (array) ($grid['components'] ?? []);
            if (! isset(FormioSchema::fieldMap(['components' => $children])[$formula['column']])) {
                throw new InvalidArgumentException("usa a coluna «{$formula['column']}», que não existe na tabela.");
            }

            return;
        }
        foreach ((array) ($formula['args'] ?? []) as $arg) {
            $this->validateFormulaReferences($arg, $fields, $label);
        }
    }

    /**
     * @param  array<mixed>  $list  vindo do JSON do builder (não necessariamente lista)
     * @param  array<string,bool>  $keys  chaves já usadas no escopo de dados
     * @return list<array<string,mixed>>
     */
    private function sanitizeList(array $list, int $depth, array &$keys, string $path): array
    {
        $out = [];
        foreach (array_values($list) as $i => $component) {
            if (! is_array($component)) {
                continue;
            }
            $clean = $this->sanitizeComponent($component, $depth, $keys, "$path.$i");
            if ($clean !== null) {
                $out[] = $clean;
            }
        }

        return $out;
    }

    /**
     * @param  array<string,mixed>  $c
     * @param  array<string,bool>  $keys
     * @return array<string,mixed>|null
     */
    private function sanitizeComponent(array $c, int $depth, array &$keys, string $path): ?array
    {
        $this->count++;
        $type = (string) ($c['type'] ?? '');
        $key = (string) ($c['key'] ?? '');
        // rótulo das mensagens: texto puro; sem rótulo, a chave técnica
        $label = FormioSchema::messageLabel(is_string($c['label'] ?? null) ? self::plainText($c['label'], 500) : '', $key);
        $ref = $key !== '' ? $key : $path;

        if ($type === 'button') {
            return null; // o botão de envio é da aplicação, não do schema
        }
        if (! in_array($type, FormioSchema::allowedTypes(), true)) {
            $this->errors[$ref][] = "Componente \"$label\" do tipo \"$type\" não é suportado nesta versão do produto.";

            return null;
        }
        if ($depth > config('bpm.designer.max_depth')) {
            $this->errors[$ref][] = 'Aninhamento de componentes acima do limite.';

            return null;
        }

        foreach (self::FORBIDDEN_KEYS as $forbidden) {
            unset($c[$forbidden]);
        }
        foreach (self::TEXT_KEYS as $textKey) {
            if (isset($c[$textKey])) {
                $c[$textKey] = is_string($c[$textKey]) ? self::plainText($c[$textKey], 500) : '';
            }
        }

        // Data/hora: o Form.io executa a função de datas bloqueadas e toda data que não seja literal (ex.: "moment()").
        if (isset($c['datePicker'])) {
            $picker = is_array($c['datePicker']) ? $c['datePicker'] : [];
            unset($picker['disableFunction']);
            foreach (['minDate', 'maxDate'] as $limit) {
                if (array_key_exists($limit, $picker)) {
                    $picker[$limit] = self::dateLiteral($picker[$limit]);
                }
            }
            $c['datePicker'] = $picker;
        }
        if (array_key_exists('defaultDate', $c)) {
            $c['defaultDate'] = self::dateLiteral($c['defaultDate']) ?? '';
        }

        // Campo simples com vários valores: o SubmissionProcessor recusa lista e a etapa não conclui. Para repetir um
        // campo, o designer usa o Repetidor. Sai em silêncio, como as demais propriedades, para o rascunho antigo
        // com a opção ligada voltar a salvar.
        if ($type !== 'select' && in_array($type, FormioSchema::SCALAR_INPUTS, true)
            && ! in_array($c['multiple'] ?? false, [false, null, 0, 0.0, ''], true)) {
            unset($c['multiple']);
        }

        if (isset($c['validate']) && is_array($c['validate'])) {
            unset($c['validate']['custom'], $c['validate']['customPrivate'], $c['validate']['json'], $c['validate']['customMessage']);
            if (isset($c['validate']['pattern']) && $c['validate']['pattern'] !== '') {
                $pattern = (string) $c['validate']['pattern'];
                if (mb_strlen($pattern) > 200 || @preg_match('/'.str_replace('/', '\/', $pattern).'/u', '') === false) {
                    $this->errors[$ref][] = "Padrão (regex) inválido em \"$label\".";
                }
            }
        }

        if (isset($c['conditional'])) {
            $c['conditional'] = $this->sanitizeConditional($c['conditional'], $ref, $label);
        }

        // M06: CPF nasce sensível (a pessoa pode desmarcar); CNPJ não
        if ($type === 'cpf' && ! isset($c['properties']['tmsaSensitive'])) {
            $c['properties']['tmsaSensitive'] = 'true';
        }
        if ($type !== 'datagrid') {
            unset($c['totals']);
        }
        if ($type !== 'person') {
            unset($c['limitGroup'], $c['allowGroups']);
        }

        if (isset($c['properties'])) {
            $c['properties'] = $this->sanitizeProperties((array) $c['properties'], $ref, $label);
            if (PublicPayload::exposed($c) && ! PublicPayload::eligible($c)) {
                $this->errors[$ref][] = "O campo \"$label\" é sensível ou de um tipo que não pode ser exposto na API.";
            }
            // M11: valor de campo sensível nunca entra na busca global
            if (InstanceSearch::searchable($c) && SensitiveData::isSensitive($c)) {
                $this->errors[$ref][] = "O campo \"$label\" é sensível e não pode ser pesquisável.";
            }
        }

        if (in_array($type, FormioSchema::INPUTS, true)) {
            if (! preg_match(FormioSchema::KEY_PATTERN, $key)) {
                $this->errors[$ref][] = "A chave técnica \"$key\" de \"$label\" é inválida (use letras, números e _ iniciando por letra).";
            } elseif (in_array(strtolower($key), FormioSchema::RESERVED_KEYS, true) || str_starts_with(strtolower($key), 'tmsa')) {
                $this->errors[$ref][] = "A chave técnica \"$key\" é reservada pelo sistema.";
            } elseif (isset($keys[$key])) {
                $this->errors[$ref][] = "A chave técnica \"$key\" está repetida no formulário.";
            } else {
                $keys[$key] = true;
            }
            $c['input'] = true;
        }

        switch ($type) {
            case 'select':
                $dataSrc = $c['dataSrc'] ?? 'values';
                if ($dataSrc !== 'values') {
                    $this->errors[$ref][] = "A lista \"$label\" deve usar valores fixos (fontes externas não são permitidas).";
                }
                $c['dataSrc'] = 'values';
                $c['data'] = ['values' => $this->sanitizeOptions((array) ($c['data']['values'] ?? []))];
                $c['widget'] = 'choicesjs';
                break;
            case 'radio':
            case 'selectboxes':
                // só opções fixas: com fonte por URL o Form.io busca as opções e interpola a URL como template
                $c['values'] = $this->sanitizeOptions((array) ($c['values'] ?? []));
                if (isset($c['dataSrc'])) {
                    $c['dataSrc'] = 'values';
                }
                unset($c['data']);
                break;
            case 'textfield':
            case 'textarea':
                // em leitura, qualquer formato que não seja "plain" exibe como HTML o que a pessoa digitou
                $c['inputFormat'] = 'plain';
                break;
            case 'file':
                $c['storage'] = 'tmsa';
                $c['webcam'] = false;
                // o Form.io interpola os limites como template: só tamanho (ex.: 20MB)
                $c['fileMaxSize'] = self::fileSize($c['fileMaxSize'] ?? null) ?? '20MB';
                if (array_key_exists('fileMinSize', $c)) {
                    $c['fileMinSize'] = self::fileSize($c['fileMinSize']) ?? '0KB';
                }
                break;
            case 'time':
                // campo nativo do HTML5; o dado é sempre 24 horas (HH:mm ou HH:mm:ss)
                $c['inputType'] = 'time';
                $c['format'] = 'HH:mm';
                $c['dataFormat'] = in_array($c['dataFormat'] ?? null, ['HH:mm', 'HH:mm:ss'], true) ? $c['dataFormat'] : 'HH:mm';
                unset($c['inputMask']);
                break;
            case 'content':
                $c['html'] = self::html($c['html'] ?? '');
                $c['input'] = false;
                break;
            case 'htmlelement':
                $c['content'] = self::html($c['content'] ?? '');
                $c['tag'] = in_array($c['tag'] ?? 'p', ['p', 'div', 'span', 'h3', 'h4', 'h5', 'small', 'hr'], true) ? $c['tag'] : 'p';
                $c['attrs'] = [];
                $c['input'] = false;
                break;
            case 'axlookup':
                $source = (string) ($c['lookupSource'] ?? '');
                if (! array_key_exists($source, $this->lookupSources())) {
                    $this->errors[$ref][] = "Selecione a fonte de consulta API de \"$label\".";
                }
                $c['fillMap'] = $this->sanitizeFillMap((array) ($c['fillMap'] ?? []), $source, $ref);
                break;
            case 'number':
            case 'currency':
                if (is_numeric($c['decimalLimit'] ?? null)) {
                    $c['decimalLimit'] = max(0, min(10, (int) $c['decimalLimit']));
                } else {
                    unset($c['decimalLimit']);
                }
                break;
            case 'cep':
                // só por conexão do catálogo de integrações; sem ela o endereço é preenchido à mão
                $source = (string) ($c['lookupSource'] ?? '');
                if ($source !== '' && (! str_starts_with($source, FieldCatalog::API_PREFIX) || ! array_key_exists($source, $this->lookupSources()))) {
                    $this->errors[$ref][] = "Escolha uma conexão do catálogo de integrações para a consulta de CEP de \"$label\".";
                    $source = '';
                }
                $c['lookupSource'] = $source;
                $c['fillMap'] = $source === '' ? [] : $this->sanitizeFillMap((array) ($c['fillMap'] ?? []), $source, $ref);
                break;
            case 'person':
                $limit = (string) ($c['limitGroup'] ?? '');
                if ($limit !== '' && ! BpmGroup::where('key', $limit)->exists()) {
                    $this->errors[$ref][] = "O grupo \"$limit\" escolhido em \"$label\" não existe.";
                }
                $c['limitGroup'] = $limit;
                // limitado a um grupo, só pessoas
                $c['allowGroups'] = $limit === '' && filter_var($c['allowGroups'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;
                break;
        }

        if (array_key_exists('calculation', $c)) {
            if (! in_array($type, ['number', 'currency'], true)) {
                $this->errors[$ref][] = "O campo calculado \"$label\" deve ser numérico ou moeda.";
            }
            try {
                $c['calculation'] = FormulaCompiler::normalize($c['calculation']);
            } catch (InvalidArgumentException $e) {
                $this->errors[$ref][] = "A fórmula do campo $label é inválida: {$e->getMessage()}";
            }
            $c['disabled'] = true;
            $c['validate']['required'] = false;
        }

        // Layouts e datagrid: sanitiza filhos.
        if ($type === 'columns') {
            $cols = [];
            foreach ((array) ($c['columns'] ?? []) as $col) {
                $col = is_array($col) ? $col : [];
                $cols[] = [
                    'components' => $this->sanitizeList((array) ($col['components'] ?? []), $depth + 1, $keys, "$path.columns"),
                    'width' => (int) ($col['width'] ?? 6),
                    'offset' => 0, 'push' => 0, 'pull' => 0, 'size' => $col['size'] ?? 'md',
                ];
            }
            $c['columns'] = $cols;
        } elseif (in_array($type, FormioSchema::LAYOUT, true)) {
            $c['components'] = $this->sanitizeList((array) ($c['components'] ?? []), $depth + 1, $keys, "$path.components");
        } elseif ($type === 'datagrid') {
            $rowKeys = [];
            $c['components'] = $this->sanitizeList((array) ($c['components'] ?? []), $depth + 1, $rowKeys, "$path.components");
            foreach (FormioSchema::dataComponents($c['components']) as $child) {
                if (($child['type'] ?? '') === 'datagrid') {
                    $this->errors[$ref][] = 'Repetidor dentro de repetidor não é suportado.';
                }
                if (($child['type'] ?? '') === 'consent') {
                    $this->errors[$ref][] = 'A ciência (li e concordo) não pode ficar dentro de um repetidor.';
                }
            }
            if (array_key_exists('totals', $c)) {
                $c['totals'] = $this->sanitizeTotals($c['totals'], $c['components'], $ref, $label);
            }
        }

        return $c;
    }

    /**
     * Tabela com totais (M06): soma por coluna numérica da própria tabela.
     *
     * @param  list<array<string,mixed>>  $children
     * @return list<array{column:string,label:string}>
     */
    private function sanitizeTotals(mixed $totals, array $children, string $ref, string $label): array
    {
        $columns = [];
        foreach (FormioSchema::dataComponents($children) as $child) {
            $columns[(string) $child['key']] = (string) $child['type'];
        }
        $out = [];
        foreach (array_slice(array_values((array) $totals), 0, 10) as $item) {
            $column = is_array($item) ? (string) ($item['column'] ?? '') : '';
            if (isset($out[$column])) {
                continue;
            }
            if (! in_array($columns[$column] ?? '', ['number', 'currency'], true)) {
                $this->errors[$ref][] = "A coluna \"$column\" da tabela \"$label\" não pode ter total: use uma coluna de número ou moeda.";

                continue;
            }
            $out[$column] = ['column' => $column, 'label' => self::plainText((string) ($item['label'] ?? ''), 80)];
        }

        return array_values($out);
    }

    /** @return array<string,mixed> */
    private function sanitizeConditional(mixed $cond, string $ref, string $label): array
    {
        if (! is_array($cond)) {
            return [];
        }
        $show = $cond['show'] ?? null;
        $show = $show === null || $show === '' ? null : filter_var($show, FILTER_VALIDATE_BOOLEAN);

        if (! empty($cond['conditions']) && is_array($cond['conditions'])) {
            // cortar mudaria a regra em silêncio (com "qualquer uma", some uma saída; com "todas", uma exigência)
            $total = count($cond['conditions']);
            if ($total > self::MAX_CONDITIONS) {
                $this->errors[$ref][] = "O campo \"$label\" tem $total condições; o máximo é ".self::MAX_CONDITIONS.'. Remova '.($total - self::MAX_CONDITIONS).' para salvar.';
            }
            $conditions = [];
            foreach ($cond['conditions'] as $rule) {
                $op = (string) ($rule['operator'] ?? '');
                $component = (string) ($rule['component'] ?? '');
                if (! in_array($op, self::CONDITION_OPERATORS, true)) {
                    $this->errors[$ref][] = "Operador de condição \"$op\" não suportado em \"$label\".";

                    continue;
                }
                if (! preg_match('/^[A-Za-z][A-Za-z0-9_.]{0,120}$/', $component)) {
                    $this->errors[$ref][] = "Condição de \"$label\" referencia um campo inválido.";

                    continue;
                }
                $value = $rule['value'] ?? null;
                $conditions[] = ['component' => $component, 'operator' => $op, 'value' => is_scalar($value) || $value === null ? $value : null];
            }

            return [
                'show' => $show ?? true,
                'conjunction' => ($cond['conjunction'] ?? 'all') === 'any' ? 'any' : 'all',
                'conditions' => $conditions,
            ];
        }

        if (! empty($cond['when'])) {
            return ['show' => $show ?? true, 'when' => (string) $cond['when'], 'eq' => is_scalar($cond['eq'] ?? null) ? (string) $cond['eq'] : ''];
        }

        return ['show' => null, 'when' => null, 'eq' => ''];
    }

    /** @return array<string,string> */
    private function sanitizeProperties(array $props, string $ref, string $label): array
    {
        $out = [];
        foreach ($props as $k => $v) {
            if (! is_string($k) || ! preg_match('/^[A-Za-z][A-Za-z0-9_]{0,40}$/', $k) || ! is_scalar($v)) {
                continue;
            }
            $v = mb_substr(strip_tags((string) $v), 0, 200);
            if ($k === 'tmsaDisplay' && ! in_array($v, ['currency', 'number', 'percent'], true)) {
                $this->errors[$ref][] = "A forma de mostrar \"$v\" de \"$label\" não é suportada (use currency, number ou percent).";

                continue;
            }
            if ($k === 'tmsaAuto' && ! FieldCatalog::isValidAuto($v)) {
                $this->errors[$ref][] = "Preenchimento automático \"$v\" de \"$label\" não é suportado.";

                continue;
            }
            $out[$k] = $v;
        }

        return $out;
    }

    /** @return list<array{label:string,value:string}> */
    private function sanitizeOptions(array $options): array
    {
        $out = [];
        foreach (array_slice($options, 0, 200) as $o) {
            if (! is_array($o)) {
                continue;
            }
            $value = mb_substr(strip_tags((string) ($o['value'] ?? '')), 0, 120);
            if ($value === '') {
                continue;
            }
            $out[] = ['label' => self::plainText((string) ($o['label'] ?? $value), 200), 'value' => $value];
        }

        return $out;
    }

    /**
     * Texto puro, sem tag e sem template. As entidades são decodificadas antes porque o navegador as decodifica:
     * a dica vai para um atributo, é relida dele e interpolada de novo, e "&#123;&#123;" chegaria lá como "{{".
     */
    private static function plainText(string $text, int $max): string
    {
        do {
            $before = $text;
            $text = self::withoutTemplates(strip_tags(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        } while ($text !== $before);

        // referência numérica sem ";" (o PHP não decodifica, o navegador decodifica)
        return mb_substr(trim((string) preg_replace('/&+(?=#)/', '', $text)), 0, $max);
    }

    /** HTML por lista branca e sem template. Tirar uma tag ou um template pode juntar "{" com "{", por isso repete. */
    private static function html(mixed $html): string
    {
        $html = is_string($html) ? $html : '';
        for ($i = 0; $i < 5; $i++) {
            $html = HtmlSanitizer::clean(self::withoutTemplates($html));
            if (! preg_match('/\{[{%]/', $html)) {
                return $html;
            }
        }

        return '';
    }

    /** Remove a sintaxe de template do Form.io ({{ }}, {{{ }}} e {% %}), inclusive aberturas sem fechamento. */
    private static function withoutTemplates(string $text): string
    {
        do {
            $before = $text;
            $text = (string) preg_replace(['/\{\{.*?\}\}|\{%.*?%\}/s', '/\{[{%]/'], ['', '{'], $text);
        } while ($text !== $before);

        return $text;
    }

    /** Data literal (AAAA-MM-DD, com hora opcional). O Form.io executa como JavaScript o que não for data. */
    private static function dateLiteral(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})?)?$/', $value)
            ? $value
            : null;
    }

    /** Tamanho de arquivo do Form.io (ex.: 20MB, 512KB). */
    private static function fileSize(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d+(\.\d+)?\s*(B|KB|MB|GB)$/i', trim($value)) ? trim($value) : null;
    }

    /** @var array<string, array<string,mixed>>|null fontes de consulta (fixas + publicadas no catálogo de integrações) */
    private ?array $lookupMemo = null;

    /** @return array<string, array<string,mixed>> */
    private function lookupSources(): array
    {
        return $this->lookupMemo ??= FieldCatalog::lookupSources();
    }

    /** @return list<array{from:string,to:string}> */
    private function sanitizeFillMap(array $map, string $source, string $ref): array
    {
        $fields = $this->lookupSources()[$source]['fields'] ?? [];
        $out = [];
        foreach (array_slice($map, 0, 10) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $from = (string) ($row['from'] ?? '');
            $to = (string) ($row['to'] ?? '');
            if ($from === '' && $to === '') {
                continue;
            }
            if (! array_key_exists($from, $fields) || ! preg_match(FormioSchema::KEY_PATTERN, $to)) {
                $this->errors[$ref][] = "Mapeamento de consulta API inválido ($from → $to).";

                continue;
            }
            $out[] = ['from' => $from, 'to' => $to];
        }

        return $out;
    }
}
