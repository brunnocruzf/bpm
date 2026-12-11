<?php

namespace App\Ai;

use App\Flow\FlowGraph;
use App\Flow\FlowValidator;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion;
use App\Models\User;
use App\Support\ApiProblem;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Impacto das remoções que o agente propõe (ADR-0030, B07): o que deixa de funcionar quando uma etapa ou um campo sai.
 *
 * O mesmo critério do validador de rascunho, medido de verdade: simula a proposta no rascunho real, dentro de uma transação que
 * sempre é desfeita, e compara os problemas do `FlowValidator` com os de uma simulação sem aquela remoção. O que for erro novo
 * recusa a proposta inteira (o fluxo ficaria quebrado); o que for só aviso entra no item como "vai ficar pendente". Um campo de
 * fórmula que cita o campo removido não passa pelo sanitizador do formulário: essa falha vira erro.
 */
final class AiRemovalImpact
{
    private const REMOVALS = ['remove_stage', 'remove_form_field'];

    /** Categoria do impacto, a partir do código do problema do `FlowValidator`. */
    private const KINDS = [
        'condition_missing' => 'route_condition', 'condition_invalid' => 'route_condition', 'condition_field' => 'route_condition', 'condition_field_type' => 'route_condition',
        'condition_value' => 'route_condition', 'condition_numeric' => 'route_condition', 'parallel_condition' => 'route_condition',
        'form_condition_field' => 'field_condition',
        'assignment_fields' => 'assignment', 'assignment_field_type' => 'assignment', 'assignment_field_order' => 'assignment', 'assignment_exclude_field' => 'assignment',
        'assignment_unless_field' => 'assignment', 'assignment_mode' => 'assignment', 'assignment_fallback' => 'assignment', 'assignee_missing' => 'assignment',
        'decision_input' => 'decision_input', 'decision_input_sensitive' => 'decision_input', 'decision_table' => 'decision_input', 'decision_group' => 'decision_input',
        'decision_result_uncovered' => 'decision_input',
        'due_target' => 'due_target', 'due_answers' => 'due_target', 'due_answers_required' => 'due_target', 'escalation_group' => 'due_target',
        'action_plan_field' => 'action_plan',
        'lookup_source' => 'mapping', 'call_flow_input' => 'mapping', 'call_flow_output' => 'mapping', 'call_flow_output_ignored' => 'mapping',
        'no_outgoing' => 'dead_end', 'no_incoming' => 'dead_end', 'no_path_to_end' => 'dead_end', 'unreachable' => 'dead_end', 'gateway_single' => 'dead_end',
        'no_default' => 'dead_end', 'multiple_outgoing' => 'dead_end', 'multiple_defaults' => 'dead_end',
    ];

    public function __construct(private readonly AiProposalApplier $applier) {}

