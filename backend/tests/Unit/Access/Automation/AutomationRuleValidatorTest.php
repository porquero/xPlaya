<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Automation;

use PHPUnit\Framework\Attributes\DataProvider;
use Xplaya\Core\Access\Automation\AutomationMode;
use Xplaya\Core\Access\Automation\AutomationRuleParser;
use Xplaya\Core\Access\Automation\AutomationRuleValidator;
use Xplaya\Core\Access\Automation\InvalidAutomationRuleException;
use Xplaya\Tests\Unit\Access\Automation\Support\AutomationTestCase;

/**
 * The schema half of validating a rule: what AutomationRuleParser cannot know
 * because it does not see the entities.
 */
final class AutomationRuleValidatorTest extends AutomationTestCase
{
    /**
     * @param array<int, array<string, mixed>> $conditions
     * @param array<int, array<string, mixed>> $actions
     * @return array<int, string> The issues found, empty when the rule is valid.
     */
    private function issues(array $conditions, array $actions, string $entity = 'Venta', string $event = 'afterUpdate', string $mode = 'atomic'): array
    {
        [$parsedConditions, $parsedActions] = (new AutomationRuleParser())->parseDefinition($conditions, $actions);

        try {
            (new AutomationRuleValidator($this->metas, $this->expressions))->validate($entity, $event, AutomationMode::from($mode), $parsedConditions, $parsedActions);
        } catch (InvalidAutomationRuleException $e) {
            return $e->issues;
        }

        return [];
    }

