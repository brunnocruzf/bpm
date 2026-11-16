<?php

namespace App\Decision;

use App\Support\ApiProblem;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Forma da regra de decisão (N13): colunas de entrada, coluna de resultado, linhas e linha padrão.
 * `sanitize` aceita o que o editor envia (rascunho pode estar incompleto); `publishProblems` diz por que ainda não dá para publicar.
 */
final class DecisionDefinition
{
    public const MAX_INPUTS = 8;

    public const MAX_ROWS = 200;

    private const KEY = '/^[A-Za-z][A-Za-z0-9_]{0,39}$/';

    /**
     * @param  array<string,mixed>  $payload
     * @return array{inputs:list<array<string,mixed>>,output:array<string,mixed>,rows:list<array<string,mixed>>,defaultRow:array{result:string}}
     */
    public static function sanitize(array $payload): array
    {
        $errors = [];
        $inputs = [];
        $types = [];
        $raw = array_values((array) ($payload['inputs'] ?? []));
        if (count($raw) > self::MAX_INPUTS) {
            $errors['inputs'][] = 'Use no máximo '.self::MAX_INPUTS.' colunas de entrada.';
        }
        foreach (array_slice($raw, 0, self::MAX_INPUTS) as $i => $in) {
            $in = (array) $in;
            $key = (string) ($in['key'] ?? '');
            $label = trim(strip_tags((string) ($in['label'] ?? '')));
            $type = (string) ($in['type'] ?? 'string');
            if (preg_match(self::KEY, $key) !== 1) {
                $errors["inputs.$i.key"][] = 'Use letras, números e _ na chave da coluna, começando por letra.';
            } elseif (isset($types[$key])) {
                $errors["inputs.$i.key"][] = "A coluna \"$key\" está repetida.";
            }
            if ($label === '' || mb_strlen($label) > 80) {
                $errors["inputs.$i.label"][] = 'Dê um nome à coluna (até 80 caracteres).';
            }
            if (! in_array($type, DecisionCell::TYPES, true)) {
                $errors["inputs.$i.type"][] = 'Tipo de coluna inválido.';
                $type = 'string';
            }
            $types[$key] = $type;
            $inputs[] = array_filter(['key' => $key, 'label' => $label, 'type' => $type, 'hint' => self::hint($in['hint'] ?? null)], fn ($v) => $v !== null);
        }

        $out = (array) ($payload['output'] ?? []);
        $outKey = (string) ($out['key'] ?? 'resultado');
        $outLabel = trim(strip_tags((string) ($out['label'] ?? '')));
        if (preg_match(self::KEY, $outKey) !== 1) {
            $errors['output.key'][] = 'Use letras, números e _ na chave do resultado, começando por letra.';
        }
        if ($outLabel === '' || mb_strlen($outLabel) > 80) {
            $errors['output.label'][] = 'Dê um nome à coluna de resultado (até 80 caracteres).';
        }
        $output = array_filter(['key' => $outKey, 'label' => $outLabel, 'type' => 'string', 'hint' => self::hint($out['hint'] ?? null)], fn ($v) => $v !== null);

        $rows = [];
        $ids = [];
        $rawRows = array_values((array) ($payload['rows'] ?? []));
        if (count($rawRows) > self::MAX_ROWS) {
            $errors['rows'][] = 'Use no máximo '.self::MAX_ROWS.' linhas.';
        }
        foreach (array_slice($rawRows, 0, self::MAX_ROWS) as $n => $row) {
            $row = (array) $row;
            $number = $n + 1;
            $id = (string) ($row['id'] ?? '');
            if (preg_match('/^[A-Za-z0-9_\-]{1,40}$/', $id) !== 1 || isset($ids[$id])) {
                $id = 'r_'.Str::lower(Str::random(10));
            }
            $ids[$id] = true;
            $conditions = [];
            foreach ((array) ($row['conditions'] ?? []) as $key => $text) {
                if (! isset($types[(string) $key])) {
                    $errors["rows.$n.conditions"][] = "Linha $number: a coluna \"$key\" não existe.";

                    continue;
                }
                $text = $text === null ? null : trim((string) $text);
                try {
                    DecisionCell::parse($text, $types[(string) $key], true);
                } catch (InvalidArgumentException $e) {
                    $errors["rows.$n.conditions.$key"][] = "Linha $number, ".self::label($inputs, (string) $key).': '.$e->getMessage();
                }
                $conditions[(string) $key] = $text === '' ? null : $text;
            }
            foreach ($inputs as $in) {
                $conditions[$in['key']] ??= null;
            }
            $result = trim(strip_tags((string) ($row['result'] ?? '')));
            if (mb_strlen($result) > 120) {
                $errors["rows.$n.result"][] = "Linha $number: o resultado passa de 120 caracteres.";
            }
            $rows[] = ['id' => $id, 'conditions' => $conditions, 'result' => $result];
        }

        $default = trim(strip_tags((string) ($payload['defaultRow']['result'] ?? '')));
        if (mb_strlen($default) > 120) {
            $errors['defaultRow.result'][] = 'O resultado da linha padrão passa de 120 caracteres.';
        }
        if ($errors) {
            throw ApiProblem::validation($errors);
        }

        return ['inputs' => $inputs, 'output' => $output, 'rows' => $rows, 'defaultRow' => ['result' => $default]];
    }

