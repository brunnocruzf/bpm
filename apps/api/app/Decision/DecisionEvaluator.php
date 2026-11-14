<?php

namespace App\Decision;

/**
 * Avalia uma regra de decisão: primeira linha que casa, de cima para baixo; senão a linha padrão (N13).
 */
final class DecisionEvaluator
{
    /**
     * @param  array{inputs:list<array<string,mixed>>,output:array<string,mixed>,rows:list<array<string,mixed>>,defaultRow:array<string,mixed>}  $def
     * @param  array<string,mixed>  $inputs  valor por chave de coluna de entrada
     * @return array{rowNumber:int|null,rowId:string|null,result:string,alsoMatchedRows:list<int>,alsoMatchedRowIds:list<string>,matchedConditions:string,inputs:array<string,mixed>}
     */
    public static function evaluate(array $def, array $inputs): array
    {
        $types = [];
        $labels = [];
        foreach ($def['inputs'] as $in) {
            $types[$in['key']] = (string) $in['type'];
            $labels[$in['key']] = (string) $in['label'];
        }

        $matches = [];
        foreach ($def['rows'] as $n => $row) {
            $ok = true;
            foreach ($types as $key => $type) {
                $cell = DecisionCell::parse($row['conditions'][$key] ?? null, $type);
                if (! DecisionCell::matches($cell, $inputs[$key] ?? null, $type)) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                $matches[] = $n;
            }
        }

        $used = array_intersect_key($inputs, $types);
        if ($matches === []) {
            return [
                'rowNumber' => null, 'rowId' => null, 'result' => (string) ($def['defaultRow']['result'] ?? ''),
                'alsoMatchedRows' => [], 'alsoMatchedRowIds' => [], 'matchedConditions' => '', 'inputs' => $used,
            ];
        }
        $first = array_shift($matches);
        $row = $def['rows'][$first];
        $parts = [];
        foreach ($types as $key => $type) {
            $text = DecisionCell::describe(DecisionCell::parse($row['conditions'][$key] ?? null, $type), $labels[$key], $type);
            if ($text !== '') {
                $parts[] = $text;
            }
        }

        return [
            'rowNumber' => $first + 1, 'rowId' => (string) $row['id'], 'result' => (string) $row['result'],
            'alsoMatchedRows' => array_map(fn ($n) => $n + 1, $matches),
            'alsoMatchedRowIds' => array_map(fn ($n) => (string) $def['rows'][$n]['id'], $matches),
            'matchedConditions' => implode(' e ', $parts), 'inputs' => $used,
        ];
    }

    /**
     * Texto do teste: qual linha casou e quais também casariam.
     *
     * @param  array{rowNumber:int|null,result:string,alsoMatchedRows:list<int>,matchedConditions:string}  $r
     */
    public static function message(array $r): string
    {
        if ($r['rowNumber'] === null) {
            return 'Nenhuma linha casou: vale a linha padrão ★, com o resultado "'.$r['result'].'".';
        }
        $text = "A linha {$r['rowNumber']} casou".($r['matchedConditions'] !== '' ? ": {$r['matchedConditions']}" : ' (vale para qualquer entrada)').'.';
        $also = $r['alsoMatchedRows'];
        if ($also !== []) {
            $text .= count($also) === 1
                ? " A linha {$also[0]} também casaria, mas vale a de cima."
                : ' As linhas '.implode(', ', array_slice($also, 0, -1)).' e '.end($also).' também casariam, mas vale a de cima.';
        }

        return $text;
    }
}