    /**
     * @param  list<array<string,mixed>>  $items  itens validados da proposta
     * @return list<array<string,mixed>> os mesmos itens, com `preview.references` e `pending` nas remoções
     *
     * @throws AiProposalRejected quando alguma remoção deixaria o fluxo com erro novo
     */
    public function assess(ProcessDefinitionVersion $version, User $user, array $items): array
    {
        $removals = array_keys(array_filter($items, fn (array $i) => in_array($i['op']['op'] ?? null, self::REMOVALS, true)));
        if ($removals === []) {
            return $items;
        }
        $others = array_values(array_map(fn (array $i) => $i['op'], array_filter($items, fn (array $i) => ! in_array($i['op']['op'] ?? null, self::REMOVALS, true))));
        $names = ProcessStageVersion::where('definition_version_id', $version->id)->pluck('name', 'stage_key')->all();
        [$baseline] = $this->simulate($version, $user, $others);
        $baseline ??= (new FlowValidator)->validate(FlowGraph::load($version));

        $blocked = [];
        foreach ($removals as $i) {
            $label = (string) $items[$i]['label'];
            [$after, $failure] = $this->simulate($version, $user, [...$others, $items[$i]['op']]);
            $references = [];
            if ($failure !== null) {
                $references[] = ['kind' => $this->failureKind($failure), 'severity' => 'error', 'where' => $this->subject($items[$i], $names), 'text' => $failure];
            }
            $known = array_map(fn (array $p) => $this->fingerprint($p), $baseline);
            foreach ((array) $after as $problem) {
                if (in_array($this->fingerprint($problem), $known, true) || ! in_array($problem['severity'], ['error', 'warning'], true)) {
                    continue;
                }
                $references[] = [
                    'kind' => self::KINDS[$problem['code']] ?? 'validation', 'severity' => $problem['severity'],
                    'where' => ($problem['stageKey'] ?? null) !== null ? ($names[$problem['stageKey']] ?? (string) $problem['stageKey']) : 'Fluxo', 'text' => (string) $problem['message'],
                ];
            }
            usort($references, fn (array $a, array $b) => [$a['severity'] === 'error' ? 0 : 1] <=> [$b['severity'] === 'error' ? 0 : 1]);
            $references = $this->unique($references);
            $items[$i]['preview']['references'] = $references;
            foreach ($references as $r) {
                if ($r['severity'] === 'warning') {
                    $items[$i]['pending'][] = $r['text']; // a tela já escreve o rótulo "Falta decidir:"
                } else {
                    $blocked[] = '"'.$label.'": '.(preg_match('/[.!?]$/u', trim($r['text'])) ? trim($r['text']) : trim($r['text']).'.');
                }
            }
        }
        if ($blocked !== []) {
            throw new AiProposalRejected('invalid', 'Não dá para remover isso sem quebrar o fluxo. '.implode(' ', array_slice($blocked, 0, 4)).' Ajuste isso primeiro (ou peça a correção junto da remoção).');
        }

        return $items;
    }

    /**
     * Aplica as operações no rascunho real e mede os problemas do validador, sempre desfazendo tudo.
     *
     * @param  list<array<string,mixed>>  $ops
     * @return array{0:?list<array<string,mixed>>,1:?string} problemas depois de aplicar (null se não aplicou) e o motivo da falha
     */
    public function simulate(ProcessDefinitionVersion $version, User $user, array $ops): array
    {
        DB::beginTransaction();
        try {
            $this->applier->apply($version, $user, $ops);

            return [(new FlowValidator)->validate(FlowGraph::load($version->fresh())), null];
        } catch (ApiProblem $e) {
            $messages = array_merge([], ...array_values(array_map('array_values', $e->errors)));

            return [null, $messages !== [] ? implode(' ', array_map('strval', array_unique($messages))) : $e->getMessage()];
        } catch (Throwable $e) {
            return [null, 'A mudança não pôde ser conferida: '.$e->getMessage()];
        } finally {
            DB::rollBack();
        }
    }

    /** @param array<string,mixed> $problem */
    private function fingerprint(array $problem): string
    {
        return $problem['severity'].'|'.$problem['code'].'|'.($problem['stageKey'] ?? '').'|'.$problem['message'];
    }

    private function failureKind(string $message): string
    {
        return str_contains(mb_strtolower($message), 'fórmula') ? 'calculation' : 'validation';
    }

    /**
     * @param  array<string,mixed>  $item
     * @param  array<string,string>  $names
     */
    private function subject(array $item, array $names): string
    {
        $key = (string) ($item['op']['stage'] ?? '');

        return $names[$key] ?? 'Fluxo';
    }

    /**
     * @param  list<array<string,mixed>>  $references
     * @return list<array<string,mixed>>
     */
    private function unique(array $references): array
    {
        $seen = [];
        $out = [];
        foreach ($references as $r) {
            $id = $r['kind'].'|'.$r['severity'].'|'.$r['where'].'|'.$r['text'];
            if (! isset($seen[$id])) {
                $seen[$id] = true;
                $out[] = $r;
            }
        }

        return $out;
    }
}
