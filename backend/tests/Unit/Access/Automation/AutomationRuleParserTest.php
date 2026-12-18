<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Automation;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Automation\ActionType;
use Xplaya\Core\Access\Automation\AutomationMode;
use Xplaya\Core\Access\Automation\AutomationRuleParser;
use Xplaya\Core\Access\Automation\ConditionOperator;
use Xplaya\Core\Access\Automation\InvalidAutomationRuleException;

final class AutomationRuleParserTest extends TestCase
{
    private AutomationRuleParser $parser;

    protected function setUp(): void
    {
        $this->parser = new AutomationRuleParser();
    }

    /** @return array<string, mixed> */
    private function row(array $overrides = []): array
    {
        return $overrides + [
            'id' => 'r1',
            'name' => 'Venta pagada',
            'entityName' => 'Venta',
            'event' => 'afterCreateOrUpdate',
            'executionMode' => 'atomic',
            'conditions' => [],
            'actions' => [['type' => 'updateRecord', 'set' => [['field' => 'nota', 'value' => 'x']]]],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<int, string>
     */
    private function issuesOf(array $row): array
    {
        try {
            $this->parser->parseRule($row);
        } catch (InvalidAutomationRuleException $e) {
            return $e->issues;
        }

        self::fail('the rule should have been rejected');
    }

    private function assertIssue(string $needle, array $issues): void
    {
        foreach ($issues as $issue) {
            if (str_contains($issue, $needle)) {
                $this->addToAssertionCount(1);

                return;
            }
        }

        self::fail("no issue mentions \"{$needle}\"; got: " . implode(' | ', $issues));
    }

    // ------------------------------------------------------------------
    // A valid rule
    // ------------------------------------------------------------------

    public function test_a_complete_valid_rule_parses_into_typed_objects(): void
    {
        $rule = $this->parser->parseRule($this->row([
            'conditions' => [
                ['field' => 'estado', 'operator' => 'equals', 'value' => 'Pagada'],
                ['field' => 'estado', 'operator' => 'changed'],
                ['field' => 'estado', 'operator' => 'was', 'value' => 'Borrador'],
                ['field' => 'nota', 'operator' => 'empty'],
                ['operator' => 'formula', 'expression' => "total > 1000 && previous('estado') != 'Pagada'"],
            ],
            'actions' => [
                ['type' => 'createRecord', 'entity' => 'Salida', 'as' => 'salida', 'set' => [
                    ['field' => 'ventaId', 'formula' => 'id'],
                    ['field' => 'estado', 'value' => 'Activa'],
                ]],
                ['type' => 'updateRecord', 'relation' => 'cliente', 'ifMissing' => 'skip', 'set' => [['field' => 'ultimaCompra', 'formula' => 'nota']]],
                ['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
                    ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => '-cantidad'],
                ]],
            ],
        ]));

        self::assertSame('r1', $rule->id);
        self::assertSame('Venta pagada', $rule->name);
        self::assertSame('Venta', $rule->entityName);
        self::assertSame('afterCreateOrUpdate', $rule->event);
        self::assertSame(AutomationMode::Atomic, $rule->mode);

        self::assertCount(5, $rule->conditions);
        self::assertSame(ConditionOperator::Equals, $rule->conditions[0]->operator);
        self::assertSame('estado', $rule->conditions[0]->field);
        self::assertSame('Pagada', $rule->conditions[0]->value);
        self::assertSame(ConditionOperator::Changed, $rule->conditions[1]->operator);
        self::assertSame(ConditionOperator::Formula, $rule->conditions[4]->operator);
        self::assertNull($rule->conditions[4]->field);
        self::assertStringContainsString("previous('estado')", (string) $rule->conditions[4]->expression);

        self::assertCount(3, $rule->actions);
        $create = $rule->actions[0];
        self::assertSame(ActionType::CreateRecord, $create->type);
        self::assertSame('Salida', $create->entity);
        self::assertSame('salida', $create->alias);
        self::assertTrue($create->assignments[0]->isFormula);
        self::assertSame('id', $create->assignments[0]->value);
        self::assertFalse($create->assignments[1]->isFormula);
        self::assertSame('Activa', $create->assignments[1]->value);

        $update = $rule->actions[1];
        self::assertSame('cliente', $update->relation);
        self::assertTrue($update->skipIfMissing);

        $forEach = $rule->actions[2];
        self::assertSame(ActionType::ForEachRelated, $forEach->type);
        self::assertFalse($forEach->skipIfMissing, 'the default is to fail when a to-one relation is empty');
        self::assertSame(ActionType::AdjustField, $forEach->actions[0]->type);
        self::assertSame('stock', $forEach->actions[0]->field);
        self::assertSame('-cantidad', $forEach->actions[0]->by);
    }

