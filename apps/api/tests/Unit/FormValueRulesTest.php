<?php

namespace Tests\Unit;

use App\Forms\FormValueRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FormValueRulesTest extends TestCase
{
    public function test_cpf_checks_digits_and_formats_with_mask(): void
    {
        $this->assertSame('529.982.247-25', FormValueRules::cpf('52998224725'));
        $this->assertSame('529.982.247-25', FormValueRules::cpf(' 529.982.247-25 '));
        $this->assertNull(FormValueRules::cpf('529.982.247-24'));
        $this->assertNull(FormValueRules::cpf('111.111.111-11'));
        $this->assertNull(FormValueRules::cpf('5299822472'));
        $this->assertNull(FormValueRules::cpf('529.982.247-2x'));
    }

    public function test_cnpj_accepts_numeric_and_alphanumeric(): void
    {
        $this->assertSame('11.222.333/0001-81', FormValueRules::cnpj('11222333000181'));
        $this->assertSame('12.ABC.345/01DE-35', FormValueRules::cnpj('12abc34501de35'));
        $this->assertNull(FormValueRules::cnpj('11.222.333/0001-80'));
        $this->assertNull(FormValueRules::cnpj('00000000000000'));
        $this->assertNull(FormValueRules::cnpj('11.222.333/0001-8A'));
    }

    #[DataProvider('phones')]
    public function test_phone_needs_ddd(string $input, ?string $expected): void
    {
        $this->assertSame($expected, FormValueRules::phone($input));
    }

    /** @return array<string,array{string,?string}> */
    public static function phones(): array
    {
        return [
            'celular' => ['11999998888', '(11) 99999-8888'],
            'fixo com pontuação' => ['(11) 3333-4444', '(11) 3333-4444'],
            'com +55' => ['+55 (21) 98888-7777', '(21) 98888-7777'],
            'sem DDD' => ['99999-8888', null],
            'DDD zero' => ['(01) 99999-8888', null],
            'celular sem 9' => ['(11) 89999-8888', null],
            'letras' => ['(11) 9999a-8888', null],
        ];
    }

    public function test_cep_has_eight_digits(): void
    {
        $this->assertSame('01310-100', FormValueRules::cep('01310100'));
        $this->assertSame('01310-100', FormValueRules::cep('01310-100'));
        $this->assertNull(FormValueRules::cep('0131-0100'));
        $this->assertNull(FormValueRules::cep('00000-000'));
    }

    public function test_number_reads_pt_br_and_plain_text(): void
    {
        $this->assertSame(1234.56, FormValueRules::number('1.234,56'));
        $this->assertSame(1234.56, FormValueRules::number('1234,56'));
        $this->assertSame(1234.56, FormValueRules::number('1234.56'));
        $this->assertSame(5, FormValueRules::number('5'));
        $this->assertSame(1500.0, FormValueRules::number('R$ 1.500,00'));
        $this->assertSame(-3.5, FormValueRules::number('-3,5'));
        $this->assertSame(10.5, FormValueRules::number(10.5));
        $this->assertNull(FormValueRules::number('12,3,4'));
        $this->assertNull(FormValueRules::number('abc'));
        $this->assertNull(FormValueRules::number(true));
        $this->assertSame('1.234,5', FormValueRules::format(1234.5));
    }
}
