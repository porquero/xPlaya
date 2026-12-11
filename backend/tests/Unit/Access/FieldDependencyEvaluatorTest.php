<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\FieldDependencyEvaluator;
use Xplaya\Core\Access\Meta\DependencyEffect;
use Xplaya\Core\Access\Meta\DependencyOperator;
use Xplaya\Core\Access\Meta\FieldDependency;

/**
 * PHP puro: el evaluador no toca base de datos ni Symfony.
 */
final class FieldDependencyEvaluatorTest extends TestCase
{
    public function test_without_rules_nothing_is_hidden_or_required(): void
    {
        $state = (new FieldDependencyEvaluator())->evaluate([], ['status' => 'x']);

        self::assertSame([], $state->hiddenNames());
        self::assertFalse($state->isRequired('anything'));
    }

    public function test_visible_rule_hides_the_field_until_the_condition_holds(): void
    {
        $rules = [$this->rule('reason', DependencyEffect::Visible, 'status', DependencyOperator::Equals, ['rejected'])];

        self::assertTrue($this->state($rules, ['status' => 'open'])->isHidden('reason'));
        self::assertTrue($this->state($rules, ['status' => null])->isHidden('reason'));
        self::assertTrue($this->state($rules, [])->isHidden('reason'));
        self::assertFalse($this->state($rules, ['status' => 'rejected'])->isHidden('reason'));
    }

    public function test_hidden_rule_hides_the_field_while_the_condition_holds_and_wins_over_visible(): void
    {
        $hide = $this->rule('reason', DependencyEffect::Hidden, 'status', DependencyOperator::Equals, ['closed']);

        self::assertTrue($this->state([$hide], ['status' => 'closed'])->isHidden('reason'));
        self::assertFalse($this->state([$hide], ['status' => 'open'])->isHidden('reason'));
        self::assertFalse($this->state([$hide], [])->isHidden('reason'));

        $show = $this->rule('reason', DependencyEffect::Visible, 'kind', DependencyOperator::Equals, ['a']);
        self::assertFalse($this->state([$show, $hide], ['kind' => 'a', 'status' => 'open'])->isHidden('reason'));
        self::assertTrue($this->state([$show, $hide], ['kind' => 'a', 'status' => 'closed'])->isHidden('reason'));
        self::assertTrue($this->state([$show, $hide], ['kind' => 'b', 'status' => 'open'])->isHidden('reason'));
    }

    public function test_in_and_not_in(): void
    {
        $in = [$this->rule('a', DependencyEffect::Visible, 'kind', DependencyOperator::In, ['x', 'y'])];
        self::assertFalse($this->state($in, ['kind' => 'y'])->isHidden('a'));
        self::assertTrue($this->state($in, ['kind' => 'z'])->isHidden('a'));

        $notIn = [$this->rule('a', DependencyEffect::Visible, 'kind', DependencyOperator::NotIn, ['x', 'y'])];
        self::assertTrue($this->state($notIn, ['kind' => 'x'])->isHidden('a'));
        self::assertFalse($this->state($notIn, ['kind' => 'z'])->isHidden('a'));
        self::assertFalse($this->state($notIn, ['kind' => null])->isHidden('a'), 'un valor vacío no está en la lista');
    }

    public function test_empty_and_not_empty(): void
    {
        $filled = [$this->rule('a', DependencyEffect::Visible, 'note', DependencyOperator::NotEmpty)];
        self::assertTrue($this->state($filled, ['note' => ''])->isHidden('a'));
        self::assertTrue($this->state($filled, ['note' => null])->isHidden('a'));
        self::assertFalse($this->state($filled, ['note' => 'hola'])->isHidden('a'));
        self::assertFalse($this->state($filled, ['note' => 0])->isHidden('a'), '0 es un valor');

        $blank = [$this->rule('a', DependencyEffect::Visible, 'note', DependencyOperator::Empty)];
        self::assertFalse($this->state($blank, ['note' => null])->isHidden('a'));
        self::assertTrue($this->state($blank, ['note' => 'x'])->isHidden('a'));
    }

    public function test_boolean_controller_accepts_the_usual_spellings(): void
    {
        $rules = [$this->rule('a', DependencyEffect::Visible, 'flag', DependencyOperator::Equals, ['1'])];

        foreach ([true, 1, '1'] as $yes) {
            self::assertFalse($this->state($rules, ['flag' => $yes])->isHidden('a'));
        }
        foreach ([false, 0, '0', null] as $no) {
            self::assertTrue($this->state($rules, ['flag' => $no])->isHidden('a'));
        }
    }

    public function test_a_number_compares_with_its_text_form(): void
    {
        $rules = [$this->rule('a', DependencyEffect::Visible, 'level', DependencyOperator::Equals, ['2'])];

        self::assertFalse($this->state($rules, ['level' => 2])->isHidden('a'));
        self::assertFalse($this->state($rules, ['level' => '2.00'])->isHidden('a'));
    }

    public function test_required_rule_marks_the_field_only_while_the_condition_holds(): void
    {
        $rules = [$this->rule('reason', DependencyEffect::Required, 'status', DependencyOperator::Equals, ['rejected'])];

        self::assertTrue($this->state($rules, ['status' => 'rejected'])->isRequired('reason'));
        self::assertFalse($this->state($rules, ['status' => 'open'])->isRequired('reason'));
    }