    public function test_a_literal_value_may_be_null_false_or_zero(): void
    {
        $rule = $this->parser->parseRule($this->row(['actions' => [
            ['type' => 'updateRecord', 'set' => [
                ['field' => 'a', 'value' => null],
                ['field' => 'b', 'value' => false],
                ['field' => 'c', 'value' => 0],
            ]],
        ]]));

        $values = array_map(static fn ($a): mixed => $a->value, $rule->actions[0]->assignments);
        self::assertSame([null, false, 0], $values);
    }

    public function test_reject_needs_a_message_and_parses_into_the_action(): void
    {
        $rule = $this->parser->parseRule($this->row(['actions' => [['type' => 'reject', 'message' => ' El pedido aún no tiene total. ']]]));

        self::assertSame(ActionType::Reject, $rule->actions[0]->type);
        self::assertSame('El pedido aún no tiene total.', $rule->actions[0]->message);

        $this->assertIssue('message', $this->issuesOf($this->row(['actions' => [['type' => 'reject']]])));
    }

    public function test_by_accepts_a_bare_number(): void
    {
        $rule = $this->parser->parseRule($this->row(['actions' => [
            ['type' => 'adjustField', 'field' => 'stock', 'by' => 5],
            ['type' => 'adjustField', 'field' => 'stock', 'by' => -2.5],
        ]]));

        self::assertSame('5', $rule->actions[0]->by);
        self::assertSame('-2.5', $rule->actions[1]->by);
    }

    public function test_a_total_to_the_parent_parses_and_defaults_to_a_sum(): void
    {
        $rule = $this->parser->parseRule($this->row(['actions' => [
            ['type' => 'sumToParent', 'relation' => 'orden', 'source' => 'total', 'field' => 'subTotal'],
            ['type' => 'sumToParent', 'relation' => 'orden', 'field' => 'lineas', 'function' => 'count'],
        ]]));

        self::assertSame(ActionType::SumToParent, $rule->actions[0]->type);
        self::assertSame(['orden', 'total', 'subTotal', 'sum'], [$rule->actions[0]->relation, $rule->actions[0]->source, $rule->actions[0]->field, $rule->actions[0]->aggregate]);
        self::assertSame('count', $rule->actions[1]->aggregate);
    }

    public function test_a_total_to_the_parent_needs_its_source_unless_it_counts(): void
    {
        $this->assertIssue('actions[0].source', $this->issuesOf($this->row(['actions' => [['type' => 'sumToParent', 'relation' => 'orden', 'field' => 'subTotal']]])));
        $this->assertIssue('actions[0].function', $this->issuesOf($this->row(['actions' => [['type' => 'sumToParent', 'relation' => 'orden', 'source' => 'total', 'field' => 'x', 'function' => 'max']]])));
    }

    public function test_for_each_related_can_filter_its_records_with_a_formula(): void
    {
        $rule = $this->parser->parseRule($this->row(['actions' => [['type' => 'forEachRelated', 'relation' => 'lineas', 'where' => ' cantidad > 0 ', 'actions' => [['type' => 'adjustField', 'field' => 's', 'by' => '1']]]]]));
        self::assertSame('cantidad > 0', $rule->actions[0]->where);

        $this->assertIssue('actions[0].where', $this->issuesOf($this->row(['actions' => [['type' => 'forEachRelated', 'relation' => 'lineas', 'where' => '', 'actions' => [['type' => 'adjustField', 'field' => 's', 'by' => '1']]]]])));
    }

    public function test_parse_definition_returns_the_two_lists(): void
    {
        [$conditions, $actions] = $this->parser->parseDefinition(
            [['field' => 'a', 'operator' => 'notEmpty']],
            [['type' => 'adjustField', 'field' => 'stock', 'by' => '1']],
        );

        self::assertCount(1, $conditions);
        self::assertCount(1, $actions);
    }

    // ------------------------------------------------------------------
    // A rule that is not valid: every problem is reported, with where it is
    // ------------------------------------------------------------------

