<?php

namespace App\Ai;

use App\Support\ApiProblem;

final class AiFocus
{
    /** @param array<string,string> $keys
     * @param  array<string,mixed>  $context
     * @return array<string,string>|null
     */
    public static function resolve(array $keys, array $context): ?array
    {
        $keys = array_intersect_key($keys, array_flip(['stageKey', 'fieldKey', 'routeFrom', 'routeTo']));
        if ($keys === []) {
            return null;
        }
        $stages = array_column($context['stages'], null, 'key');
        $focus = $keys;
        if (isset($keys['stageKey']) && ! isset($stages[$keys['stageKey']])) {
            throw ApiProblem::validation(['focus.stageKey' => ['A etapa indicada não existe nesta versão.']]);
        }
        if (isset($keys['fieldKey'])) {
            $candidates = isset($keys['stageKey']) ? [$keys['stageKey'] => $stages[$keys['stageKey']]] : $stages;
            $matches = [];
            foreach ($candidates as $stageKey => $stage) {
                foreach ($stage['fields'] ?? [] as $field) {
                    if ($field['key'] === $keys['fieldKey']) {
                        $matches[] = ['stageKey' => (string) $stageKey, 'fieldLabel' => $field['label']];
                    }
                }
            }
            if (count($matches) !== 1) {
                throw ApiProblem::validation(['focus.fieldKey' => ['Indique um campo existente e, se necessário, a etapa a que pertence.']]);
            }
            $focus += $matches[0];
        }
        if (isset($focus['stageKey'])) {
            $focus['stageLabel'] = $stages[$focus['stageKey']]['name'];
        }
        if (isset($keys['routeFrom']) || isset($keys['routeTo'])) {
            $from = $keys['routeFrom'] ?? null;
            $to = $keys['routeTo'] ?? null;
            foreach ($context['routes'] as $route) {
                if ($from !== null && $to !== null && $route['from'] === $from && $route['to'] === $to) {
                    return $focus + [
                        'routeFromLabel' => $stages[$from]['name'], 'routeToLabel' => $stages[$to]['name'],
                        'routeLabel' => $route['label'] ?: $stages[$from]['name'].' → '.$stages[$to]['name'],
                    ];
                }
            }
            throw ApiProblem::validation(['focus' => ['Indique a origem e o destino de uma rota existente nesta versão.']]);
        }

        return $focus;
    }
}
