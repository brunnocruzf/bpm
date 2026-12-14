<?php

namespace App\Forms;

use App\Identity\EmployeeDirectory;
use App\Integrations\IntegrationUnavailable;
use App\Integrations\LookupAmbiguous;
use App\Integrations\LookupRunner;
use App\Models\BpmGroup;
use App\Models\User;
use App\Support\ApiProblem;
use App\Support\SystemLabel;
use DateTimeImmutable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Validação servidor-side de submissões Form.io (o frontend nunca é a fonte de verdade).
 *
 * Pipeline:
 *  1. considera apenas chaves do schema (descarta o resto);
 *  2. campos somente leitura recebem o valor do contexto da instância (cópia, ex.: RACF ← atividade 01);
 *  3. consultas AX (axlookup) são reexecutadas e preenchem os campos destino;
 *  4. campos automáticos (usuário, área, data, sequência) são calculados no servidor;
 *  5. visibilidade condicional é avaliada; campos ocultos são descartados e não exigidos;
 *  6. tipos, obrigatoriedade, opções, tamanhos e anexos são validados.
 *
 * Alvos de consulta sem componente no formulário são referências do servidor: começam nulos, só recebem
 * valor se a consulta rodar (o navegador não consegue informá-los) e vão apenas para o contexto da instância.
 */
class SubmissionProcessor
{
    private const MAX_ROWS = 200;

    public function __construct(
        private readonly AutoFieldResolver $auto,
        private readonly LookupRunner $lookups,
    ) {}

