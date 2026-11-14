<?php

namespace Tests\Unit;

use App\Decision\DecisionCell;
use App\Decision\DecisionEvaluator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** N13: gramática fechada das condições da regra de decisão e política "primeira linha que casa". */
class DecisionCellTest extends TestCase
{
    /** @return array<string,array{0:?string,1:string,2:mixed,3:bool}> */
    public static function cases(): array
    {
        return [
            'vazio vale para tudo' => ['', 'number', 10, true],
            'vazio casa até valor ausente' => [null, 'number', null, true],
            'menor ou igual' => ['<= 5000', 'number', 5000, true],
            'símbolo ≤' => ['≤ 5000', 'number', 5001, false],
            'faixa com e' => ['> 5000 e <= 20000', 'number', 12000, true],
            'faixa fora' => ['> 5000 e <= 20000', 'number', 25000, false],
            'ou entre grupos' => ['< 10 ou > 100', 'number', 500, true],
            'e antes de ou' => ['< 10 ou > 100 e < 200', 'number', 150, true],
            'e antes de ou (fora)' => ['< 10 ou > 100 e < 200', 'number', 300, false],
            'texto igual sem operador' => ['Importação', 'string', 'importação', true],
            'texto diferente' => ['!= Importação', 'string', 'Nacional', true],
            'texto com e entre aspas' => ['= "Café e Leite"', 'string', 'café e leite', true],
            'valor ausente não casa' => ['> 1', 'number', null, false],
            'número pt-BR' => ['>= 1.234,50', 'number', 1234.5, true],
            'entrada em texto pt-BR' => ['> 1000', 'currency', '1.500,00', true],
            'booleano' => ['= Sim', 'boolean', true, true],
            'booleano texto' => ['= Não', 'boolean', 'nao', true],
            'data' => ['>= 01/11/2026', 'date', '2026-11-13', true],
            'data antes' => ['< 01/11/2026', 'date', '2026-11-13', false],
        ];
    }

    #[DataProvider('cases')]
    public function test_cell_matching(?string $cell, string $type, mixed $input, bool $expected): void
    {
        $this->assertSame($expected, DecisionCell::matches(DecisionCell::parse($cell, $type), $input, $type));
    }

    /** @return array<string,array{0:string,1:string,2:string}> */
    public static function invalid(): array
    {
        return [
            'maior em texto' => ['> abc', 'string', 'só valem para número, moeda e data'],
            'número inválido' => ['> abc', 'number', 'não é um número válido'],
            'e sem lado' => ['> 1 e', 'number', 'Falta um valor'],
            'operador sem valor' => ['>=', 'number', 'Falta o valor'],
            'aspas abertas' => ['= "x', 'string', 'Aspas sem fechar'],
            'booleano inválido' => ['= talvez', 'boolean', 'Sim nem Não'],
            'data inválida' => ['= 31/02/2026', 'date', 'data válida'],
        ];
    }

    #[DataProvider('invalid')]
    public function test_invalid_cells_are_refused_in_portuguese(string $cell, string $type, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        DecisionCell::parse($cell, $type);
    }

    /** @return array<string,mixed> */
    private function table(): array
    {
        return [
            'inputs' => [['key' => 'valor', 'label' => 'Valor', 'type' => 'number'], ['key' => 'categoria', 'label' => 'Categoria', 'type' => 'string']],
            'output' => ['key' => 'nivel', 'label' => 'Nível', 'type' => 'string'],
            'rows' => [
                ['id' => 'a', 'conditions' => ['valor' => '<= 5000', 'categoria' => null], 'result' => 'Gestor'],
                ['id' => 'b', 'conditions' => ['valor' => '> 20000', 'categoria' => '= Importação'], 'result' => 'Diretoria'],
                ['id' => 'c', 'conditions' => ['valor' => '> 20000', 'categoria' => null], 'result' => 'Gerência e Diretoria'],
            ],
            'defaultRow' => ['result' => 'Gerência'],
        ];
    }

    public function test_first_matching_row_wins_and_the_others_are_reported(): void
    {
        $r = DecisionEvaluator::evaluate($this->table(), ['valor' => 25000, 'categoria' => 'Importação']);

        $this->assertSame(2, $r['rowNumber']);
        $this->assertSame('Diretoria', $r['result']);
        $this->assertSame([3], $r['alsoMatchedRows']);
        $this->assertSame(['c'], $r['alsoMatchedRowIds']);
        $this->assertSame('Valor > 20.000 e Categoria = Importação', $r['matchedConditions']);
        $this->assertSame('A linha 2 casou: Valor > 20.000 e Categoria = Importação. A linha 3 também casaria, mas vale a de cima.', DecisionEvaluator::message($r));
    }

    public function test_default_row_applies_when_nothing_matches(): void
    {
        $r = DecisionEvaluator::evaluate($this->table(), ['valor' => 10000, 'categoria' => 'Nacional']);

        $this->assertNull($r['rowNumber']);
        $this->assertSame('Gerência', $r['result']);
        $this->assertSame('Nenhuma linha casou: vale a linha padrão ★, com o resultado "Gerência".', DecisionEvaluator::message($r));
    }

    public function test_missing_input_falls_to_the_default_row(): void
    {
        $r = DecisionEvaluator::evaluate($this->table(), ['categoria' => 'Nacional']);

        $this->assertSame('Gerência', $r['result']);
    }
}
