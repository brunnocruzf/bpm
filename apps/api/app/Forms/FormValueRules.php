<?php

namespace App\Forms;

/**
 * Regras de formato dos componentes de uso geral (M06): CPF, CNPJ, telefone com DDD, CEP e números em pt-BR.
 * Cada regra devolve o valor canônico (com máscara) ou null quando o texto não vale.
 */
final class FormValueRules
{
    /** CPF com dígito verificador; aceita com ou sem máscara. Devolve 000.000.000-00. */
    public static function cpf(string $value): ?string
    {
        if (preg_match('/^[\d.\-\s]+$/', $value) !== 1) {
            return null;
        }
        $d = self::digits($value);
        if (strlen($d) !== 11 || preg_match('/^(\d)\1{10}$/', $d) === 1) {
            return null;
        }
        for ($length = 9; $length <= 10; $length++) {
            $sum = 0;
            for ($i = 0; $i < $length; $i++) {
                $sum += (int) $d[$i] * ($length + 1 - $i);
            }
            if ((int) $d[$length] !== (($sum * 10) % 11) % 10) {
                return null;
            }
        }

        return sprintf('%s.%s.%s-%s', substr($d, 0, 3), substr($d, 3, 3), substr($d, 6, 3), substr($d, 9, 2));
    }

    /**
     * CNPJ com dígito verificador; aceita com ou sem máscara. Os 12 primeiros caracteres podem ser letras
     * (CNPJ alfanumérico, em vigor desde julho de 2026): o valor de cada caractere é o código ASCII menos 48.
     * Devolve XX.XXX.XXX/XXXX-DD.
     */
    public static function cnpj(string $value): ?string
    {
        $raw = strtoupper(trim($value));
        if (preg_match('/^[0-9A-Z.\/\-\s]+$/', $raw) !== 1) {
            return null;
        }
        $c = preg_replace('/[^0-9A-Z]/', '', $raw) ?? '';
        if (strlen($c) !== 14 || preg_match('/^\d{2}$/', substr($c, 12)) !== 1 || preg_match('/^(.)\1{13}$/', $c) === 1) {
            return null;
        }
        foreach ([12, 13] as $length) {
            $sum = 0;
            for ($i = 0; $i < $length; $i++) {
                $weight = (($length - 1 - $i) % 8) + 2;
                $sum += (ord($c[$i]) - 48) * $weight;
            }
            $rest = $sum % 11;
            if ((int) $c[$length] !== ($rest < 2 ? 0 : 11 - $rest)) {
                return null;
            }
        }

        return sprintf('%s.%s.%s/%s-%s', substr($c, 0, 2), substr($c, 2, 3), substr($c, 5, 3), substr($c, 8, 4), substr($c, 12, 2));
    }

    /**
     * Telefone brasileiro com DDD: (11) 99999-9999 (celular, começa por 9) ou (11) 3333-4444. Aceita +55 e qualquer
     * pontuação. Devolve o número com a máscara.
     */
    public static function phone(string $value): ?string
    {
        if (preg_match('/^[\d\s()+\-.]+$/', $value) !== 1) {
            return null;
        }
        $d = self::digits($value);
        if (in_array(strlen($d), [12, 13], true) && str_starts_with($d, '55')) {
            $d = substr($d, 2);
        }
        $length = strlen($d);
        if (($length !== 10 && $length !== 11) || $d[0] === '0' || $d[1] === '0') {
            return null;
        }
        $number = substr($d, 2);
        if ($length === 11 ? $number[0] !== '9' : $number[0] === '0' || $number[0] === '1') {
            return null;
        }

        return $length === 11
            ? sprintf('(%s) %s-%s', substr($d, 0, 2), substr($d, 2, 5), substr($d, 7))
            : sprintf('(%s) %s-%s', substr($d, 0, 2), substr($d, 2, 4), substr($d, 6));
    }

    /** CEP de 8 números, com ou sem hífen. Devolve 00000-000. */
    public static function cep(string $value): ?string
    {
        if (preg_match('/^\s*\d{5}-?\d{3}\s*$/', $value) !== 1) {
            return null;
        }
        $d = self::digits($value);

        return $d === '00000000' ? null : substr($d, 0, 5).'-'.substr($d, 5);
    }

    /**
     * Número vindo do navegador: número JSON ou texto. Com vírgula vale o formato pt-BR ("1.234,56" e "1234,56");
     * sem vírgula vale o ponto decimal ("1234.56"). "R$" e "%" são ignorados. Texto que não é número devolve null.
     */
    public static function number(mixed $value): int|float|null
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return is_finite($value) ? $value : null;
        }
        if (! is_string($value)) {
            return null;
        }
        $s = trim(str_replace(['R$', '%', "\u{00A0}", ' '], '', $value));
        if (str_contains($s, ',')) {
            if (preg_match('/^-?(\d{1,3}(\.\d{3})+|\d+)(,\d+)?$/', $s) !== 1) {
                return null;
            }
            $s = str_replace(',', '.', str_replace('.', '', $s));
        } elseif (preg_match('/^-?\d+(\.\d+)?$/', $s) !== 1) {
            return null;
        }

        // sem casas no texto, o número é inteiro (como o "+ 0" do PHP), se couber
        return str_contains($s, '.') || abs((float) $s) >= 1e15 ? (float) $s : (int) $s;
    }

    /** Número no formato pt-BR sem zeros à direita ("1.234,5"). */
    public static function format(int|float $n): string
    {
        return rtrim(rtrim(number_format((float) $n, 10, ',', '.'), '0'), ',');
    }

    public static function digits(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }
}