    public function test_the_two_design_examples_are_valid(): void
    {
        $paid = [
            ['type' => 'createRecord', 'entity' => 'Salida', 'as' => 'salida', 'set' => [
                ['field' => 'ventaId', 'formula' => 'id'],
                ['field' => 'estado', 'value' => 'Activa'],
            ]],
            ['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
                ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => '-cantidad'],
            ]],
        ];
        self::assertSame([], $this->issues([
            ['field' => 'estado', 'operator' => 'equals', 'value' => 'Pagada'],
            ['field' => 'estado', 'operator' => 'changed'],
            ['field' => 'aprobada', 'operator' => 'equals', 'value' => true],
        ], $paid));

        self::assertSame([], $this->issues(
            [['field' => 'estado', 'operator' => 'was', 'value' => 'Pagada']],
            [
                ['type' => 'updateRecord', 'relation' => 'salidas', 'set' => [['field' => 'estado', 'value' => 'Anulada']]],
                ['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
                    ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => 'cantidad'],
                ]],
            ],
        ));
    }

    public function test_an_entity_that_does_not_exist_is_refused(): void
    {
        $issues = $this->issues([], [['type' => 'updateRecord', 'set' => [['field' => 'nota', 'value' => 'x']]]], 'Fantasma');

        self::assertCount(1, $issues);
        self::assertStringContainsString('"Fantasma" no existe', $issues[0]);
    }

    public function test_a_condition_on_a_field_the_entity_does_not_have_is_refused(): void
    {
        $issues = $this->issues([['field' => 'inventado', 'operator' => 'changed']], [['type' => 'updateRecord', 'set' => [['field' => 'nota', 'value' => 'x']]]]);

        self::assertSame(['conditions[0].field: "inventado" no es un campo de Venta.'], $issues);
    }

    public function test_a_formula_that_does_not_parse_or_names_a_missing_field_is_refused_with_its_path(): void
    {
        $issues = $this->issues(
            [['operator' => 'formula', 'expression' => 'total +']],
            [['type' => 'updateRecord', 'set' => [['field' => 'nota', 'formula' => 'campoInexistente * 2']]]],
        );

        self::assertCount(2, $issues);
        self::assertStringStartsWith('conditions[0].expression:', $issues[0]);
        self::assertStringStartsWith('actions[0].set[0].formula:', $issues[1]);
    }

    public function test_every_problem_is_reported_together(): void
    {
        $issues = $this->issues(
            [['field' => 'inventado', 'operator' => 'changed']],
            [
                ['type' => 'createRecord', 'entity' => 'Fantasma', 'set' => []],
                ['type' => 'updateRecord', 'relation' => 'noExiste', 'set' => [['field' => 'x', 'value' => 1]]],
            ],
        );

        self::assertCount(3, $issues);
    }

    public function test_a_relation_the_scope_entity_does_not_have_is_refused(): void
    {
        $issues = $this->issues([], [['type' => 'forEachRelated', 'relation' => 'noExiste', 'actions' => [
            ['type' => 'updateRecord', 'set' => [['field' => 'nota', 'value' => 'x']]],
        ]]]);

        self::assertSame(['actions[0].relation: "noExiste" no es una relación de Venta.'], $issues);
    }

    public function test_a_link_parent_relation_needs_the_entity_it_is_expected_to_point_at(): void
    {
        $issues = $this->issues([], [['type' => 'updateRecord', 'relation' => 'padre', 'set' => [['field' => 'nota', 'value' => 'x']]]]);

        self::assertCount(1, $issues);
        self::assertStringContainsString('linkParent', $issues[0]);
        self::assertStringContainsString('entity', $issues[0]);
    }

    public function test_a_link_parent_action_is_checked_against_the_entity_it_names(): void
    {
        self::assertSame([], $this->issues([], [['type' => 'updateRecord', 'relation' => 'padre', 'entity' => 'Cliente', 'set' => [['field' => 'ultimaCompra', 'value' => 'x']]]]));

        $issues = $this->issues([], [['type' => 'updateRecord', 'relation' => 'padre', 'entity' => 'Cliente', 'set' => [['field' => 'noExiste', 'value' => 'x']]]]);
        self::assertCount(1, $issues);
        self::assertStringContainsString('"noExiste" no es un campo de Cliente', $issues[0]);
    }

    public function test_an_entity_is_only_accepted_next_to_a_link_parent_relation(): void
    {
        $issues = $this->issues([], [['type' => 'updateRecord', 'relation' => 'cliente', 'entity' => 'Cliente', 'set' => [['field' => 'ultimaCompra', 'value' => 'x']]]]);
        self::assertCount(1, $issues);
        self::assertStringContainsString('linkParent', $issues[0]);

        $issues = $this->issues([], [['type' => 'updateRecord', 'entity' => 'Cliente', 'set' => [['field' => 'nota', 'value' => 'x']]]]);
        self::assertCount(1, $issues);
    }

    public function test_a_list_value_is_refused_for_a_field_that_is_not_a_palette(): void
    {
        $issues = $this->issues([], [['type' => 'createRecord', 'entity' => 'Task', 'set' => [['field' => 'name', 'value' => ['a', 'b']]]]]);

        self::assertCount(1, $issues);
        self::assertStringContainsString('botones de acción', $issues[0]);
    }

    public function test_unique_while_empty_needs_unique_by_and_a_real_field(): void
    {
        $set = [['field' => 'name', 'value' => 'x']];

        self::assertCount(1, $this->issues([], [['type' => 'createRecord', 'entity' => 'Task', 'uniqueWhileEmpty' => ['response'], 'set' => $set]]));
        self::assertCount(1, $this->issues([], [['type' => 'createRecord', 'entity' => 'Task', 'uniqueBy' => ['name'], 'uniqueWhileEmpty' => ['noExiste'], 'set' => $set]]));
        self::assertSame([], $this->issues([], [['type' => 'createRecord', 'entity' => 'Task', 'uniqueBy' => ['name'], 'uniqueWhileEmpty' => ['response'], 'set' => $set]]));
    }

    public function test_unique_by_must_name_fields_the_action_fills(): void
    {
        $set = [['field' => 'estado', 'value' => 'a'], ['field' => 'nota', 'value' => 'b']];

        self::assertSame([], $this->issues([], [['type' => 'createRecord', 'entity' => 'Salida', 'uniqueBy' => ['estado', 'nota'], 'set' => $set]]));

        $issues = $this->issues([], [['type' => 'createRecord', 'entity' => 'Salida', 'uniqueBy' => ['ventaId'], 'set' => $set]]);
        self::assertCount(1, $issues);
        self::assertStringContainsString('uniqueBy[0]', $issues[0]);
    }

    public function test_fields_are_looked_up_in_the_entity_the_action_reaches_not_in_the_triggering_one(): void
    {
        // "stock" is a field of Producto, reached through VentaLinea.producto - not of Venta.
        self::assertSame([], $this->issues([], [['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
            ['type' => 'updateRecord', 'relation' => 'producto', 'set' => [['field' => 'stock', 'value' => 0]]],
        ]]]));

        $issues = $this->issues([], [['type' => 'updateRecord', 'set' => [['field' => 'stock', 'value' => 0]]]]);
        self::assertSame(['actions[0].set[0].field: "stock" no es un campo de Venta.'], $issues);
    }

    public function test_formulas_are_read_against_the_scope_entity(): void
    {
        // Inside the loop the scope is VentaLinea: "cantidad" exists there, "total" does not.
        self::assertSame([], $this->issues([], [['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
            ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => '-cantidad'],
        ]]]));

        $issues = $this->issues([], [['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
            ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => '-total'],
        ]]]);
        self::assertCount(1, $issues);
        self::assertStringStartsWith('actions[0].actions[0].by:', $issues[0]);
    }

    public function test_only_a_numeric_field_can_be_adjusted(): void
    {
        $issues = $this->issues([], [['type' => 'adjustField', 'relation' => 'cliente', 'field' => 'name', 'by' => '1']]);

        self::assertCount(1, $issues);
        self::assertStringContainsString('no es numérico', $issues[0]);
    }

    public function test_a_field_that_does_not_exist_cannot_be_adjusted_or_written(): void
    {
        self::assertCount(1, $this->issues([], [['type' => 'adjustField', 'field' => 'inventado', 'by' => '1']]));
        self::assertCount(1, $this->issues([], [['type' => 'createRecord', 'entity' => 'Salida', 'set' => [['field' => 'inventado', 'value' => 1]]]]));
    }

    public function test_the_id_of_a_record_cannot_be_written_from_a_rule(): void
    {
        $issues = $this->issues([], [['type' => 'createRecord', 'entity' => 'Salida', 'set' => [['field' => 'id', 'value' => 'x']]]]);

        self::assertCount(1, $issues);
        self::assertStringContainsString('no se puede modificar desde una regla', $issues[0]);
    }

    public function test_an_action_cell_must_name_an_existing_column_and_a_hex_color(): void
    {
        $this->metas->addMeta(new \Xplaya\Core\Access\Meta\EntityMeta(
            name: 'Pedido', table: 'pedido', supportsOwnScope: false, supportsTeamScope: false,
            fields: [
                new \Xplaya\Core\Access\Meta\FieldDefinition('id', 'id', \Xplaya\Core\Access\Meta\FieldType::Id, \Xplaya\Core\Access\Meta\FieldVisibility::System, nullable: false),
                new \Xplaya\Core\Access\Meta\FieldDefinition('actions', 'actions', \Xplaya\Core\Access\Meta\FieldType::Matrix, matrixColumns: [...\Xplaya\Core\Access\Meta\MatrixColumn::actionBase(), new \Xplaya\Core\Access\Meta\MatrixColumn('color', 'Color')], matrixActions: true),
            ],
            relations: [],
            layout: new \Xplaya\Core\Access\Meta\Layout(listFields: ['id'], detailFields: ['id']),
        ));
        $set = static fn (string $field, mixed $value): array => [['type' => 'updateRecord', 'set' => [['field' => $field, 'value' => $value]]]];

        self::assertSame([], $this->issues([], $set('actions.approve.color', '#2fb344'), 'Pedido'));

        $missing = $this->issues([], $set('actions.approve.note', 'x'), 'Pedido');
        self::assertCount(1, $missing);
        self::assertStringContainsString('Agrégala desde Editar campo', $missing[0]);

        $word = $this->issues([], $set('actions.approve.color', 'green'), 'Pedido');
        self::assertCount(1, $word);
        self::assertStringContainsString('color hexadecimal', $word[0]);

        $base = $this->issues([], $set('actions.approve.selected', true), 'Pedido');
        self::assertStringContainsString('no se puede modificar desde una regla', $base[0]);
    }

    public function test_two_actions_cannot_share_a_created_name(): void
    {
        $issues = $this->issues([], [
            ['type' => 'createRecord', 'entity' => 'Salida', 'as' => 'x', 'set' => []],
            ['type' => 'createRecord', 'entity' => 'Salida', 'as' => 'x', 'set' => []],
        ]);

        self::assertSame(['actions[1].as: el nombre "x" ya lo usa otra acción.'], $issues);
    }

    /** @return array<string, array{0: string, 1: string, 2: bool}> */
    public static function eventAndModeProvider(): array
    {
        return [
            'eventual deletion that updates' => ['afterDelete', 'eventual', false],
            'atomic deletion that updates' => ['afterDelete', 'atomic', true],
            'eventual update that updates' => ['afterUpdate', 'eventual', true],
        ];
    }

    #[DataProvider('eventAndModeProvider')]
    public function test_an_eventual_rule_of_a_deletion_can_only_create_records(string $event, string $mode, bool $valid): void
    {
        $issues = $this->issues([], [['type' => 'updateRecord', 'relation' => 'cliente', 'set' => [['field' => 'ultimaCompra', 'value' => 'x']]]], 'Venta', $event, $mode);

        self::assertSame($valid, $issues === []);
        if (!$valid) {
            self::assertStringContainsString('modo atómico', $issues[0]);
        }
    }

    public function test_an_eventual_rule_of_a_deletion_that_only_creates_is_valid(): void
    {
        self::assertSame([], $this->issues([], [['type' => 'createRecord', 'entity' => 'Salida', 'set' => []]], 'Venta', 'afterDelete', 'eventual'));
    }

    public function test_add_comment_is_valid_on_the_scope_and_on_a_related_entity(): void
    {
        self::assertSame([], $this->issues([], [
            ['type' => 'addComment', 'text' => 'Venta revisada.'],
            ['type' => 'addComment', 'relation' => 'cliente', 'formula' => "'Total: ' ~ total"],
        ]));
    }

    public function test_add_comment_refuses_an_unknown_relation_a_bad_formula_and_an_entity_without_history(): void
    {
        self::assertNotSame([], $this->issues([], [['type' => 'addComment', 'relation' => 'nadie', 'text' => 'x']]));
        self::assertNotSame([], $this->issues([], [['type' => 'addComment', 'formula' => 'campoQueNoExiste + 1']]));

        $base = $this->metas->get('Cliente');
        $this->metas->addMeta(new \Xplaya\Core\Access\Meta\EntityMeta(
            name: 'Cliente',
            table: 'cliente',
            supportsOwnScope: false,
            supportsTeamScope: false,
            fields: $base->fields,
            relations: $base->relations,
            layout: $base->layout,
            recordsHistory: false,
        ));

        $issues = $this->issues([], [['type' => 'addComment', 'relation' => 'cliente', 'text' => 'x']]);
        self::assertNotSame([], $issues);
        self::assertStringContainsString('no lleva historial', implode(' ', $issues));
    }

    public function test_a_for_each_filter_is_read_against_the_related_entity(): void
    {
        $inner = [['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => 'cantidad']];

        self::assertSame([], $this->issues([], [['type' => 'forEachRelated', 'relation' => 'lineas', 'where' => 'cantidad > 0', 'actions' => $inner]]));
        self::assertNotSame([], $this->issues([], [['type' => 'forEachRelated', 'relation' => 'lineas', 'where' => 'inventado > 0', 'actions' => $inner]]));
    }

    public function test_a_total_to_the_parent_is_valid_when_both_fields_are_numeric(): void
    {
        $action = ['type' => 'sumToParent', 'relation' => 'venta', 'source' => 'cantidad', 'field' => 'total'];

        self::assertSame([], $this->issues([], [$action], 'VentaLinea', 'afterCreateOrUpdate'));
        self::assertSame([], $this->issues([], [['type' => 'sumToParent', 'relation' => 'venta', 'field' => 'total', 'function' => 'count']], 'VentaLinea', 'afterDelete'));
    }

    public function test_a_total_to_the_parent_refuses_a_wrong_relation_source_or_target(): void
    {
        $base = ['type' => 'sumToParent', 'relation' => 'venta', 'source' => 'cantidad', 'field' => 'total'];

        self::assertStringContainsString('no es una relación', $this->issues([], [['relation' => 'nada'] + $base], 'VentaLinea')[0]);
        self::assertStringContainsString('no es numérico', $this->issues([], [['field' => 'estado'] + $base], 'VentaLinea')[0]);
        self::assertStringContainsString('no es un campo', $this->issues([], [['source' => 'inventado'] + $base], 'VentaLinea')[0]);
        self::assertStringContainsString('no apunta a un registro padre', $this->issues([], [['relation' => 'padre'] + $base], 'Venta')[0]);
    }
}