    public function test_every_problem_is_reported_at_once_with_its_location(): void
    {
        $issues = $this->issuesOf($this->row([
            'event' => 'whenever',
            'executionMode' => 'sometime',
            'conditions' => [['field' => 'estado', 'operator' => 'bigger']],
            'actions' => [['type' => 'teleport']],
        ]));

        $this->assertIssue('event: "whenever"', $issues);
        $this->assertIssue('executionMode: "sometime"', $issues);
        $this->assertIssue('conditions[0].operator: "bigger"', $issues);
        $this->assertIssue('actions[0].type: "teleport"', $issues);
    }

    public function test_the_exception_message_carries_the_issues(): void
    {
        try {
            $this->parser->parseRule($this->row(['actions' => []]));
            self::fail('expected an exception');
        } catch (InvalidAutomationRuleException $e) {
            self::assertStringContainsString('actions: debe ser una lista con al menos una acción', $e->getMessage());
        }
    }

    public function test_conditions_must_be_a_list_and_each_one_an_object(): void
    {
        $this->assertIssue('conditions: debe ser una lista', $this->issuesOf($this->row(['conditions' => ['a' => 1]])));
        $this->assertIssue('conditions[0]: debe ser un objeto', $this->issuesOf($this->row(['conditions' => ['equals']])));
    }

    public function test_a_condition_needs_exactly_what_its_operator_needs(): void
    {
        $this->assertIssue('conditions[0].field', $this->issuesOf($this->row(['conditions' => [['operator' => 'empty']]])));
        $this->assertIssue('conditions[0].value: falta el valor', $this->issuesOf($this->row(['conditions' => [['field' => 'a', 'operator' => 'equals']]])));
        $this->assertIssue('no lleva "value"', $this->issuesOf($this->row(['conditions' => [['field' => 'a', 'operator' => 'empty', 'value' => 1]]])));
        $this->assertIssue('conditions[0].expression', $this->issuesOf($this->row(['conditions' => [['operator' => 'formula']]])));
        $this->assertIssue('no lleva "field"', $this->issuesOf($this->row(['conditions' => [['operator' => 'formula', 'field' => 'a', 'expression' => 'true']]])));
        $this->assertIssue('no lleva "expression"', $this->issuesOf($this->row(['conditions' => [['field' => 'a', 'operator' => 'empty', 'expression' => 'true']]])));
        $this->assertIssue('debe ser un texto, un número', $this->issuesOf($this->row(['conditions' => [['field' => 'a', 'operator' => 'equals', 'value' => ['x']]]])));
    }

    public function test_an_unknown_key_is_an_error_not_silently_ignored(): void
    {
        $issues = $this->issuesOf($this->row(['conditions' => [['field' => 'a', 'operator' => 'empty', 'valeu' => 1]]]));
        $this->assertIssue('la clave "valeu" no existe aquí', $issues);

        $issues = $this->issuesOf($this->row(['actions' => [['type' => 'adjustField', 'field' => 'stock', 'by' => '1', 'amount' => 3]]]));
        $this->assertIssue('la clave "amount" no existe aquí', $issues);
    }

    public function test_actions_must_be_a_non_empty_list(): void
    {
        $this->assertIssue('actions: debe ser una lista con al menos una acción', $this->issuesOf($this->row(['actions' => []])));
        $this->assertIssue('actions: debe ser una lista con al menos una acción', $this->issuesOf($this->row(['actions' => ['x' => ['type' => 'updateRecord']]])));
    }

    public function test_each_action_type_requires_its_own_parts(): void
    {
        $this->assertIssue('actions[0].entity', $this->issuesOf($this->row(['actions' => [['type' => 'createRecord', 'set' => []]]])));
        $this->assertIssue('actions[0].set: debe ser una lista', $this->issuesOf($this->row(['actions' => [['type' => 'createRecord', 'entity' => 'Salida']]])));
        $this->assertIssue('actions[0].set: debe llevar al menos una asignación', $this->issuesOf($this->row(['actions' => [['type' => 'updateRecord', 'set' => []]]])));
        $this->assertIssue('actions[0].field', $this->issuesOf($this->row(['actions' => [['type' => 'adjustField', 'by' => '1']]])));
        $this->assertIssue('actions[0].by', $this->issuesOf($this->row(['actions' => [['type' => 'adjustField', 'field' => 'stock']]])));
        $this->assertIssue('actions[0].relation', $this->issuesOf($this->row(['actions' => [['type' => 'forEachRelated', 'actions' => [['type' => 'adjustField', 'field' => 's', 'by' => '1']]]]])));
        $this->assertIssue('actions[0].actions: debe ser una lista con al menos una acción', $this->issuesOf($this->row(['actions' => [['type' => 'forEachRelated', 'relation' => 'lineas']]])));
    }

