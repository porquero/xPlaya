<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Infrastructure\Formula;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Contract\EntityGatewayInterface;
use Xplaya\Core\Access\Exception\FormulaException;
use Xplaya\Core\Access\RowMapper;
use Xplaya\Core\Infrastructure\Formula\SymfonyFormulaEvaluator;
use Xplaya\Tests\Unit\Access\Automation\Support\FakeEntityMetas;

/**
 * evaluateExpression()/validateExpression(): one expression, one value - what
 * an automation rule needs - plus the previous() and target() functions that
 * only exist for rules.
 */
final class SymfonyFormulaEvaluatorExpressionTest extends TestCase
{
    private SymfonyFormulaEvaluator $evaluator;
    private FakeEntityMetas $metas;

    protected function setUp(): void
    {
        $this->metas = FakeEntityMetas::standard();
        $this->evaluator = new SymfonyFormulaEvaluator($this->createStub(EntityGatewayInterface::class), $this->metas, new RowMapper());
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $context
     */
    private function eval(string $expression, array $record = [], array $context = []): mixed
    {
        return $this->evaluator->evaluateExpression($expression, $this->metas->get('Venta'), $record, $context);
    }

    public function test_it_evaluates_arithmetic_comparisons_and_text_over_the_record_fields(): void
    {
        $record = ['total' => 100, 'estado' => 'Pagada', 'nota' => 'hola'];

        self::assertSame(200, $this->eval('total * 2', $record));
        self::assertTrue($this->eval('total > 50 && estado == "Pagada"', $record));
        self::assertFalse($this->eval('total > 500', $record));
        self::assertSame('hola!', $this->eval("nota ~ '!'", $record));
        self::assertSame(-100, $this->eval('-total', $record));
    }

    public function test_it_can_call_the_fixed_catalogue_of_functions(): void
    {
        $record = ['nota' => null, 'estado' => 'pagada'];

        self::assertSame('PAGADA', $this->eval('upper(estado)', $record));
        self::assertSame('sin nota', $this->eval("coalesce(nota, 'sin nota')", $record));
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $this->eval('now()', $record));
    }

    public function test_previous_reads_the_record_as_it_was_before_the_save(): void
    {
        $context = ['previous' => ['estado' => 'Borrador'], 'target' => ['estado' => 'Pagada']];

        self::assertSame('Borrador', $this->eval("previous('estado')", ['estado' => 'Pagada'], $context));
        self::assertTrue($this->eval("previous('estado') != estado", ['estado' => 'Pagada'], $context));
    }

    public function test_previous_of_a_field_the_record_did_not_have_is_null_not_an_error(): void
    {
        self::assertNull($this->eval("previous('estado')", [], ['previous' => []]), 'a creation has an empty "before"');
        self::assertNull($this->eval("previous('noExiste')", [], ['previous' => ['estado' => 'x']]));
    }

    public function test_target_reaches_the_triggering_record_from_a_scope_that_is_another_record(): void
    {
        // The scope is a line; the triggering record is the sale.
        $line = ['cantidad' => 3];
        $context = ['target' => ['estado' => 'Pagada', 'total' => 90]];

        self::assertSame(270, $this->eval("cantidad * target('total')", $line, $context));
    }

    public function test_created_exposes_the_ids_of_records_made_by_earlier_actions(): void
    {
        self::assertSame('new-1', $this->eval("created['salida']", [], ['created' => ['salida' => 'new-1']]));
    }

    public function test_previous_and_target_outside_a_rule_are_an_error_not_a_silent_null(): void
    {
        foreach (["previous('estado')", "target('estado')"] as $expression) {
            try {
                $this->eval($expression, ['estado' => 'x']);
                self::fail("{$expression} must not work outside a rule");
            } catch (FormulaException $e) {
                self::assertStringContainsString('solo se puede usar en una regla automática', $e->getMessage());
            }
        }
    }

    public function test_the_existing_entity_script_cannot_use_them_either(): void
    {
        $this->expectException(FormulaException::class);
        $this->expectExceptionMessage('solo se puede usar en una regla automática');

        $this->evaluator->evaluate("nota: previous('nota')", $this->metas->get('Venta'), ['nota' => 'x']);
    }

    public function test_a_broken_expression_names_itself_in_the_error(): void
    {
        $this->expectException(FormulaException::class);
        $this->expectExceptionMessage('total +');

        $this->eval('total +', ['total' => 1]);
    }

    public function test_an_unknown_variable_is_an_error(): void
    {
        $this->expectException(FormulaException::class);

        $this->eval('doesNotExist + 1', ['total' => 1]);
    }

    public function test_validate_accepts_fields_id_created_and_the_rule_functions(): void
    {
        $this->evaluator->validateExpression("total > 0 && previous('estado') != estado", $this->metas->get('Venta'));
        $this->evaluator->validateExpression("created['salida']", $this->metas->get('Venta'));
        $this->evaluator->validateExpression('id', $this->metas->get('Venta'));

        $this->addToAssertionCount(1);
    }

    public function test_validate_rejects_a_syntax_error_and_a_field_that_does_not_exist(): void
    {
        foreach (['total +', 'noExisteElCampo > 1'] as $expression) {
            try {
                $this->evaluator->validateExpression($expression, $this->metas->get('Venta'));
                self::fail("'{$expression}' should not validate");
            } catch (FormulaException $e) {
                self::assertStringContainsString($expression, $e->getMessage());
            }
        }
    }
}
