<?php

namespace App\Flow;

use App\Forms\ConditionalEvaluator;
use App\Forms\FormioSchema;
use App\Models\ProcessStageVersion;
use App\Models\User;

/**
 * Visibilidade da etapa (ADR-0029). Sem a chave config.visibility a etapa é visível para todos.
 *
 * config.visibility = {
 *   show: true|false,            // true = "Mostrar quando", false = "Ocultar quando"
 *   by: "people" | "field",
 *   users: [uuid], groups: [CHAVE],                                   // by = people
 *   conjunction: "all"|"any", conditions: [{component, operator, value}] // by = field (formato Form.io v5)
 * }
 *
 * Esta classe só normaliza e avalia a regra. Quem aplica no runtime (exceções de executor e de admin/auditor, filtros
 * de leitura) é {@see \App\Runtime\StageVisibility}.
 */
final class StageVisibility
{
    public const BY_PEOPLE = 'people';

    public const BY_FIELD = 'field';

    public const MAX_TARGETS = 20;

    public const MAX_CONDITIONS = 10;

    private const MAX_VALUE_LENGTH = 200;

    private const GROUP_PATTERN = '/^[A-Z][A-Z0-9_]{1,39}$/';

    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /** Tipos de etapa que aceitam a regra (a etapa de abertura é barrada na publicação, pelo FlowValidator). */
    public static function appliesTo(string $stageType): bool
    {
        return in_array($stageType, [ProcessStageVersion::USER_TASK, ProcessStageVersion::SERVICE_TASK], true);
    }

    /**
     * Problemas de uma entrada do editor (PATCH da etapa): o servidor recusa com 422 em vez de descartar em silêncio.
     * Estado incompleto (por exemplo, `people` sem alvo) não é problema aqui: é rascunho, e a publicação é que barra.
     *
     * @return list<string>
     */
    public static function problems(mixed $raw): array
    {
        if ($raw === null || $raw === []) {
            return [];
        }
        if (! is_array($raw) || array_is_list($raw)) {
            return ['A visibilidade da etapa é inválida.'];
        }
        $problems = [];
        if (! in_array($raw['by'] ?? null, [self::BY_PEOPLE, self::BY_FIELD], true)) {
            $problems[] = 'Escolha se a visibilidade é por usuário/grupo ou por campo do formulário.';
        }
        if (array_key_exists('show', $raw) && ! is_bool($raw['show'])) {
            $problems[] = 'Escolha "Mostrar quando" ou "Ocultar quando".';
        }
        foreach (['users' => 'usuários', 'groups' => 'grupos'] as $key => $label) {
            $list = $raw[$key] ?? [];
            if (! is_array($list) || ! array_is_list($list)) {
                $problems[] = "A lista de $label é inválida.";

                continue;
            }
            if (count($list) > self::MAX_TARGETS) {
                $problems[] = 'Use no máximo '.self::MAX_TARGETS." $label.";
            }
            foreach ($list as $item) {
                $valid = is_string($item) && preg_match($key === 'users' ? self::UUID_PATTERN : self::GROUP_PATTERN, $item) === 1;
                if (! $valid) {
                    $problems[] = $key === 'users' ? 'Há um usuário inválido na lista.' : 'Há um grupo inválido na lista.';
                    break;
                }
            }
        }
        $conditions = $raw['conditions'] ?? [];
        if (! is_array($conditions) || ! array_is_list($conditions)) {
            $problems[] = 'A lista de condições é inválida.';
        } else {
            if (count($conditions) > self::MAX_CONDITIONS) {
                $problems[] = 'Use no máximo '.self::MAX_CONDITIONS.' condições.';
            }
            foreach ($conditions as $rule) {
                if (! is_array($rule) || self::condition($rule) === null) {
                    $problems[] = 'Há uma condição inválida: confira o campo e o operador.';
                    break;
                }
            }
        }
        if (isset($raw['conjunction']) && ! in_array($raw['conjunction'], ['all', 'any'], true)) {
            $problems[] = 'Escolha "todas" ou "qualquer uma" nas condições.';
        }

        return array_values(array_unique($problems));
    }