    /** @param array<string,mixed> $schema @param array<string,mixed> $input */
    public function process(array $schema, array $input, SubmissionContext $ctx): ProcessedSubmission
    {
        $components = (array) ($schema['components'] ?? []);
        $fields = FormioSchema::dataComponents($components);
        $errors = [];
        $meta = ['lookups' => [], 'auto' => []];

        $fieldKeys = array_flip(array_column($fields, 'key'));
        $lookupTargets = [];
        $references = [];
        foreach ($fields as $c) {
            if (($c['type'] ?? '') === 'axlookup') {
                foreach ((array) ($c['fillMap'] ?? []) as $m) {
                    $lookupTargets[$m['to']] = true;
                    if (! isset($fieldKeys[$m['to']])) {
                        $references[$m['to']] = $c['key'];
                    }
                }
            }
        }

        // 1-2. valores brutos e cópias somente leitura
        $data = [];
        foreach ($fields as $c) {
            $key = $c['key'];
            if (isset($c['properties']['tmsaAuto']) || isset($lookupTargets[$key]) || array_key_exists('calculation', $c)) {
                $data[$key] = null;
            } elseif (! empty($c['disabled'])) {
                $data[$key] = $ctx->contextData[$key] ?? null;
            } else {
                $data[$key] = $input[$key] ?? null;
            }
        }

        // 3. consultas AX
        foreach ($fields as $c) {
            if (($c['type'] ?? '') !== 'axlookup') {
                continue;
            }
            $key = $c['key'];
            $value = is_scalar($data[$key]) ? trim((string) $data[$key]) : '';
            if ($value === '' || ! ConditionalEvaluator::isVisible($c, $data)) {
                continue;
            }
            $sourceKey = (string) ($c['lookupSource'] ?? '');
            $sources ??= FieldCatalog::lookupSources();
            $source = $sources[$sourceKey] ?? null;
            if (! $source) {
                continue;
            }
            $system = (string) ($source['system'] ?? SystemLabel::API);
            $the = SystemLabel::the($system);
            $in = SystemLabel::in($system);
            try {
                $result = $this->lookups->run($sourceKey, $value, $ctx->instance?->id);
            } catch (LookupAmbiguous $e) {
                $errors[$key][] = $e->getMessage();

                continue;
            } catch (IntegrationUnavailable $e) {
                if ($e->reason === 'not_configured') {
                    throw ApiProblem::unavailable("A consulta de \"{$c['label']}\" não está ativa no momento. Avise o administrador das integrações; seus dados não foram perdidos.");
                }
                throw ApiProblem::unavailable("Não foi possível consultar {$the} para \"{$c['label']}\". Seus dados não foram perdidos; tente novamente em instantes.");
            }
            if ($result === null) {
                $errors[$key][] = "\"$value\" não foi encontrado {$in}.";

                continue;
            }
            foreach ((array) ($c['fillMap'] ?? []) as $m) {
                $data[$m['to']] = $result[$m['from']] ?? null;
            }
            $meta['lookups'][$key] = [
                'source' => $c['lookupSource'],
                'value' => $value,
                'result' => EmployeeDirectory::withoutUserRefs($sourceKey, $result),
                'transport' => $this->lookups->transportName($sourceKey),
                'at' => now('UTC')->toIso8601String(),
            ];
        }

        // 3b. consultas dentro de linhas do datagrid: cada linha tem sua prÃ³pria matrÃ­cula e seus destinos.
        foreach ($fields as $c) {
            if (($c['type'] ?? '') !== 'datagrid' || ! empty($c['disabled'])) {
                continue;
            }
            $gridKey = (string) $c['key'];
            if (ConditionalEvaluator::isVisible($c, $data)) {
                $data[$gridKey] = $this->processGridLookups($c, $data[$gridKey] ?? null, $data, $meta, $errors, $ctx);
            }
        }

        // 3c. CEP: o servidor consulta a conexão do catálogo; sem resposta, o que a pessoa digitou vale
        $this->fillAddressesByCep($fields, $data, $meta, $ctx);

        // 4. campos automáticos
        foreach ($fields as $c) {
            if (isset($c['properties']['tmsaAuto'])) {
                $data[$c['key']] = $this->auto->resolve((string) $c['properties']['tmsaAuto'], $c['key'], $ctx, $data);
                $meta['auto'][$c['key']] = $c['properties']['tmsaAuto'];
            }
        }
        $this->stampConsents($fields, $data, $ctx);
        $this->calculateFields($fields, $data);

        // 5-6. duas passadas de visibilidade (campos ocultos podem afetar outras condições)
        $out = [];
        $hidden = [];
        $ignored = [];
        $this->walk($components, $data, null, true, $out, $hidden, $ignored, $ctx, '');
        foreach ($hidden as $key) {
            $data[$key] = null;
        }
        $out = [];
        $hidden = [];
        $this->walk($components, $data, null, true, $out, $hidden, $errors, $ctx, '');

        if ($errors) {
            throw ApiProblem::validation($errors);
        }

        // consulta oculta limpa a referência, mesmo que tenha rodado antes de a visibilidade ser recalculada
        $values = [];
        foreach ($references as $to => $lookupKey) {
            $values[$to] = in_array($lookupKey, $hidden, true) ? null : ($data[$to] ?? null);
        }
        if ($references !== []) {
            $meta['references'] = $references;
        }
        $totals = $this->gridTotals($fields, $out);
        if ($totals !== []) {
            $meta['totals'] = $totals;
        }

        return new ProcessedSubmission($out, array_values(array_unique($hidden)), $meta, $values);
    }

    /**
     * Pré-visualização dos valores do servidor para exibição (GET da tarefa): não consome sequência.
     *
     * @param  array<string,mixed>  $schema
     * @return array<string,mixed>
     */
    public function prefill(array $schema, SubmissionContext $ctx): array
    {
        $prefill = [];
        foreach (FormioSchema::dataComponents((array) ($schema['components'] ?? [])) as $c) {
            $key = $c['key'];
            if (isset($c['properties']['tmsaAuto'])) {
                $prefill[$key] = $this->auto->resolve((string) $c['properties']['tmsaAuto'], $key, $ctx);
            } elseif (array_key_exists($key, $ctx->contextData) && $ctx->contextData[$key] !== null) {
                $prefill[$key] = $ctx->contextData[$key];
            }
        }

        return $prefill;
    }