    /**
     * O que impede a publicação (lista vazia = pode publicar).
     *
     * @param  array{inputs:list<array<string,mixed>>,output:array<string,mixed>,rows:list<array<string,mixed>>,defaultRow:array<string,mixed>}  $def
     * @return list<string>
     */
    public static function publishProblems(array $def): array
    {
        $problems = [];
        if ($def['inputs'] === []) {
            $problems[] = 'Inclua ao menos uma coluna de entrada.';
        }
        if (trim((string) ($def['defaultRow']['result'] ?? '')) === '') {
            $problems[] = 'Preencha o resultado da linha padrão ★: ela vale quando nenhuma das outras casa.';
        }
        foreach ($def['rows'] as $n => $row) {
            if (trim((string) $row['result']) === '') {
                $problems[] = 'Linha '.($n + 1).': preencha o resultado.';
            }
            // rascunho antigo com "5.000" (ponto de milhar sem vírgula): não publica sem corrigir
            foreach ($def['inputs'] as $in) {
                try {
                    DecisionCell::parse($row['conditions'][$in['key']] ?? null, (string) $in['type'], true);
                } catch (InvalidArgumentException $e) {
                    $problems[] = 'Linha '.($n + 1).', '.$in['label'].': '.$e->getMessage();
                }
            }
        }

        return $problems;
    }

    /**
     * Avisos que não impedem a publicação.
     *
     * @param  array{inputs:list<array<string,mixed>>,rows:list<array<string,mixed>>}  $def
     * @return list<string>
     */
    public static function warnings(array $def): array
    {
        $warnings = [];
        foreach ($def['rows'] as $n => $row) {
            $blank = true;
            foreach ($def['inputs'] as $in) {
                if (trim((string) ($row['conditions'][$in['key']] ?? '')) !== '') {
                    $blank = false;
                    break;
                }
            }
            if ($blank && isset($def['rows'][$n + 1])) {
                $warnings[] = 'A linha '.($n + 1).' vale para qualquer entrada: as linhas depois dela nunca serão usadas.';
                break;
            }
        }

        return $warnings;
    }

    /** @param list<array<string,mixed>> $inputs */
    private static function label(array $inputs, string $key): string
    {
        foreach ($inputs as $in) {
            if ($in['key'] === $key) {
                return (string) $in['label'];
            }
        }

        return $key;
    }

    private static function hint(mixed $hint): ?string
    {
        $hint = trim(strip_tags((string) $hint));

        return $hint === '' ? null : mb_substr($hint, 0, 120);
    }
}
