<?php

namespace Tests\Unit;

use App\Forms\AutoFieldResolver;
use App\Forms\FormulaCompiler;
use App\Forms\SubmissionContext;
use App\Forms\SubmissionProcessor;
use App\Integrations\LookupRunner;
use App\Models\User;
use InvalidArgumentException;
use Tests\TestCase;

class FormulaCompilerTest extends TestCase
{
    public function test_evaluates_nested_formula_and_ignores_browser_value(): void
    {
        $processor = new SubmissionProcessor(
            $this->createStub(AutoFieldResolver::class),
            $this->createStub(LookupRunner::class),
        );
        $schema = ['components' => [
            ['type' => 'number', 'key' => 'quantity', 'label' => 'Quantidade'],
            ['type' => 'number', 'key' => 'unit', 'label' => 'Valor unitário'],
            ['type' => 'number', 'key' => 'total', 'label' => 'Total', 'calculation' => [
                'op' => 'multiply',
                'args' => [['field' => 'quantity'], ['field' => 'unit']],
            ]],
        ]];

        $processed = $processor->process($schema, ['quantity' => 3, 'unit' => 10, 'total' => 999], new SubmissionContext(new User, null));

        $this->assertSame(30.0, $processed->data['total']);
    }

    public function test_division_by_zero_results_in_empty_value(): void
    {
        $formula = FormulaCompiler::normalize(['op' => 'divide', 'args' => [['number' => 5], ['number' => 0]]]);

        $this->assertNull(FormulaCompiler::evaluate($formula, []));
    }

    public function test_rejects_open_ended_formula_operations(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FormulaCompiler::normalize(['op' => 'custom', 'args' => [['number' => 1]]]);
    }
}