    /**
     * @param  list<array<string,mixed>>  $components
     * @param  array<string,mixed>  $data
     * @param  array<string,mixed>|null  $row
     * @param  array<string,mixed>  $out
     * @param  list<string>  $hidden
     * @param  array<string,list<string>>  $errors
     */
    private function walk(array $components, array $data, ?array $row, bool $parentVisible, array &$out, array &$hidden, array &$errors, SubmissionContext $ctx, string $prefix): void
    {
        foreach ($components as $c) {
            $type = (string) ($c['type'] ?? '');
            $visible = $parentVisible && ConditionalEvaluator::isVisible($c, $data, $row);

            if (in_array($type, FormioSchema::LAYOUT, true)) {
                $this->walk(FormioSchema::children($c), $data, $row, $visible, $out, $hidden, $errors, $ctx, $prefix);

                continue;
            }
            if (! in_array($type, FormioSchema::INPUTS, true)) {
                continue;
            }

            $key = (string) $c['key'];
            $value = $row !== null ? ($row[$key] ?? null) : ($data[$key] ?? null);
            if (! $visible) {
                if ($row === null) {
                    $hidden[] = $key;
                }

                continue;
            }

            if ($type === 'datagrid') {
                $out[$key] = $this->validateGrid($c, $value, $data, $errors, $ctx, $prefix.$key);

                continue;
            }

            [$normalized, $fieldErrors] = $this->validateValue($c, $value, $ctx);
            foreach ($fieldErrors as $e) {
                $errors[$prefix.$key][] = $e;
            }
            $out[$key] = $normalized;
        }
    }

    /**
     * @param  array<string,list<string>>  $errors
     * @return list<array<string,mixed>>
     */
    private function validateGrid(array $c, mixed $value, array $data, array &$errors, SubmissionContext $ctx, string $path): array
    {
        $rows = is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
        $label = $c['label'] ?? $c['key'];
        $validate = (array) ($c['validate'] ?? []);

        if (count($rows) > self::MAX_ROWS) {
            $errors[$path][] = "\"$label\" aceita no máximo ".self::MAX_ROWS.' linhas.';
            $rows = array_slice($rows, 0, self::MAX_ROWS);
        }
        if (! empty($validate['required']) && $rows === []) {
            $errors[$path][] = "Adicione pelo menos uma linha em \"$label\".";
        }
        if (! empty($validate['minLength']) && count($rows) < (int) $validate['minLength']) {
            $errors[$path][] = "\"$label\" exige no mínimo {$validate['minLength']} linha(s).";
        }
        if (! empty($validate['maxLength']) && count($rows) > (int) $validate['maxLength']) {
            $errors[$path][] = "\"$label\" aceita no máximo {$validate['maxLength']} linha(s).";
        }

        $out = [];
        foreach ($rows as $i => $row) {
            $this->calculateFields(FormioSchema::dataComponents((array) ($c['components'] ?? [])), $row, $data);
            $rowOut = [];
            $rowHidden = [];
            $this->walk((array) ($c['components'] ?? []), $data, $row, true, $rowOut, $rowHidden, $errors, $ctx, "{$path}[$i].");
            $out[] = $rowOut;
        }

        return $out;
    }

    /**
     * @param  list<array<string,mixed>>  $fields
     * @param  array<string,mixed>  $data
     * @param  array<string,mixed>|null  $outerData
     */
    private function calculateFields(array $fields, array &$data, ?array $outerData = null): void
    {
        $calculated = [];
        foreach ($fields as $field) {
            if (array_key_exists('calculation', $field)) {
                $calculated[(string) $field['key']] = (array) $field['calculation'];
            }
        }
        $resolving = [];
        $resolve = function (string $key) use (&$resolve, &$data, &$calculated, &$resolving, $outerData): ?float {
            if (! array_key_exists($key, $calculated)) {
                $value = $data[$key] ?? ($outerData[$key] ?? null);

                return is_numeric($value) ? (float) $value : null;
            }
            if (isset($resolving[$key])) {
                return null;
            }
            $resolving[$key] = true;
            $value = $this->evaluateFormula($calculated[$key], $data, $outerData ?? $data, $resolve);
            unset($resolving[$key]);
            $data[$key] = $value;

            return $value;
        };
        foreach (array_keys($calculated) as $key) {
            $resolve($key);
        }
    }

