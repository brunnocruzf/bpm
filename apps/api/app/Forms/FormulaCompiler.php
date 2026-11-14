<?php

namespace App\Forms;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Fórmulas fechadas de campos calculados: não interpreta PHP, JavaScript ou expressões livres.
 */
final class FormulaCompiler
{
    private const BINARY = ['add', 'subtract', 'multiply', 'divide'];

    private const VARIADIC = ['min', 'max'];

    /**
     * @return array<string,mixed>
     */
    public static function normalize(mixed $formula): array
    {
        if (! is_array($formula)) {
            throw new InvalidArgumentException('A fórmula deve ser um objeto.');
        }

        if (isset($formula['field'])) {
            $field = (string) $formula['field'];
            if (! preg_match(FormioSchema::KEY_PATTERN, $field)) {
                throw new InvalidArgumentException("O campo «{$field}» é inválido.");
            }

            return ['field' => $field];
        }
        if (array_key_exists('number', $formula)) {
            if (! is_int($formula['number']) && ! is_float($formula['number']) && ! is_numeric($formula['number'])) {
                throw new InvalidArgumentException('O número da fórmula é inválido.');
            }

            return ['number' => (float) $formula['number']];
        }

        $op = (string) ($formula['op'] ?? '');
        if (in_array($op, self::BINARY, true) || in_array($op, self::VARIADIC, true)) {
            $args = $formula['args'] ?? null;
            if (! is_array($args)) {
                throw new InvalidArgumentException("A função «{$op}» precisa de argumentos.");
            }
            $min = in_array($op, self::BINARY, true) ? 2 : 1;
            if (count($args) < $min || count($args) > 20) {
                throw new InvalidArgumentException("A função «{$op}» precisa de ".($op === 'min' || $op === 'max' ? 'pelo menos um' : 'dois').' valores.');
            }

            return ['op' => $op, 'args' => array_map(self::normalize(...), array_values($args))];
        }
        if ($op === 'round') {
            $args = $formula['args'] ?? null;
            $decimals = $formula['decimals'] ?? null;
            if (! is_array($args) || count($args) !== 1 || ! is_int($decimals) || $decimals < 0 || $decimals > 6) {
                throw new InvalidArgumentException('A função «arredondar» precisa de um valor e de 0 a 6 casas decimais.');
            }

            return ['op' => 'round', 'args' => [self::normalize($args[0])], 'decimals' => $decimals];
        }
        if ($op === 'dateDiffDays') {
            $from = (string) ($formula['from'] ?? '');
            $to = (string) ($formula['to'] ?? '');
            if (! preg_match(FormioSchema::KEY_PATTERN, $from) || ! preg_match(FormioSchema::KEY_PATTERN, $to)) {
                throw new InvalidArgumentException('A diferença entre datas precisa de dois campos válidos.');
            }

            return ['op' => $op, 'from' => $from, 'to' => $to];
        }
        if ($op === 'sumColumn') {
            $field = (string) ($formula['field'] ?? '');
            $column = (string) ($formula['column'] ?? '');
            if (! preg_match(FormioSchema::KEY_PATTERN, $field) || ! preg_match(FormioSchema::KEY_PATTERN, $column)) {
                throw new InvalidArgumentException('A soma da coluna precisa de uma tabela e uma coluna válidas.');
            }

            return ['op' => $op, 'field' => $field, 'column' => $column];
        }

        throw new InvalidArgumentException('A fórmula contém uma operação não suportada.');
    }

    /**
     * @param  array<string,mixed>  $formula
     * @param  array<string,mixed>  $data
     * @param  array<string,list<array<string,mixed>>>  $grids
     */
    public static function evaluate(array $formula, array $data, array $grids = []): ?float
    {
        if (isset($formula['field'])) {
            $value = $data[$formula['field']] ?? null;

            return is_numeric($value) ? (float) $value : null;
        }
        if (array_key_exists('number', $formula)) {
            return (float) $formula['number'];
        }

        return match ($formula['op']) {
            'add' => self::combine($formula['args'], $data, $grids, fn (float $a, float $b): float => $a + $b),
            'subtract' => self::combine($formula['args'], $data, $grids, fn (float $a, float $b): float => $a - $b),
            'multiply' => self::combine($formula['args'], $data, $grids, fn (float $a, float $b): float => $a * $b),
            'divide' => self::divide($formula['args'], $data, $grids),
            'min' => self::aggregate($formula['args'], $data, $grids, min(...)),
            'max' => self::aggregate($formula['args'], $data, $grids, max(...)),
            'round' => ($value = self::evaluate($formula['args'][0], $data, $grids)) === null
                ? null : round($value, $formula['decimals']),
            'dateDiffDays' => self::dateDiff($data[$formula['from']] ?? null, $data[$formula['to']] ?? null),
            'sumColumn' => self::sumColumn($formula, $grids),
            default => null,
        };
    }

    /** @param list<array<string,mixed>> $args @param callable(float,float):float $operation */
    private static function combine(array $args, array $data, array $grids, callable $operation): ?float
    {
        $values = array_map(fn (array $arg) => self::evaluate($arg, $data, $grids), $args);
        if (in_array(null, $values, true)) {
            return null;
        }
        $result = array_shift($values);
        foreach ($values as $value) {
            $result = $operation($result, $value);
        }

        return $result;
    }

    /** @param list<array<string,mixed>> $args */
    private static function divide(array $args, array $data, array $grids): ?float
    {
        $values = array_map(fn (array $arg) => self::evaluate($arg, $data, $grids), $args);
        if (in_array(null, $values, true)) {
            return null;
        }
        $result = array_shift($values);
        foreach ($values as $value) {
            if ($value == 0.0) {
                return null;
            }
            $result /= $value;
        }

        return $result;
    }

    /** @param list<array<string,mixed>> $args @param callable(float...):float $operation */
    private static function aggregate(array $args, array $data, array $grids, callable $operation): ?float
    {
        $values = array_map(fn (array $arg) => self::evaluate($arg, $data, $grids), $args);
        if (in_array(null, $values, true)) {
            return null;
        }

        return $operation(...$values);
    }

    private static function dateDiff(mixed $from, mixed $to): ?float
    {
        if (! is_string($from) || ! is_string($to) || $from === '' || $to === '') {
            return null;
        }
        try {
            return (float) (new DateTimeImmutable($to))->diff(new DateTimeImmutable($from))->days * ((new DateTimeImmutable($to)) >= (new DateTimeImmutable($from)) ? 1 : -1);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array{op:string,field:string,column:string} $formula */
    private static function sumColumn(array $formula, array $grids): ?float
    {
        $rows = $grids[$formula['field']] ?? null;
        if ($rows === null) {
            return null;
        }
        $sum = 0.0;
        foreach ($rows as $row) {
            if (! is_numeric($row[$formula['column']] ?? null)) {
                return null;
            }
            $sum += (float) $row[$formula['column']];
        }

        return $sum;
    }
}
