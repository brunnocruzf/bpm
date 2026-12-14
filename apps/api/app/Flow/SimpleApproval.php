<?php

namespace App\Flow;

use App\Forms\FormioSchema;
use App\Models\ProcessStageVersion;
use Illuminate\Support\Str;

/**
 * M12: "Aprovação simples" é a etapa que o designer marcou (config.simpleApproval) cujo formulário tem um único
 * campo obrigatório, uma escolha com as opções de aprovar e de reprovar. Só nelas a caixa de tarefas conclui várias de
 * uma vez. A marca nunca basta: o formulário é conferido de novo a cada conclusão em lote e a cada salvamento.
 */
final class SimpleApproval
{
    private const APPROVE = ['aprovar', 'aprovado', 'aprovada', 'aprovacao', 'sim', 'approve', 'approved', 'yes', 'de acordo', 'autorizar', 'autorizado', 'deferir', 'deferido'];

    private const REJECT = ['reprovar', 'reprovado', 'reprovada', 'reprovacao', 'nao', 'reject', 'rejected', 'no', 'recusar', 'recusado', 'rejeitar', 'rejeitado', 'indeferir', 'indeferido', 'negar', 'negado'];

    /** Motivo => texto mostrado ao designer ("Esta etapa deixou de ser aprovação simples: ..."). */
    public const REASONS = [
        'multiple_required' => 'o formulário tem mais de um campo obrigatório.',
        'no_decision' => 'o formulário não tem um campo de decisão obrigatório.',
        'not_a_choice' => 'o campo obrigatório não é uma escolha entre opções.',
        'options_unclear' => 'o campo de decisão precisa ter as opções Aprovar e Reprovar (ou Sim e Não).',
        'action_plan' => 'a etapa tem plano de ação.',
        'no_form' => 'a etapa não tem formulário.',
    ];

    /**
     * @param  array<string,mixed>  $schema
     * @return array{ok:bool, reason:?string, field:?string, approve:?string, reject:?string}
     */
    public static function evaluate(array $schema): array
    {
        $fail = fn (string $reason) => ['ok' => false, 'reason' => $reason, 'field' => null, 'approve' => null, 'reject' => null];

        $required = self::requiredFields((array) ($schema['components'] ?? []));
        if (count($required) > 1) {
            return $fail('multiple_required');
        }
        if ($required === []) {
            return $fail('no_decision');
        }
        $field = $required[0];
        if (! in_array($field['type'] ?? '', ['radio', 'select'], true) || ! empty($field['multiple']) || isset($field['conditional'])) {
            return $fail('not_a_choice');
        }

        $choice = self::choice($field);
        if ($choice === null) {
            return $fail('options_unclear');
        }

        return ['ok' => true, 'reason' => null, 'field' => (string) $field['key'], 'approve' => $choice['approve'], 'reject' => $choice['reject']];
    }

    /**
     * Valores de um campo de escolha (radio ou select) que significam aprovar e reprovar; null quando não há
     * exatamente uma opção de cada.
     *
     * @param  array<string,mixed>  $field
     * @return array{approve:string,reject:string}|null
     */
    public static function choice(array $field): ?array
    {
        if (! in_array($field['type'] ?? '', ['radio', 'select'], true) || ! empty($field['multiple'])) {
            return null;
        }
        $approve = $reject = null;
        $approvals = $rejections = 0;
        $options = $field['type'] === 'select' ? (array) ($field['data']['values'] ?? []) : (array) ($field['values'] ?? []);
        foreach ($options as $option) {
            $value = (string) ($option['value'] ?? '');
            $words = [self::normalize($value), self::normalize((string) ($option['label'] ?? ''))];
            if (array_intersect($words, self::APPROVE) !== []) {
                $approvals++;
                $approve ??= $value;
            } elseif (array_intersect($words, self::REJECT) !== []) {
                $rejections++;
                $reject ??= $value;
            }
        }

        return $approvals === 1 && $rejections === 1 ? ['approve' => (string) $approve, 'reject' => (string) $reject] : null;
    }

    /**
     * A etapa aceita conclusão em lote? Considera a marca, o plano de ação e o formulário atual.
     *
     * @return array{ok:bool, reason:?string, field:?string, approve:?string, reject:?string}
     */
    public static function forStage(?ProcessStageVersion $stage): array
    {
        if (! $stage || $stage->configValue('simpleApproval') !== true) {
            return ['ok' => false, 'reason' => 'not_marked', 'field' => null, 'approve' => null, 'reject' => null];
        }

        return self::forMarkedStage($stage);
    }

    /** @return array{ok:bool, reason:?string, field:?string, approve:?string, reject:?string} */
    public static function forMarkedStage(ProcessStageVersion $stage): array
    {
        if ($stage->configValue('actionPlan.mode') !== null) {
            return ['ok' => false, 'reason' => 'action_plan', 'field' => null, 'approve' => null, 'reject' => null];
        }
        $form = $stage->form;
        if (! $form) {
            return ['ok' => false, 'reason' => 'no_form', 'field' => null, 'approve' => null, 'reject' => null];
        }

        return self::evaluate((array) $form->schema);
    }

    /**
     * Campos que a pessoa precisa preencher: obrigatórios que não são cópia, automáticos nem calculados; colunas
     * obrigatórias de um repetidor contam, porque obrigam quando há linha.
     *
     * @param  list<array<string,mixed>>  $components
     * @return list<array<string,mixed>>
     */
    private static function requiredFields(array $components): array
    {
        $out = [];
        foreach (FormioSchema::dataComponents($components) as $c) {
            if (($c['type'] ?? '') === 'datagrid') {
                if (! empty($c['validate']['required'])) {
                    $out[] = $c;
                }
                array_push($out, ...self::requiredFields((array) ($c['components'] ?? [])));

                continue;
            }
            if (empty($c['validate']['required']) || ! empty($c['disabled']) || isset($c['properties']['tmsaAuto']) || array_key_exists('calculation', $c)) {
                continue;
            }
            $out[] = $c;
        }

        return $out;
    }

    private static function normalize(string $text): string
    {
        return trim(Str::lower(Str::ascii($text)));
    }
}