    /** @param array<string,mixed> $formula @param callable(string):?float $resolve */
    private function evaluateFormula(array $formula, array $data, array $grids, callable $resolve): ?float
    {
        if (isset($formula['field'])) {
            return $resolve((string) $formula['field']);
        }
        if (array_key_exists('number', $formula)) {
            return (float) $formula['number'];
        }
        if (($formula['op'] ?? '') === 'dateDiffDays') {
            $from = $data[$formula['from']] ?? null;
            $to = $data[$formula['to']] ?? null;
            if (! is_string($from) || ! is_string($to) || $from === '' || $to === '') {
                return null;
            }
            try {
                $fromDate = new DateTimeImmutable($from);
                $toDate = new DateTimeImmutable($to);

                return (float) $fromDate->diff($toDate)->days * ($toDate >= $fromDate ? 1 : -1);
            } catch (Throwable) {
                return null;
            }
        }
        if (($formula['op'] ?? '') === 'sumColumn') {
            $rows = $grids[$formula['field']] ?? null;
            if (! is_array($rows)) {
                return null;
            }
            $sum = 0.0;
            foreach ($rows as $row) {
                if (! is_array($row) || ! is_numeric($row[$formula['column']] ?? null)) {
                    return null;
                }
                $sum += (float) $row[$formula['column']];
            }

            return $sum;
        }
        $values = [];
        foreach ((array) ($formula['args'] ?? []) as $arg) {
            $value = $this->evaluateFormula($arg, $data, $grids, $resolve);
            if ($value === null) {
                return null;
            }
            $values[] = $value;
        }

        return match ($formula['op'] ?? '') {
            'add' => array_sum($values),
            'subtract' => $this->foldValues($values, fn (float $a, float $b): float => $a - $b),
            'multiply' => $this->foldValues($values, fn (float $a, float $b): float => $a * $b),
            'divide' => $this->divideValues($values),
            'min' => min(...$values),
            'max' => max(...$values),
            'round' => round($values[0] ?? 0, (int) ($formula['decimals'] ?? 0)),
            default => null,
        };
    }

    /** @param list<float> $values @param callable(float,float):float $operation */
    private function foldValues(array $values, callable $operation): ?float
    {
        $result = array_shift($values);
        foreach ($values as $value) {
            $result = $operation($result, $value);
        }

        return $result;
    }

    /** @param list<float> $values */
    private function divideValues(array $values): ?float
    {
        $result = array_shift($values);
        foreach ($values as $value) {
            if ($value == 0.0) {
                return null;
            }
            $result /= $value;
        }

        return $result;
    }