    /**
     * Regra só com as chaves do modo escolhido; entrada inválida é descartada (a importação de pacote também passa por aqui).
     *
     * @return array<string,mixed>|null null = visível para todos
     */
    public static function normalize(mixed $raw): ?array
    {
        if (! is_array($raw) || array_is_list($raw)) {
            return null;
        }
        $by = $raw['by'] ?? null;
        $show = filter_var($raw['show'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
        if ($by === self::BY_PEOPLE) {
            return [
                'show' => $show,
                'by' => self::BY_PEOPLE,
                'users' => self::strings($raw['users'] ?? [], self::UUID_PATTERN, true),
                'groups' => self::strings($raw['groups'] ?? [], self::GROUP_PATTERN, false),
            ];
        }
        if ($by === self::BY_FIELD) {
            $conditions = [];
            foreach (is_array($raw['conditions'] ?? null) ? $raw['conditions'] : [] as $rule) {
                $clean = is_array($rule) ? self::condition($rule) : null;
                if ($clean !== null) {
                    $conditions[] = $clean;
                }
                if (count($conditions) === self::MAX_CONDITIONS) {
                    break;
                }
            }

            return [
                'show' => $show,
                'by' => self::BY_FIELD,
                'conjunction' => ($raw['conjunction'] ?? 'all') === 'any' ? 'any' : 'all',
                'conditions' => $conditions,
            ];
        }

        return null;
    }

    /** @return array<string,mixed>|null null quando a etapa é visível para todos */
    public static function of(?ProcessStageVersion $stage): ?array
    {
        return $stage === null ? null : self::normalize($stage->configValue('visibility'));
    }

    /** Regra sem alvo (lista vazia ou nenhuma condição) não restringe nada: a publicação já a recusa. */
    public static function isIncomplete(array $cfg): bool
    {
        return ($cfg['by'] ?? null) === self::BY_FIELD
            ? ($cfg['conditions'] ?? []) === []
            : ($cfg['users'] ?? []) === [] && ($cfg['groups'] ?? []) === [];
    }

    /**
     * A etapa é visível para este usuário? Só a regra, sem as exceções de executor e de admin/auditor.
     *
     * @param  array<string,mixed>  $cfg  resultado de {@see self::normalize()}
     * @param  array<string,mixed>  $data  dados da solicitação (`process_instance.data`)
     */
    public static function allows(array $cfg, User $viewer, array $data): bool
    {
        if (self::isIncomplete($cfg)) {
            return true;
        }
        $show = ($cfg['show'] ?? true) !== false;
        if (($cfg['by'] ?? null) === self::BY_PEOPLE) {
            $listed = in_array((string) $viewer->id, (array) ($cfg['users'] ?? []), true)
                || array_intersect((array) ($cfg['groups'] ?? []), (array) ($viewer->groups ?? [])) !== [];

            return $show ? $listed : ! $listed;
        }

        return ConditionalEvaluator::isVisible(['conditional' => [
            'show' => $show,
            'conjunction' => $cfg['conjunction'] ?? 'all',
            'conditions' => $cfg['conditions'] ?? [],
        ]], $data);
    }

    /** @return list<string> */
    private static function strings(mixed $list, string $pattern, bool $lower): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $item) {
            if (is_string($item) && preg_match($pattern, $item) === 1) {
                $out[] = $lower ? strtolower($item) : $item;
            }
        }

        return array_slice(array_values(array_unique($out)), 0, self::MAX_TARGETS);
    }

    /**
     * @param  array<string,mixed>  $rule
     * @return array{component:string,operator:string,value:mixed}|null
     */
    private static function condition(array $rule): ?array
    {
        $component = $rule['component'] ?? null;
        $operator = $rule['operator'] ?? null;
        if (! is_string($component) || preg_match(FormioSchema::KEY_PATTERN, $component) !== 1 || ! in_array($operator, ConditionalEvaluator::OPERATORS, true)) {
            return null;
        }
        $value = $rule['value'] ?? null;
        $value = match (true) {
            is_bool($value), is_int($value), is_float($value) => $value,
            is_string($value) => mb_substr($value, 0, self::MAX_VALUE_LENGTH),
            default => null,
        };

        return ['component' => $component, 'operator' => $operator, 'value' => $value];
    }
}
