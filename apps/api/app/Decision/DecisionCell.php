<?php

namespace App\Decision;

use App\Forms\FormValueRules;
use InvalidArgumentException;

/**
 * Condição de uma célula da regra de decisão (N13), na gramática fechada:
 *
 *   célula    = vazio | grupo ("ou" grupo)*
 *   grupo     = comparação ("e" comparação)*
 *   comparação = [operador] valor        operador: = != ≠ < <= ≤ > >= ≥   (sem operador vale "=")
 *
 * "e" tem precedência sobre "ou". Vazio significa "qualquer valor". Texto com " e " ou " ou " vai entre aspas.
 * Operadores de ordem só valem para número, moeda e data. Nunca vira expressão de motor: é avaliada aqui.
 */
final class DecisionCell
{
    public const TYPES = ['number', 'currency', 'string', 'boolean', 'date'];

    private const OPERATORS = ['>=' => '>=', '≥' => '>=', '<=' => '<=', '≤' => '<=', '!=' => '!=', '≠' => '!=', '=' => '=', '<' => '<', '>' => '>'];

    private const ORDER = ['<', '<=', '>', '>='];

    /**
     * @return list<list<array{op:string,value:int|float|string|bool}>>|null null = qualquer valor; senão lista de grupos "ou" de comparações "e"
     *
     * @throws InvalidArgumentException com a mensagem em português para o editor
     */
    public static function parse(?string $text, string $type, bool $strict = false): ?array
    {
        $text = trim((string) $text);
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) > 300) {
            throw new InvalidArgumentException('A condição é longa demais (máximo de 300 caracteres).');
        }
        if (preg_match('/(^|\s)(e|ou)$/iu', $text) === 1 || preg_match('/^(e|ou)\s/iu', $text) === 1) {
            throw new InvalidArgumentException('Falta um valor antes ou depois de "e" / "ou". Texto com essas palavras vai entre aspas.');
        }
        $groups = [];
        foreach (self::split($text, 'ou') as $groupText) {
            $group = [];
            foreach (self::split($groupText, 'e') as $part) {
                $group[] = self::comparison(trim($part), $type, $strict);
            }
            $groups[] = $group;
        }

        return $groups;
    }

    /**
     * Avalia o valor de entrada contra a célula. Valor ausente nunca casa com uma condição.
     *
     * @param  list<list<array{op:string,value:int|float|string|bool}>>|null  $cell
     */
    public static function matches(?array $cell, mixed $input, string $type): bool
    {
        if ($cell === null) {
            return true;
        }
        $value = self::normalize($input, $type);
        if ($value === null) {
            return false;
        }
        foreach ($cell as $group) {
            foreach ($group as $cmp) {
                if (! self::compare($value, $cmp['op'], $cmp['value'], $type)) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    /** Texto legível da célula ("Valor > 20.000 e Valor <= 50.000"); vazio quando é "qualquer". */
    public static function describe(?array $cell, string $label, string $type): string
    {
        if ($cell === null) {
            return '';
        }
        $groups = [];
        foreach ($cell as $group) {
            $groups[] = implode(' e ', array_map(fn ($c) => $label.' '.$c['op'].' '.self::show($c['value'], $type), $group));
        }

        return implode(' ou ', $groups);
    }

    /** @return list<string> */
    private static function split(string $text, string $word): array
    {
        $parts = [];
        $buffer = '';
        $quoted = false;
        $len = mb_strlen($text);
        for ($i = 0; $i < $len; $i++) {
            $ch = mb_substr($text, $i, 1);
            if ($ch === '"') {
                $quoted = ! $quoted;
            }
            if (! $quoted && preg_match('/\s/u', $ch) === 1) {
                $rest = mb_substr($text, $i);
                if (preg_match('/^\s+'.$word.'\s+/iu', $rest, $m) === 1) {
                    $parts[] = $buffer;
                    $buffer = '';
                    $i += mb_strlen($m[0]) - 1;

                    continue;
                }
            }
            $buffer .= $ch;
        }
        if ($quoted) {
            throw new InvalidArgumentException('Aspas sem fechar na condição.');
        }
        $parts[] = $buffer;
        foreach ($parts as $p) {
            if (trim($p) === '') {
                throw new InvalidArgumentException("Falta um valor antes ou depois de \"$word\".");
            }
        }

        return $parts;
    }

    /** @return array{op:string,value:int|float|string|bool} */
    private static function comparison(string $part, string $type, bool $strict = false): array
    {
        $op = '=';
        foreach (['>=', '≥', '<=', '≤', '!=', '≠', '=', '<', '>'] as $symbol) {
            if (str_starts_with($part, $symbol)) {
                $op = self::OPERATORS[$symbol];
                $part = trim(substr($part, strlen($symbol)));
                break;
            }
        }
        if ($part === '') {
            throw new InvalidArgumentException('Falta o valor depois do operador.');
        }
        if (in_array($op, self::ORDER, true) && ! in_array($type, ['number', 'currency', 'date'], true)) {
            throw new InvalidArgumentException('«Maior que» e «menor que» só valem para número, moeda e data.');
        }
        if (str_starts_with($part, '"')) {
            if (! str_ends_with($part, '"') || strlen($part) < 2) {
                throw new InvalidArgumentException('Texto entre aspas mal formado.');
            }
            $part = substr($part, 1, -1);
        }

        return ['op' => $op, 'value' => self::literal($part, $type, $strict)];
    }

    private static function literal(string $text, string $type, bool $strict = false): int|float|string|bool
    {
        switch ($type) {
            case 'number':
            case 'currency':
                // Ao salvar a regra, "5.000" (ponto de milhar sem vírgula) é recusado: lido como decimal valeria 5. Regras já
                // publicadas seguem sendo avaliadas como sempre (strict só vale na validação).
                if ($strict && preg_match('/^-?\d{1,3}(\.\d{3})+$/', trim($text)) === 1 && substr_count($text, '.') === 1) {
                    $plain = str_replace('.', '', trim($text));
                    throw new InvalidArgumentException("Número ambíguo: \"$text\". Para o valor inteiro, escreva ".trim($text).",00 ou $plain.");
                }
                $n = FormValueRules::number($text);
                if ($n === null) {
                    throw new InvalidArgumentException("\"$text\" não é um número válido.");
                }

                return $n;
            case 'boolean':
                $b = self::bool($text);
                if ($b === null) {
                    throw new InvalidArgumentException("\"$text\" não é Sim nem Não.");
                }

                return $b;
            case 'date':
                $d = self::date($text);
                if ($d === null) {
                    throw new InvalidArgumentException("\"$text\" não é uma data válida (use dd/mm/aaaa).");
                }

                return $d;
            default:
                if (preg_match('/[\x00-\x1F\x7F]/u', $text) === 1) {
                    throw new InvalidArgumentException('Texto com caracteres inválidos.');
                }

                return $text;
        }
    }

    private static function normalize(mixed $input, string $type): int|float|string|bool|null
    {
        if ($input === null || $input === '' || is_array($input)) {
            return null;
        }

        return match ($type) {
            'number', 'currency' => FormValueRules::number($input),
            'boolean' => is_bool($input) ? $input : self::bool((string) $input),
            'date' => self::date((string) $input),
            default => is_scalar($input) ? (string) (is_bool($input) ? ($input ? 'true' : 'false') : $input) : null,
        };
    }

    private static function compare(int|float|string|bool $a, string $op, int|float|string|bool $b, string $type): bool
    {
        if ($type === 'string') {
            $same = mb_strtolower(trim((string) $a)) === mb_strtolower(trim((string) $b));

            return $op === '=' ? $same : ! $same;
        }
        $cmp = $a <=> $b;

        return match ($op) {
            '=' => $cmp === 0,
            '!=' => $cmp !== 0,
            '<' => $cmp < 0,
            '<=' => $cmp <= 0,
            '>' => $cmp > 0,
            '>=' => $cmp >= 0,
            default => false,
        };
    }

    private static function bool(string $text): ?bool
    {
        return match (mb_strtolower(trim($text))) {
            'sim', 'true', '1', 's' => true,
            'não', 'nao', 'false', '0', 'n' => false,
            default => null,
        };
    }

    /** Data como "aaaa-mm-dd", que se compara como texto. */
    private static function date(string $text): ?string
    {
        $text = trim($text);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $text, $m) === 1) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $text, $m) === 1) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }

        return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    public static function show(int|float|string|bool $value, string $type): string
    {
        return match (true) {
            is_bool($value) => $value ? 'Sim' : 'Não',
            is_int($value) || is_float($value) => FormValueRules::format($value),
            $type === 'date' && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1 => "$m[3]/$m[2]/$m[1]",
            default => $value,
        };
    }
}