    public function test_an_empty_create_record_is_allowed(): void
    {
        $rule = $this->parser->parseRule($this->row(['actions' => [['type' => 'createRecord', 'entity' => 'Salida', 'set' => []]]]));

        self::assertSame([], $rule->actions[0]->assignments);
    }

    public function test_an_assignment_has_exactly_one_of_value_or_formula(): void
    {
        $both = $this->issuesOf($this->row(['actions' => [['type' => 'updateRecord', 'set' => [['field' => 'a', 'value' => 1, 'formula' => '1']]]]]));
        $this->assertIssue('exactamente uno de "value" o "formula"', $both);

        $neither = $this->issuesOf($this->row(['actions' => [['type' => 'updateRecord', 'set' => [['field' => 'a']]]]]));
        $this->assertIssue('exactamente uno de "value" o "formula"', $neither);
    }

    public function test_the_same_field_cannot_be_assigned_twice(): void
    {
        $issues = $this->issuesOf($this->row(['actions' => [['type' => 'updateRecord', 'set' => [
            ['field' => 'nota', 'value' => 'a'],
            ['field' => 'nota', 'value' => 'b'],
        ]]]]));

        $this->assertIssue('el campo "nota" se asigna más de una vez', $issues);
    }

    public function test_the_alias_of_a_created_record_must_look_like_a_name(): void
    {
        $issues = $this->issuesOf($this->row(['actions' => [['type' => 'createRecord', 'entity' => 'Salida', 'as' => '1 bad alias', 'set' => []]]]));

        $this->assertIssue('actions[0].as', $issues);
    }

    public function test_if_missing_is_fail_or_skip(): void
    {
        $issues = $this->issuesOf($this->row(['actions' => [['type' => 'adjustField', 'field' => 's', 'by' => '1', 'ifMissing' => 'ignore']]]));

        $this->assertIssue('ifMissing: debe ser "fail" o "skip"', $issues);
    }

    public function test_for_each_related_can_be_nested_three_levels_but_not_four(): void
    {
        $leaf = ['type' => 'adjustField', 'field' => 's', 'by' => '1'];
        $nest = static fn (array $inner): array => ['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [$inner]];

        $three = $nest($nest($nest($leaf)));
        self::assertCount(1, $this->parser->parseRule($this->row(['actions' => [$three]]))->actions);

        $four = $nest($three);
        $this->assertIssue('no puede anidarse más de 3 niveles', $this->issuesOf($this->row(['actions' => [$four]])));
    }

    public function test_problems_inside_a_nested_action_report_their_full_path(): void
    {
        $issues = $this->issuesOf($this->row(['actions' => [
            ['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [['type' => 'adjustField', 'field' => 'stock']]],
        ]]));

        $this->assertIssue('actions[0].actions[0].by', $issues);
    }

    public function test_add_comment_takes_a_text_or_a_formula_but_not_both_or_neither(): void
    {
        $rule = $this->parser->parseRule($this->row(['actions' => [
            ['type' => 'addComment', 'text' => 'Listo.'],
            ['type' => 'addComment', 'relation' => 'cliente', 'formula' => "'Total: ' ~ total"],
        ]]));
        self::assertSame(ActionType::AddComment, $rule->actions[0]->type);
        self::assertFalse($rule->actions[0]->comment->isFormula);
        self::assertTrue($rule->actions[1]->comment->isFormula);

        $this->assertIssue('exactamente uno de "text" o "formula"', $this->issuesOf($this->row(['actions' => [['type' => 'addComment']]])));
        $this->assertIssue('exactamente uno de "text" o "formula"', $this->issuesOf($this->row(['actions' => [['type' => 'addComment', 'text' => 'a', 'formula' => 'b']]])));
    }

    public function test_an_add_comment_text_is_capped_and_unknown_keys_are_refused(): void
    {
        $this->assertIssue('máximo 2000 caracteres', $this->issuesOf($this->row(['actions' => [['type' => 'addComment', 'text' => str_repeat('x', 2001)]]])));
        $this->assertIssue('la clave "set" no existe', $this->issuesOf($this->row(['actions' => [['type' => 'addComment', 'text' => 'a', 'set' => []]]])));
    }
}
