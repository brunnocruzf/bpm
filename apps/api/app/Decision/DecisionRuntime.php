<?php

namespace App\Decision;

use App\Forms\FormValueRules;
use App\Models\DecisionEvaluation;
use App\Models\DecisionTable;
use App\Models\DecisionTableVersion;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion;
use App\Models\TaskProjection;
use App\Support\AuditLogger;

/**
 * Uso das regras de decisão na execução (N13): escolha do responsável e decisão de gateway.
 * Vale sempre a versão publicada no instante da decisão; a versão e a linha ficam gravadas na solicitação.
 */
class DecisionRuntime
{
    public const VARIABLE_PREFIX = 'decisao_';

    /** Variável do motor com o resultado da regra de um gateway (campo virtual das condições das saídas). */
    public static function variableFor(string $stageKey): string
    {
        return self::VARIABLE_PREFIX.preg_replace('/[^A-Za-z0-9_]/', '_', $stageKey);
    }

    /**
     * @param  array<string,mixed>  $inputMap  coluna da regra => chave do campo do formulário
     * @param  array<string,mixed>  $data  dados da solicitação
     * @return array{table:DecisionTable,version:DecisionTableVersion,eval:array<string,mixed>}|null null quando a regra não existe ou não tem versão publicada
     */
    public function decide(string $tableId, array $inputMap, array $data): ?array
    {
        $table = DecisionTable::find($tableId);
        $version = $table?->publishedVersion();
        if (! $table || ! $version) {
            return null;
        }
        $inputs = [];
        foreach ($version->inputs as $in) {
            $field = (string) ($inputMap[$in['key']] ?? '');
            $value = $field !== '' ? ($data[$field] ?? null) : null;
            $inputs[$in['key']] = is_scalar($value) ? $value : null;
        }

        return ['table' => $table, 'version' => $version, 'eval' => DecisionEvaluator::evaluate($version->definition(), $inputs)];
    }

    /**
     * Grupo da tarefa na regra de atribuição "decision_table".
     *
     * @param  array<string,mixed>  $rule  regra normalizada
     * @return array{group:?string,reason:?string,decision:array<string,mixed>|null}
     */
    public function assignment(ProcessStageVersion $stage, ProcessInstance $instance, array $rule): array
    {
        $fallback = $rule['fallbackGroup'] ?? $stage->lane;
        $decided = $this->decide((string) ($rule['decisionTableId'] ?? ''), (array) ($rule['inputs'] ?? []), (array) ($instance->data ?? []));
        if ($decided === null) {
            return ['group' => $fallback, 'reason' => 'decision_table_unavailable', 'decision' => null];
        }
        $result = $decided['eval']['result'];
        $group = ((array) ($rule['resultGroupMap'] ?? []))[$result] ?? null;

        return [
            'group' => $group ?? $fallback,
            'reason' => $group === null ? 'decision_result_unmapped' : null,
            'decision' => ['kind' => DecisionEvaluation::ASSIGNMENT] + $decided,
        ];
    }

    /**
     * Resultado das regras dos gateways da solicitação, para enviar como variável ao motor junto dos dados.
     * Chamado a cada envio de dados: o último resultado antes de o gateway ser alcançado é o que vale.
     *
     * @return array<string,string>
     */
    public function gatewayVariables(ProcessInstance $instance): array
    {
        $vars = [];
        $data = (array) ($instance->data ?? []);
        $stages = ProcessStageVersion::where('definition_version_id', $instance->definition_version_id)->where('stage_type', ProcessStageVersion::EXCLUSIVE_GATEWAY)->get();
        foreach ($stages as $stage) {
            $cfg = (array) $stage->configValue('decision');
            if (($cfg['mode'] ?? null) !== 'decision_table') {
                continue;
            }
            $map = (array) ($cfg['inputs'] ?? []);
            // sem nenhum valor de entrada ainda: o gateway está longe, nada a decidir
            if (! array_filter($map, fn ($field) => is_string($field) && ($data[$field] ?? null) !== null && $data[$field] !== '')) {
                continue;
            }
            $decided = $this->decide((string) ($cfg['decisionTableId'] ?? ''), $map, $data);
            if ($decided === null) {
                continue;
            }
            $vars[self::variableFor($stage->stage_key)] = $decided['eval']['result'];
            $this->savePending($instance, $stage, $decided);
        }

        return $vars;
    }

    /** Chamado quando o motor percorreu o gateway: grava na linha do tempo a decisão que valeu. */
    public function gatewayTraversed(ProcessInstance $instance, ProcessStageVersion $gateway, ?string $causationId): void
    {
        $row = DecisionEvaluation::where('process_instance_id', $instance->id)->where('stage_version_id', $gateway->id)->whereNull('applied_at')->latest('created_at')->first();
        if (! $row) {
            return;
        }
        $row->update(['applied_at' => now('UTC')]);
        $this->audit($row, $gateway->name, $causationId);
    }

