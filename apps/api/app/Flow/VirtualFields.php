<?php

namespace App\Flow;

use App\Approval\MultiApproval;
use App\Decision\DecisionRuntime;
use App\Decision\DecisionTableService;
use App\Models\DecisionTable;
use App\Models\ProcessStageVersion;

/**
 * Campos que o próprio motor produz e que as condições das decisões podem usar, sem existirem em formulário:
 *  - resultado da regra de decisão de um gateway (N13), só nas saídas desse gateway;
 *  - resultado, aprovações e reprovações de uma etapa de aprovação múltipla (N11), em qualquer decisão depois dela.
 */
final class VirtualFields
{
    /**
     * @return array<string, array{type:string,label:string,values:list<string>,valueLabels:array<string,string>,kind:string,stage:string,forStage:?string}>
     */
    public static function of(FlowGraph $g): array
    {
        $out = [];
        foreach ($g->ordered() as $s) {
            if ($s->stage_type === ProcessStageVersion::EXCLUSIVE_GATEWAY && ($s->configValue('decision.mode') === 'decision_table')) {
                $tableId = (string) $s->configValue('decision.decisionTableId');
                $table = $tableId === '' ? null : DecisionTable::find($tableId);
                $version = $table?->publishedVersion();
                $results = $version ? app(DecisionTableService::class)->results($version->definition()) : [];
                $out[DecisionRuntime::variableFor($s->stage_key)] = [
                    'type' => 'textfield', 'label' => 'Resultado da regra «'.($version->name ?? 'de decisão').'»', 'values' => $results,
                    'valueLabels' => [], 'kind' => 'decision', 'stage' => $s->stage_key, 'forStage' => $s->stage_key,
                ];
            }
            if ($s->stage_type === ProcessStageVersion::USER_TASK && MultiApproval::of($s) !== null) {
                $name = $s->name;
                $out[MultiApproval::variable($s->stage_key, 'resultado')] = [
                    'type' => 'textfield', 'label' => "Resultado da aprovação «{$name}»", 'values' => [MultiApproval::RESULT_APPROVED, MultiApproval::RESULT_REJECTED],
                    'valueLabels' => [MultiApproval::RESULT_APPROVED => 'Aprovado', MultiApproval::RESULT_REJECTED => 'Reprovado'], 'kind' => 'approval', 'stage' => $s->stage_key, 'forStage' => null,
                ];
                $out[MultiApproval::variable($s->stage_key, 'aprovacoes')] = [
                    'type' => 'number', 'label' => "Aprovações em «{$name}»", 'values' => [], 'valueLabels' => [], 'kind' => 'approval', 'stage' => $s->stage_key, 'forStage' => null,
                ];
                $out[MultiApproval::variable($s->stage_key, 'reprovacoes')] = [
                    'type' => 'number', 'label' => "Reprovações em «{$name}»", 'values' => [], 'valueLabels' => [], 'kind' => 'approval', 'stage' => $s->stage_key, 'forStage' => null,
                ];
            }
        }

        return $out;
    }
}