    /**
     * Reexecuta os axlookup de cada linha e ignora valores de destino enviados pelo navegador.
     * ReferÃªncias de usuÃ¡rio em linhas ficam no dado da grade (quando hÃ¡ campo no schema), nunca em `references`.
     *
     * @param  array<string,mixed>  $grid
     * @param  array<string,mixed>  $data
     * @param  array<string,mixed>  $meta
     * @param  array<string,list<string>>  $errors
     * @return list<array<string,mixed>>
     */
    private function processGridLookups(array $grid, mixed $value, array $data, array &$meta, array &$errors, SubmissionContext $ctx): array
    {
        $rows = is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
        $children = FormioSchema::dataComponents((array) ($grid['components'] ?? []));
        $lookups = array_values(array_filter($children, fn (array $component) => ($component['type'] ?? '') === 'axlookup'));
        if ($lookups === []) {
            return $rows;
        }

        $gridKey = (string) $grid['key'];
        foreach ($rows as $i => &$row) {
            // O limite de linhas tambÃ©m limita as consultas disparadas pelo servidor.
            if ($i >= self::MAX_ROWS) {
                break;
            }
            foreach ($lookups as $lookup) {
                foreach ((array) ($lookup['fillMap'] ?? []) as $mapping) {
                    $target = (string) ($mapping['to'] ?? '');
                    if ($target !== '') {
                        $row[$target] = null;
                    }
                }

                if (! ConditionalEvaluator::isVisible($lookup, $data, $row)) {
                    continue;
                }
                $lookupKey = (string) ($lookup['key'] ?? '');
                $raw = $row[$lookupKey] ?? null;
                $lookupValue = is_scalar($raw) ? trim((string) $raw) : '';
                if ($lookupValue === '') {
                    continue;
                }

                $sourceKey = (string) ($lookup['lookupSource'] ?? '');
                $sources ??= FieldCatalog::lookupSources();
                $source = $sources[$sourceKey] ?? null;
                if (! $source) {
                    continue;
                }
                $system = (string) ($source['system'] ?? SystemLabel::API);
                $the = SystemLabel::the($system);
                $in = SystemLabel::in($system);
                try {
                    $result = $this->lookups->run($sourceKey, $lookupValue, $ctx->instance?->id);
                } catch (LookupAmbiguous $e) {
                    $errors["{$gridKey}[$i].{$lookupKey}"][] = $e->getMessage();

                    continue;
                } catch (IntegrationUnavailable $e) {
                    if ($e->reason === 'not_configured') {
                        throw ApiProblem::unavailable("A consulta de \"{$lookup['label']}\" nÃ£o estÃ¡ ativa no momento. Avise o administrador das integraÃ§Ãµes; seus dados nÃ£o foram perdidos.");
                    }
                    throw ApiProblem::unavailable("Não foi possível consultar {$the} para \"{$lookup['label']}\". Seus dados não foram perdidos; tente novamente em instantes.");
                }

                if ($result === null) {
                    $errors["{$gridKey}[$i].{$lookupKey}"][] = "\"$lookupValue\" não foi encontrado {$in}.";

                    continue;
                }
                foreach ((array) ($lookup['fillMap'] ?? []) as $mapping) {
                    $target = (string) ($mapping['to'] ?? '');
                    if ($target !== '') {
                        $row[$target] = $result[$mapping['from']] ?? null;
                    }
                }
                $meta['lookups']["{$gridKey}[$i].{$lookupKey}"] = [
                    'source' => $sourceKey,
                    'value' => $lookupValue,
                    'result' => EmployeeDirectory::withoutUserRefs($sourceKey, $result),
                    'transport' => $this->lookups->transportName($sourceKey),
                    'at' => now('UTC')->toIso8601String(),
                ];
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * CEP (M06): com uma conexão do catálogo escolhida, o servidor consulta e preenche os campos do mapa. A pessoa
     * nunca fica sem conseguir enviar: conexão inativa, fora do ar ou CEP não encontrado deixam o endereço digitado.
     *
     * @param  list<array<string,mixed>>  $fields
     * @param  array<string,mixed>  $data
     * @param  array<string,mixed>  $meta
     */
    private function fillAddressesByCep(array $fields, array &$data, array &$meta, SubmissionContext $ctx): void
    {
        $fieldKeys = array_flip(array_column($fields, 'key'));
        foreach ($fields as $c) {
            $source = (string) ($c['lookupSource'] ?? '');
            if (($c['type'] ?? '') !== 'cep' || $source === '' || ! str_starts_with($source, FieldCatalog::API_PREFIX) || ! ConditionalEvaluator::isVisible($c, $data)) {
                continue;
            }
            $key = (string) $c['key'];
            $cep = is_string($data[$key]) ? FormValueRules::cep($data[$key]) : null;
            if ($cep === null) {
                continue;
            }
            try {
                $result = $this->lookups->run($source, FormValueRules::digits($cep), $ctx->instance?->id);
                $status = $result === null ? 'not_found' : 'ok';
            } catch (Throwable) {
                $result = null;
                $status = 'unavailable';
            }
            $meta['cep'][$key] = ['source' => $source, 'status' => $status, 'at' => now('UTC')->toIso8601String()];
            foreach ((array) ($c['fillMap'] ?? []) as $m) {
                $to = (string) ($m['to'] ?? '');
                $value = $result[(string) ($m['from'] ?? '')] ?? null;
                if (isset($fieldKeys[$to]) && is_scalar($value) && trim((string) $value) !== '') {
                    $data[$to] = trim((string) $value);
                }
            }
        }
    }

    /**
     * Ciência (M06): quem marca a caixa fica registrado com nome, data e hora pelo servidor. A ciência que já está
     * na solicitação (ex.: etapa devolvida) permanece com o autor e a hora originais; o navegador não informa nenhum dos dois.
     *
     * @param  list<array<string,mixed>>  $fields
     * @param  array<string,mixed>  $data
     */
    private function stampConsents(array $fields, array &$data, SubmissionContext $ctx): void
    {
        foreach ($fields as $c) {
            if (($c['type'] ?? '') !== 'consent') {
                continue;
            }
            $key = (string) $c['key'];
            $previous = $ctx->contextData[$key] ?? null;
            if (is_array($previous) && ! empty($previous['accepted']) && isset($previous['at'])) {
                $given = true;
            } else {
                $input = $data[$key];
                $given = $input === true || (is_array($input) && ! empty($input['accepted']));
                $previous = null;
            }
            $data[$key] = ! $given ? null : ($previous !== null
                ? ['accepted' => true, 'userId' => $previous['userId'] ?? null, 'userName' => $previous['userName'] ?? null, 'at' => $previous['at']]
                : ['accepted' => true, 'userId' => $ctx->user->id, 'userName' => $ctx->user->name, 'at' => now('UTC')->toIso8601String()]);
        }
    }

    /**
     * Soma por coluna das tabelas com totais (M06), sobre as linhas já validadas.
     *
     * @param  list<array<string,mixed>>  $fields
     * @param  array<string,mixed>  $out
     * @return array<string,array<string,int|float>>
     */
    private function gridTotals(array $fields, array $out): array
    {
        $totals = [];
        foreach ($fields as $c) {
            $key = (string) $c['key'];
            if (($c['type'] ?? '') !== 'datagrid' || empty($c['totals']) || ! isset($out[$key])) {
                continue;
            }
            foreach ((array) $c['totals'] as $column) {
                $name = (string) ($column['column'] ?? '');
                $sum = 0;
                foreach ((array) $out[$key] as $row) {
                    $sum += is_numeric($row[$name] ?? null) ? $row[$name] : 0;
                }
                $totals[$key][$name] = is_float($sum) ? round($sum, 10) : $sum;
            }
        }

        return $totals;
    }

    /** Pessoa ou grupo (M06): UUID de usuário ativo ou chave de grupo existente. @return list<string> */
    private function personErrors(array $c, string $value, string $label): array
    {
        $limitGroup = (string) ($c['limitGroup'] ?? '');
        $allowGroups = ($c['allowGroups'] ?? true) !== false && $limitGroup === '';
        $invalid = [$allowGroups ? "Escolha uma pessoa ou grupo ativo em \"$label\"." : "Escolha uma pessoa ativa em \"$label\"."];

        if (Str::isUuid($value)) {
            $user = User::find(strtolower($value));
            if (! $user || $user->is_active === false || $user->account_enabled === false) {
                return $invalid;
            }
            if ($limitGroup !== '' && ! in_array($limitGroup, (array) ($user->groups ?? []), true)) {
                return ["A pessoa escolhida em \"$label\" não faz parte do grupo $limitGroup."];
            }

            return [];
        }

        return $allowGroups && BpmGroup::where('key', $value)->exists() ? [] : $invalid;
    }

    /** @return array{0:mixed,1:list<string>} */
    private function validateValue(array $c, mixed $value, SubmissionContext $ctx): array
    {
        $type = (string) $c['type'];
        $label = (string) ($c['label'] ?? $c['key']);
        $validate = (array) ($c['validate'] ?? []);
        $required = ! empty($validate['required']);
        $errors = [];

        if (is_string($value) && in_array($type, ['textfield', 'email', 'phoneNumber', 'axlookup', 'time', 'cpf', 'cnpj', 'cep', 'person'], true)) {
            $value = trim($value);
        }

        if ($type === 'consent') {
            $given = is_array($value) && ! empty($value['accepted']);

            return [$given ? $value : null, $required && ! $given ? ["Marque \"$label\"."] : []];
        }

        // Valores vazios
        $empty = $value === null || $value === '' || $value === [];
        if ($type === 'checkbox') {
            $bool = is_bool($value) ? $value : ($value === null || $value === '' ? false : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE));
            if ($bool === null) {
                return [false, ["Valor inválido em \"$label\"."]];
            }

            return [$bool, $required && ! $bool ? ["Marque \"$label\"."] : []];
        }
        if ($type === 'selectboxes' && is_array($value) && ! in_array(true, $value, true)) {
            $empty = true;
        }
        if ($empty) {
            $emptyValue = in_array($type, ['file', 'selectboxes'], true) || ($type === 'select' && ! empty($c['multiple'])) ? [] : null;

            return [$emptyValue, $required ? ["Preencha \"$label\"."] : []];
        }

        switch ($type) {
            case 'textfield':
            case 'textarea':
            case 'email':
            case 'axlookup':
                if (is_int($value) || is_float($value)) {
                    $value = (string) $value;
                }
                if (! is_string($value)) {
                    return [null, ["Valor inválido em \"$label\"."]];
                }
                $max = (int) ($validate['maxLength'] ?? 0) ?: ($type === 'textarea' ? 10000 : 1000);
                $max = min($max, 20000);
                if (mb_strlen($value) > $max) {
                    $errors[] = "\"$label\" aceita no máximo $max caracteres.";
                }
                if (! empty($validate['minLength']) && mb_strlen($value) < (int) $validate['minLength']) {
                    $errors[] = "\"$label\" exige no mínimo {$validate['minLength']} caracteres.";
                }
                if (! empty($validate['pattern']) && ! $this->matchesPattern((string) $validate['pattern'], $value)) {
                    $errors[] = "\"$label\" está em formato inválido.";
                }
                if ($type === 'email' && ! filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    $errors[] = "\"$label\" deve ser um e-mail válido.";
                }

                return [$value, $errors];

            case 'phoneNumber':
                $phone = is_string($value) ? FormValueRules::phone($value) : null;

                return $phone === null ? [null, ['Informe o telefone com DDD, por exemplo (11) 99999-9999.']] : [$phone, []];

            case 'cpf':
                $cpf = is_string($value) ? FormValueRules::cpf($value) : null;

                return $cpf === null ? [null, ['O CPF informado não é válido. Confira os números.']] : [$cpf, []];

            case 'cnpj':
                $cnpj = is_string($value) ? FormValueRules::cnpj($value) : null;

                return $cnpj === null ? [null, ['O CNPJ informado não é válido. Confira os números.']] : [$cnpj, []];

            case 'cep':
                $cep = is_string($value) ? FormValueRules::cep($value) : null;

                return $cep === null ? [null, ['O CEP informado não é válido. Informe os 8 números, por exemplo 01310-100.']] : [$cep, []];

            case 'person':
                if (! is_string($value)) {
                    return [null, ["Valor inválido em \"$label\"."]];
                }

                return [Str::isUuid($value) ? strtolower($value) : $value, $this->personErrors($c, $value, $label)];

            case 'number':
            case 'currency':
                $n = FormValueRules::number($value);
                if ($n === null) {
                    return [null, ["\"$label\" deve ser numérico."]];
                }
                if (isset($c['decimalLimit']) && is_numeric($c['decimalLimit'])) {
                    $places = max(0, min(10, (int) $c['decimalLimit']));
                    if (is_float($n) && abs(round($n, $places) - $n) > 1e-9) {
                        $errors[] = $places === 0 ? "\"$label\" aceita só números inteiros." : "\"$label\" aceita no máximo $places ".($places === 1 ? 'casa decimal.' : 'casas decimais.');
                    }
                    $n = is_float($n) ? round($n, $places) : $n;
                }
                foreach (['min' => ['mínimo', fn ($v) => $n < $v], 'max' => ['máximo', fn ($v) => $n > $v]] as $bound => [$word, $breaks]) {
                    if (isset($validate[$bound]) && is_numeric($validate[$bound]) && $breaks((float) $validate[$bound])) {
                        $shown = $type === 'currency' ? 'R$ '.number_format((float) $validate[$bound], 2, ',', '.') : FormValueRules::format((float) $validate[$bound]);
                        $errors[] = "\"$label\" deve ser no $word $shown.";
                    }
                }

                return [$n, $errors];

            case 'radio':
                $allowed = FormioSchema::optionValues($c);
                if (! is_scalar($value) || ! in_array((string) $value, $allowed, true)) {
                    return [null, ["Opção inválida em \"$label\"."]];
                }

                return [(string) $value, []];

            case 'select':
                $allowed = FormioSchema::optionValues($c);
                if (! empty($c['multiple'])) {
                    $list = is_array($value) ? array_values($value) : [$value];
                    foreach ($list as $v) {
                        if (! is_scalar($v) || ! in_array((string) $v, $allowed, true)) {
                            return [[], ["Opção inválida em \"$label\"."]];
                        }
                    }

                    return [array_map('strval', $list), []];
                }
                if (! is_scalar($value) || ! in_array((string) $value, $allowed, true)) {
                    return [null, ["Opção inválida em \"$label\"."]];
                }

                return [(string) $value, []];

            case 'selectboxes':
                $allowed = FormioSchema::optionValues($c);
                $normalized = [];
                foreach ($allowed as $option) {
                    $normalized[$option] = ! empty($value[$option]);
                }
                if (array_diff(array_keys((array) $value), $allowed) !== []) {
                    $errors[] = "Opção inválida em \"$label\".";
                }

                return [$normalized, $errors];

            case 'time':
                if (! is_string($value) || ! preg_match(FormioSchema::TIME_PATTERN, $value)) {
                    return [null, ["Hora inválida em \"$label\" (use HH:MM)."]];
                }

                return [$value, []];

            case 'datetime':
                if (! is_string($value)) {
                    return [null, ["Data inválida em \"$label\"."]];
                }
                try {
                    new DateTimeImmutable($value);
                } catch (Throwable) {
                    return [null, ["Data inválida em \"$label\"."]];
                }

                return [$value, []];

            case 'file':
                $files = is_array($value) ? array_values($value) : [];
                if (empty($c['multiple']) && count($files) > 1) {
                    $errors[] = "\"$label\" aceita apenas um arquivo.";
                }
                $canonical = [];
                foreach (array_slice($files, 0, 20) as $file) {
                    $id = is_array($file) ? (string) ($file['data']['attachmentId'] ?? '') : '';
                    $resolved = $id !== '' && $ctx->resolveAttachment ? ($ctx->resolveAttachment)($id, (string) $c['key']) : null;
                    if ($resolved === null) {
                        $errors[] = "Anexo inválido ou sem permissão em \"$label\".";

                        continue;
                    }
                    $canonical[] = $resolved;
                }

                return [$canonical, $errors];
        }

        return [null, ["Tipo de campo não suportado em \"$label\"."]];
    }

    private function matchesPattern(string $pattern, string $value): bool
    {
        $previous = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '10000');
        try {
            return @preg_match('/^(?:'.str_replace('/', '\/', $pattern).')$/u', $value) === 1;
        } finally {
            ini_set('pcre.backtrack_limit', (string) $previous);
        }
    }
}
