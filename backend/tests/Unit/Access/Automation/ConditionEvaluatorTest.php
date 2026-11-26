<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Automation;

use Xplaya\Core\Access\Automation\ConditionEvaluator;
use Xplaya\Core\Access\Automation\ConditionOperator;
use Xplaya\Core\Access\Automation\RuleCondition;
use Xplaya\Core\Access\Exception\FormulaException;
use Xplaya\Tests\Unit\Access\Automation\Support\AutomationTestCase;

final class ConditionEvaluatorTest extends AutomationTestCase
{
    private ConditionEvaluator $conditions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->conditions = new ConditionEvaluator($this->expressions);
    }

    private function holds(RuleCondition $condition, \Xplaya\Core\Access\Automation\RecordChange $change): bool
    {
        return $this->conditions->matches([$condition], $this->metas->get('Venta'), $change);
    }

    private function field(ConditionOperator $operator, string $field, mixed $value = null): RuleCondition
    {
        return new RuleCondition($operator, $field, $value);
    }

    public function test_a_rule_with_no_conditions_always_holds(): void
    {
        self::assertTrue($this->conditions->matches([], $this->metas->get('Venta'), $this->created('Venta', 'v1', [])));
    }

    public function test_equals_and_not_equals_look_at_the_record_as_it_is_now(): void
    {
        $change = $this->updated('Venta', 'v1', ['estado' => 'Borrador'], ['estado' => 'Pagada']);

        self::assertTrue($this->holds($this->field(ConditionOperator::Equals, 'estado', 'Pagada'), $change));
        self::assertFalse($this->holds($this->field(ConditionOperator::Equals, 'estado', 'Borrador'), $change));
        self::assertTrue($this->holds($this->field(ConditionOperator::NotEquals, 'estado', 'Borrador'), $change));
        self::assertFalse($this->holds($this->field(ConditionOperator::NotEquals, 'estado', 'Pagada'), $change));
    }

    public function test_equals_compares_a_decimal_from_the_database_with_a_number_in_the_rule(): void
    {
        $change = $this->created('Venta', 'v1', ['total' => '1000.00', 'aprobada' => 1]);

        self::assertTrue($this->holds($this->field(ConditionOperator::Equals, 'total', 1000), $change));
        self::assertTrue($this->holds($this->field(ConditionOperator::Equals, 'aprobada', true), $change));
    }

    public function test_empty_and_not_empty(): void
    {
        $change = $this->created('Venta', 'v1', ['nota' => '', 'estado' => 'x']);

        self::assertTrue($this->holds($this->field(ConditionOperator::Empty, 'nota'), $change));
        self::assertTrue($this->holds($this->field(ConditionOperator::Empty, 'noExiste'), $change), 'a field the record does not carry is empty');
        self::assertFalse($this->holds($this->field(ConditionOperator::Empty, 'estado'), $change));
        self::assertTrue($this->holds($this->field(ConditionOperator::NotEmpty, 'estado'), $change));
    }

    public function test_changed_on_an_update_compares_before_and_after(): void
    {
        $changed = $this->updated('Venta', 'v1', ['estado' => 'Borrador'], ['estado' => 'Pagada']);
        $same = $this->updated('Venta', 'v1', ['estado' => 'Pagada', 'nota' => 'a'], ['estado' => 'Pagada', 'nota' => 'b']);

        self::assertTrue($this->holds($this->field(ConditionOperator::Changed, 'estado'), $changed));
        self::assertFalse($this->holds($this->field(ConditionOperator::Changed, 'estado'), $same), 'editing a note must not look like a state change');
        self::assertTrue($this->holds($this->field(ConditionOperator::NotChanged, 'estado'), $same));
        self::assertTrue($this->holds($this->field(ConditionOperator::Changed, 'nota'), $same));
    }

    public function test_on_a_creation_a_field_that_arrives_with_a_value_has_changed(): void
    {
        $withValue = $this->created('Venta', 'v1', ['estado' => 'Pagada']);
        $without = $this->created('Venta', 'v1', ['estado' => null]);

        self::assertTrue($this->holds($this->field(ConditionOperator::Changed, 'estado'), $withValue));
        self::assertFalse($this->holds($this->field(ConditionOperator::Changed, 'estado'), $without));
    }

    public function test_on_a_deletion_nothing_has_changed_and_was_reads_the_deleted_record(): void
    {
        $change = $this->deleted('Venta', 'v1', ['estado' => 'Pagada']);

        self::assertFalse($this->holds($this->field(ConditionOperator::Changed, 'estado'), $change));
        self::assertTrue($this->holds($this->field(ConditionOperator::Was, 'estado', 'Pagada'), $change));
        self::assertTrue($this->holds($this->field(ConditionOperator::Equals, 'estado', 'Pagada'), $change));
    }

    public function test_was_and_was_not_look_at_the_record_before_the_save(): void
    {
        $change = $this->updated('Venta', 'v1', ['estado' => 'Pagada'], ['estado' => 'Anulada']);

        self::assertTrue($this->holds($this->field(ConditionOperator::Was, 'estado', 'Pagada'), $change));
        self::assertFalse($this->holds($this->field(ConditionOperator::Was, 'estado', 'Anulada'), $change));
        self::assertTrue($this->holds($this->field(ConditionOperator::WasNot, 'estado', 'Borrador'), $change));
        self::assertFalse($this->holds($this->field(ConditionOperator::WasNot, 'estado', 'Pagada'), $change));
    }

    public function test_on_a_creation_the_field_was_nothing(): void
    {
        $change = $this->created('Venta', 'v1', ['estado' => 'Pagada']);

        self::assertFalse($this->holds($this->field(ConditionOperator::Was, 'estado', 'Pagada'), $change));
        self::assertTrue($this->holds($this->field(ConditionOperator::WasNot, 'estado', 'Pagada'), $change));
    }

    public function test_a_formula_condition_can_use_the_fields_previous_and_target(): void
    {
        $change = $this->updated('Venta', 'v1', ['estado' => 'Borrador', 'total' => 10], ['estado' => 'Pagada', 'total' => 2000]);

        $becamePaidAndBig = new RuleCondition(ConditionOperator::Formula, expression: "total > 1000 && previous('estado') != 'Pagada' && target('estado') == 'Pagada'");
        $alreadyPaid = new RuleCondition(ConditionOperator::Formula, expression: "previous('estado') == 'Pagada'");

        self::assertTrue($this->holds($becamePaidAndBig, $change));
        self::assertFalse($this->holds($alreadyPaid, $change));
    }

    public function test_every_condition_must_hold(): void
    {
        $change = $this->updated('Venta', 'v1', ['estado' => 'Borrador'], ['estado' => 'Pagada', 'aprobada' => true]);
        $meta = $this->metas->get('Venta');

        $paid = $this->field(ConditionOperator::Equals, 'estado', 'Pagada');
        $approved = $this->field(ConditionOperator::Equals, 'aprobada', true);
        $wasPaid = $this->field(ConditionOperator::Was, 'estado', 'Pagada');

        self::assertTrue($this->conditions->matches([$paid, $approved], $meta, $change));
        self::assertFalse($this->conditions->matches([$paid, $approved, $wasPaid], $meta, $change));
    }

    public function test_a_broken_formula_condition_is_an_error_not_false(): void
    {
        $this->expectException(FormulaException::class);

        $this->holds(new RuleCondition(ConditionOperator::Formula, expression: 'total +'), $this->created('Venta', 'v1', ['total' => 1]));
    }
}