    /**
     * Grava a decisão tomada ao criar a tarefa e o aviso de contingência quando a regra não pôde decidir.
     *
     * @param  array{mode:string,group:?string,reason:?string,decision?:array<string,mixed>|null}  $assignment
     */
    public function recordAssignment(TaskProjection $task, array $assignment, ProcessInstance $instance, string $causationId): void
    {
        $context = ['object_name' => $task->name, 'causation_id' => $causationId];
        $decision = $assignment['decision'] ?? null;
        if ($decision !== null) {
            $e = $decision['eval'];
            $row = DecisionEvaluation::create([
                'process_instance_id' => $instance->id, 'stage_version_id' => $task->stage_version_id, 'stage_key' => $task->stage_key,
                'kind' => DecisionEvaluation::ASSIGNMENT, 'decision_table_id' => $decision['table']->id, 'version' => $decision['version']->version,
                'table_name' => $decision['version']->name, 'row_id' => $e['rowId'], 'row_number' => $e['rowNumber'], 'result' => $e['result'],
                'inputs' => $e['inputs'], 'created_at' => now('UTC'), 'applied_at' => now('UTC'),
            ]);
            $this->audit($row, $task->name, $causationId, $task->id);
        }
        if ($assignment['reason'] !== null) {
            AuditLogger::record('task.assignment_fallback', 'task_projection', $task->id, ['mode' => $assignment['mode'], 'field' => null, 'reason' => $assignment['reason'], 'group' => $assignment['group']], $instance->id, context: $context);
        }
    }

    /** @param array{table:DecisionTable,version:DecisionTableVersion,eval:array<string,mixed>} $decided */
    private function savePending(ProcessInstance $instance, ProcessStageVersion $stage, array $decided): void
    {
        $e = $decided['eval'];
        $attrs = [
            'decision_table_id' => $decided['table']->id, 'version' => $decided['version']->version, 'table_name' => $decided['version']->name,
            'row_id' => $e['rowId'], 'row_number' => $e['rowNumber'], 'result' => $e['result'], 'inputs' => $e['inputs'], 'created_at' => now('UTC'),
        ];
        $pending = DecisionEvaluation::where('process_instance_id', $instance->id)->where('stage_version_id', $stage->id)->whereNull('applied_at')->first();
        if ($pending) {
            $pending->update($attrs);

            return;
        }
        DecisionEvaluation::create($attrs + ['process_instance_id' => $instance->id, 'stage_version_id' => $stage->id, 'stage_key' => $stage->stage_key, 'kind' => DecisionEvaluation::GATEWAY]);
    }

    private function audit(DecisionEvaluation $row, string $stageName, ?string $causationId, ?string $taskId = null): void
    {
        $version = DecisionTableVersion::where('decision_table_id', $row->decision_table_id)->where('version', $row->version)->first();
        $shown = $version ? self::displayInputs($version->definition(), (array) $row->inputs) : [];
        $outputLabel = (string) ($version->output['label'] ?? 'Resultado');
        $summary = $shown === [] ? '' : 'Entradas: '.implode(' · ', array_map(fn ($l, $v) => "$l = $v", array_keys($shown), $shown)).' → '."$outputLabel = {$row->result}";
        AuditLogger::record('decision_table.evaluated', 'decision_table', $row->decision_table_id, [
            'tableId' => $row->decision_table_id, 'tableName' => $row->table_name, 'version' => $row->version, 'rowNumber' => $row->row_number,
            'result' => $row->result, 'kind' => $row->kind, 'stageKey' => $row->stage_key, 'stageName' => $stageName,
            'inputs' => $shown, 'summary' => $summary,
        ], $row->process_instance_id, context: array_filter(['stage_key' => $row->stage_key, 'task_id' => $taskId, 'causation_id' => $causationId, 'object_name' => $row->table_name]));
    }

    /**
     * Valores de entrada como o usuário os lê (rótulo da coluna => valor formatado).
     *
     * @param  array<string,mixed>  $def
     * @param  array<string,mixed>  $inputs
     * @return array<string,string>
     */
    public static function displayInputs(array $def, array $inputs): array
    {
        $out = [];
        foreach ($def['inputs'] as $in) {
            $value = $inputs[$in['key']] ?? null;
            $out[(string) $in['label']] = match (true) {
                $value === null || $value === '' => '(vazio)',
                in_array($in['type'], ['number', 'currency'], true) && FormValueRules::number($value) !== null => ($in['type'] === 'currency' ? 'R$ '.number_format((float) FormValueRules::number($value), 2, ',', '.') : FormValueRules::format(FormValueRules::number($value))),
                is_bool($value) => $value ? 'Sim' : 'Não',
                default => (string) $value,
            };
        }

        return $out;
    }
}
