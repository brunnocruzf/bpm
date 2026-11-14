<?php

namespace App\Flow;

use App\Forms\FormioSchema;
use App\Models\ProcessStageVersion;

/**
 * Regra de atribuição da etapa ("Quem executa?"), guardada em config.assignment e resolvida pelo Laravel
 * ao criar a tarefa. Sem a chave vale o modo group: a raia é o grupo candidato (ADR-0020).
 */
final class AssignmentRule
{
    public const GROUP = 'group';

    public const FIELD = 'field';

    public const REQUESTER = 'requester';

    public const REQUESTER_MANAGER = 'requester_manager';

    /** N13: o grupo vem do resultado de uma regra de decisão (a tarefa continua indo a um grupo). */
    public const DECISION_TABLE = 'decision_table';

    public const MODES = [self::GROUP, self::FIELD, self::REQUESTER, self::REQUESTER_MANAGER, self::DECISION_TABLE];

    private const GROUP_PATTERN = '/^[A-Z][A-Z0-9_]{1,39}$/';

    /** Regra normalizada da etapa; null no modo group (comportamento padrão). */
    public static function of(ProcessStageVersion $stage): ?array
    {
        return self::normalize($stage->configValue('assignment'));
    }

    public static function isValidMode(mixed $rule): bool
    {
        return ! is_array($rule) || in_array($rule['mode'] ?? null, self::MODES, true);
    }

    /**
     * Mantém só as chaves conhecidas. Modo group ou desconhecido devolve null (quem precisa recusar
     * modo desconhecido usa isValidMode antes).
     *
     * @return array<string,mixed>|null
     */
    public static function normalize(mixed $rule): ?array
    {
        if (! is_array($rule) || ! in_array($rule['mode'] ?? null, [self::FIELD, self::REQUESTER, self::REQUESTER_MANAGER, self::DECISION_TABLE], true)) {
            return null;
        }
        $mode = $rule['mode'];
        $fallback = (string) ($rule['fallbackGroup'] ?? '');
        $out = ['mode' => $mode, 'fallbackGroup' => preg_match(self::GROUP_PATTERN, $fallback) ? $fallback : null];
        if ($mode === self::DECISION_TABLE) {
            $id = (string) ($rule['decisionTableId'] ?? '');
            $out['decisionTableId'] = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) ? strtolower($id) : null;
            $out['inputs'] = self::fieldMap($rule['inputs'] ?? []);
            $groups = [];
            foreach ((array) ($rule['resultGroupMap'] ?? []) as $result => $group) {
                if (is_string($group) && preg_match(self::GROUP_PATTERN, $group) && mb_strlen((string) $result) <= 120) {
                    $groups[(string) $result] = $group;
                }
            }
            $out['resultGroupMap'] = $groups;

            return array_filter($out, fn ($v) => $v !== null && $v !== []);
        }
        if ($mode === self::FIELD) {
            $out['fields'] = self::keys($rule['fields'] ?? []);
            $out['requiredUnless'] = self::conditions($rule['requiredUnless'] ?? []);
        }
        if ($mode !== self::REQUESTER) {
            // no modo requester excluir o solicitante seria contraditório
            $out['excludeRequester'] = ! empty($rule['excludeRequester']);
            $out['excludeFields'] = self::keys($rule['excludeFields'] ?? []);
        }

        return array_filter($out, fn ($v) => $v !== null && $v !== [] && $v !== false);
    }

    /**
     * Coluna da regra de decisão => chave do campo do formulário.
     *
     * @return array<string,string>
     */
    public static function fieldMap(mixed $map): array
    {
        $out = [];
        foreach ((array) $map as $column => $field) {
            if (is_string($field) && preg_match(FormioSchema::KEY_PATTERN, (string) $column) && preg_match(FormioSchema::KEY_PATTERN, $field)) {
                $out[(string) $column] = $field;
            }
        }

        return $out;
    }

    /** Atribuição que manda a tarefa a uma pessoa (e não a um grupo). */
    public static function isDirect(?array $rule): bool
    {
        return $rule !== null && $rule['mode'] !== self::DECISION_TABLE;
    }

    /** @return list<string> */
    private static function keys(mixed $list): array
    {
        $keys = array_filter(array_map('strval', array_filter((array) $list, 'is_scalar')), fn ($k) => preg_match(FormioSchema::KEY_PATTERN, $k) === 1);

        return array_values(array_unique($keys));
    }

    /** @return array<string,string|int|float|bool> */
    private static function conditions(mixed $map): array
    {
        $out = [];
        foreach ((array) $map as $key => $value) {
            if (is_scalar($value) && preg_match(FormioSchema::KEY_PATTERN, (string) $key) && (! is_string($value) || preg_match('/^[\w .\-]{1,100}$/u', $value))) {
                $out[(string) $key] = $value;
            }
        }

        return $out;
    }
}
