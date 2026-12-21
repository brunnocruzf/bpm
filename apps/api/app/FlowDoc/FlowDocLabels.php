<?php

namespace App\FlowDoc;

/** Nomes em português dos tipos de elemento e dos campos da documentação (textos que o servidor mostra). */
final class FlowDocLabels
{
    private const TYPES = [
        'task' => 'Tarefa', 'userTask' => 'Tarefa de usuário', 'serviceTask' => 'Tarefa de serviço', 'sendTask' => 'Tarefa de envio',
        'receiveTask' => 'Tarefa de recebimento', 'manualTask' => 'Tarefa manual', 'businessRuleTask' => 'Tarefa de regra de negócio',
        'scriptTask' => 'Tarefa de script', 'callActivity' => 'Atividade chamada', 'subProcess' => 'Subprocesso',
        'adHocSubProcess' => 'Subprocesso ad hoc', 'transaction' => 'Transação',
        'startEvent' => 'Evento de início', 'endEvent' => 'Evento de fim', 'intermediateCatchEvent' => 'Evento intermediário (captura)',
        'intermediateThrowEvent' => 'Evento intermediário (disparo)', 'boundaryEvent' => 'Evento de borda', 'implicitThrowEvent' => 'Evento',
        'exclusiveGateway' => 'Gateway exclusivo', 'parallelGateway' => 'Gateway paralelo', 'inclusiveGateway' => 'Gateway inclusivo',
        'complexGateway' => 'Gateway complexo', 'eventBasedGateway' => 'Gateway baseado em eventos',
        'sequenceFlow' => 'Fluxo de sequência', 'messageFlow' => 'Fluxo de mensagem', 'association' => 'Associação',
        'dataObject' => 'Objeto de dados', 'dataObjectReference' => 'Objeto de dados', 'dataStore' => 'Depósito de dados',
        'dataStoreReference' => 'Depósito de dados', 'dataInput' => 'Entrada de dados', 'dataOutput' => 'Saída de dados',
        'participant' => 'Pool', 'lane' => 'Raia', 'group' => 'Grupo', 'textAnnotation' => 'Anotação de texto',
    ];

    public static function type(?string $type): string
    {
        return self::TYPES[$type ?? ''] ?? ($type ?? 'Elemento');
    }

    /** Nome do campo da documentação do fluxo ou do elemento. */
    public static function field(string $field, bool $element): string
    {
        return ($element ? FlowDocFields::ELEMENT : FlowDocFields::PROFILE)[$field]['label'] ?? $field;
    }

    /** Formata uma data ISO (`YYYY-MM-DD`) como `d/m/Y`. */
    public static function date(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return $m[3].'/'.$m[2].'/'.$m[1];
        }

        return $value;
    }

    /** Valor de um campo como texto curto para "antes e depois". */
    public static function value(mixed $value): ?string
    {
        if ($value === null || $value === [] || $value === '') {
            return null;
        }
        if (is_bool($value)) {
            return $value ? 'Sim' : 'Não';
        }
        if (is_string($value)) {
            return $value;
        }
        $parts = [];
        foreach ((array) $value as $item) {
            $parts[] = is_array($item) ? implode(' · ', array_filter(array_map(fn ($v) => (string) $v, array_values($item)), fn ($v) => $v !== '')) : (string) $item;
        }

        return implode('; ', $parts);
    }
}