    public function test_several_rules_on_the_same_field_and_effect_combine_with_or(): void
    {
        $rules = [
            $this->rule('a', DependencyEffect::Visible, 'x', DependencyOperator::Equals, ['1']),
            $this->rule('a', DependencyEffect::Visible, 'y', DependencyOperator::Equals, ['1']),
        ];

        self::assertTrue($this->state($rules, ['x' => '0', 'y' => '0'])->isHidden('a'));
        self::assertFalse($this->state($rules, ['x' => '1', 'y' => '0'])->isHidden('a'));
        self::assertFalse($this->state($rules, ['x' => '0', 'y' => '1'])->isHidden('a'));
    }

    public function test_visible_and_required_are_independent_effects_on_the_same_field(): void
    {
        $rules = [
            $this->rule('a', DependencyEffect::Visible, 'x', DependencyOperator::NotEmpty),
            $this->rule('a', DependencyEffect::Required, 'y', DependencyOperator::Equals, ['1']),
        ];

        $state = $this->state($rules, ['x' => 'si', 'y' => '1']);
        self::assertFalse($state->isHidden('a'));
        self::assertTrue($state->isRequired('a'));

        $state = $this->state($rules, ['x' => 'si', 'y' => '0']);
        self::assertFalse($state->isRequired('a'));
    }

    public function test_read_only_rule_marks_the_field_only_while_the_condition_holds(): void
    {
        $rules = [$this->rule('total', DependencyEffect::ReadOnly, 'status', DependencyOperator::Equals, ['closed'])];

        self::assertTrue($this->state($rules, ['status' => 'closed'])->isReadOnly('total'));
        self::assertFalse($this->state($rules, ['status' => 'open'])->isReadOnly('total'));
        self::assertFalse($this->state($rules, ['status' => 'closed'])->isHidden('total'));
    }

    public function test_a_hidden_field_is_neither_required_nor_read_only(): void
    {
        $rules = [
            $this->rule('a', DependencyEffect::Visible, 'x', DependencyOperator::Equals, ['1']),
            $this->rule('a', DependencyEffect::ReadOnly, 'y', DependencyOperator::Equals, ['1']),
        ];

        $state = $this->state($rules, ['x' => '0', 'y' => '1']);
        self::assertTrue($state->isHidden('a'));
        self::assertFalse($state->isReadOnly('a'));
    }

    public function test_a_hidden_field_is_never_required(): void
    {
        $rules = [
            $this->rule('a', DependencyEffect::Visible, 'x', DependencyOperator::Equals, ['1']),
            $this->rule('a', DependencyEffect::Required, 'y', DependencyOperator::Equals, ['1']),
        ];

        $state = $this->state($rules, ['x' => '0', 'y' => '1']);
        self::assertTrue($state->isHidden('a'));
        self::assertFalse($state->isRequired('a'));
    }

    public function test_a_hidden_controller_counts_as_empty_for_its_dependents(): void
    {
        // b se muestra solo si a = "si"; c se muestra solo si b tiene valor.
        $rules = [
            $this->rule('b', DependencyEffect::Visible, 'a', DependencyOperator::Equals, ['si']),
            $this->rule('c', DependencyEffect::Visible, 'b', DependencyOperator::NotEmpty),
        ];

        // b guarda un valor viejo, pero queda oculto: c también debe ocultarse.
        $state = $this->state($rules, ['a' => 'no', 'b' => 'viejo']);
        self::assertTrue($state->isHidden('b'));
        self::assertTrue($state->isHidden('c'));

        $state = $this->state($rules, ['a' => 'si', 'b' => 'valor']);
        self::assertFalse($state->isHidden('b'));
        self::assertFalse($state->isHidden('c'));
    }

    public function test_a_cycle_does_not_loop_forever(): void
    {
        $rules = [
            $this->rule('a', DependencyEffect::Visible, 'b', DependencyOperator::NotEmpty),
            $this->rule('b', DependencyEffect::Visible, 'a', DependencyOperator::NotEmpty),
        ];

        $state = $this->state($rules, ['a' => 'x', 'b' => 'y']);

        // Solo importa que termina; el guardado de reglas ya rechaza un ciclo.
        self::assertIsArray($state->hiddenNames());
    }

    public function test_stored_array_round_trip(): void
    {
        $rule = $this->rule('a', DependencyEffect::Required, 'b', DependencyOperator::In, ['x', 'y']);

        self::assertEquals($rule, FieldDependency::fromStoredArray($rule->toStoredArray()));
    }

    /**
     * @param array<int, FieldDependency> $rules
     * @param array<string, mixed> $record
     */
    private function state(array $rules, array $record): \Xplaya\Core\Access\DependencyState
    {
        return (new FieldDependencyEvaluator())->evaluate($rules, $record);
    }

    /** @param array<int, string> $values */
    private function rule(string $target, DependencyEffect $effect, string $controller, DependencyOperator $operator, array $values = []): FieldDependency
    {
        return new FieldDependency($target, $effect, $controller, $operator, $values);
    }
}
