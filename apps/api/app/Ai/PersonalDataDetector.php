<?php

namespace App\Ai;

/**
 * Procura dados pessoais no texto do pedido ao agente (ADR-0030, B09): CPF, CNPJ, e-mail e telefone brasileiro. É um aviso que a
 * pessoa confirma (ou um bloqueio, por configuração), nunca uma garantia. CPF e CNPJ só contam com dígito verificador válido e sem
 * sequência repetida; falso positivo é preferível a deixar passar. Devolve só tipo e quantidade: o valor achado nunca sai daqui.
 */
final class PersonalDataDetector
{
    /** @var list<string> ordem fixa da resposta */
    public const TYPES = ['cpf', 'cnpj', 'email', 'phone'];

    /** @return list<array{type:string,count:int}> */
    public static function scan(string $text): array
    {
        $counts = array_fill_keys(self::TYPES, 0);
        // cada achado é retirado do texto para que o mesmo trecho não conte duas vezes (um CPF não vira telefone)
        $text = self::consume($text, '/(?<![\d.\/-])\d{2}\.?\d{3}\.?\d{3}\/?\d{4}-?\d{2}(?![\d])/', fn (string $m) => self::validCnpj($m), $counts['cnpj']);
        $text = self::consume($text, '/(?<![\d.\/-])\d{3}\.?\d{3}\.?\d{3}-?\d{2}(?![\d])/', fn (string $m) => self::validCpf($m), $counts['cpf']);
        $text = self::consume($text, '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)*\.[A-Za-z]{2,}/', fn () => true, $counts['email']);
        // celular: DDD + 9 + 8 dígitos, com ou sem máscara e com ou sem +55
        $text = self::consume($text, '/(?<![\d])(?:\+55[\s.\-]?)?\(?[1-9][1-9]\)?[\s.\-]?9\d{4}[\s.\-]?\d{4}(?![\d])/', fn () => true, $counts['phone']);
        // fixo: DDD + 8 dígitos; sem máscara não é distinguível de um número qualquer, então exige parênteses, separador ou +55
        self::consume($text, '/(?<![\d])(?:\+55[\s.\-]?)?(?:\([1-9][1-9]\)|[1-9][1-9])[\s.\-]?[2-5]\d{3}[\s.\-]?\d{4}(?![\d])/', fn (string $m) => preg_match('/\D/', $m) === 1, $counts['phone']);

        $out = [];
        foreach (self::TYPES as $type) {
            if ($counts[$type] > 0) {
                $out[] = ['type' => $type, 'count' => $counts[$type]];
            }
        }

        return $out;
    }

    /** @param callable(string):bool $accept */
    private static function consume(string $text, string $pattern, callable $accept, int &$count): string
    {
        return (string) preg_replace_callback($pattern, function (array $m) use ($accept, &$count) {
            if (! $accept($m[0])) {
                return $m[0];
            }
            $count++;

            return ' ';
        }, $text);
    }

    public static function validCpf(string $value): bool
    {
        $d = preg_replace('/\D/', '', $value) ?? '';
        if (strlen($d) !== 11 || preg_match('/^(\d)\1{10}$/', $d) === 1) {
            return false;
        }
        for ($t = 9; $t < 11; $t++) {
            $sum = 0;
            for ($i = 0; $i < $t; $i++) {
                $sum += (int) $d[$i] * (($t + 1) - $i);
            }
            if (((10 * $sum) % 11) % 10 !== (int) $d[$t]) {
                return false;
            }
        }

        return true;
    }

    public static function validCnpj(string $value): bool
    {
        $d = preg_replace('/\D/', '', $value) ?? '';
        if (strlen($d) !== 14 || preg_match('/^(\d)\1{13}$/', $d) === 1) {
            return false;
        }
        foreach ([12, 13] as $t) {
            $weights = $t === 12 ? [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2] : [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
            $sum = 0;
            foreach ($weights as $i => $w) {
                $sum += (int) $d[$i] * $w;
            }
            $digit = $sum % 11 < 2 ? 0 : 11 - ($sum % 11);
            if ($digit !== (int) $d[$t]) {
                return false;
            }
        }

        return true;
    }
}
