<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Automation;

use Xplaya\Core\Access\Automation\AutomationMode;
use Xplaya\Core\Access\Automation\RecordChange;
use Xplaya\Core\Access\Automation\RuleRejectedException;
use Xplaya\Core\Access\Automation\RuleResult;
use Xplaya\Core\Access\Exception\AutomationRuleException;
use Xplaya\Tests\Unit\Access\Automation\Support\AutomationTestCase;

/**
 * The engine end to end over in-memory data: parse, conditions, claim, actions,
 * log - for both modes. The two sale rules below are the two examples the
 * design was built around.
 *
 * What these tests cannot show is the ROLLBACK of an atomic failure: that is
 * the transaction of whoever calls the engine, and is checked against a real
 * database once the engine is wired into DataAccess. Here an atomic failure is
 * checked for what it controls - that it escapes, and names the rule and step.
 */
final class AutomationEngineTest extends AutomationTestCase
{
    private function seedSale(): void
    {
        $this->data->rows['Producto'] = [
            'p1' => ['name' => 'Pan', 'stock' => 10],
            'p2' => ['name' => 'Leche', 'stock' => 5],
        ];
        $this->data->rows['VentaLinea'] = [
            'l1' => ['ventaId' => 'v1', 'productoId' => 'p1', 'cantidad' => 3],
            'l2' => ['ventaId' => 'v1', 'productoId' => 'p2', 'cantidad' => 5],
        ];
        $this->data->rows['Venta'] = [
            'v1' => ['estado' => 'Borrador', 'aprobada' => true, 'total' => 100, 'nota' => null, 'clienteId' => 'c1'],
        ];
        $this->data->rows['Cliente'] = ['c1' => ['name' => 'Ana', 'ultimaCompra' => null]];
        $this->data->relateTo('Venta', 'v1', 'lineas', 'VentaLinea', 'l1', 'l2');
    }

    /** "When a sale is paid, create its exit and take the stock off every product it sold." */
    private function paidSaleRule(string $mode = 'atomic'): string
    {
        return $this->rules->add([
            'name' => 'Venta pagada rebaja stock',
            'entityName' => 'Venta',
            'event' => 'afterCreateOrUpdate',
            'executionMode' => $mode,
            'conditions' => [
                ['field' => 'estado', 'operator' => 'equals', 'value' => 'Pagada'],
                ['field' => 'estado', 'operator' => 'changed'],
                ['field' => 'aprobada', 'operator' => 'equals', 'value' => true],
            ],
            'actions' => [
                ['type' => 'createRecord', 'entity' => 'Salida', 'as' => 'salida', 'set' => [
                    ['field' => 'ventaId', 'formula' => 'id'],
                    ['field' => 'estado', 'value' => 'Activa'],
                ]],
                ['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
                    ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => '-cantidad'],
                ]],
            ],
        ]);
    }

    private function payTheSale(string $key = 'k1'): RecordChange
    {
        $sale = ['aprobada' => true, 'total' => 100, 'clienteId' => 'c1'];

        return $this->updated('Venta', 'v1', ['estado' => 'Borrador'] + $sale, ['estado' => 'Pagada'] + $sale, $key);
    }

    /** @return array<int, mixed> */
    private function createdNames(): array
    {
        return array_map(static fn (array $c): mixed => $c['data']['name'] ?? null, $this->data->callsOf('create'));
    }

    // ------------------------------------------------------------------
    // The two examples
    // ------------------------------------------------------------------

    public function test_a_paid_sale_creates_its_exit_and_lowers_the_stock_of_every_product_sold(): void
    {
        $this->seedSale();
        $this->paidSaleRule();

        $results = $this->engine->run($this->payTheSale(), AutomationMode::Atomic);

        self::assertCount(1, $results);
        self::assertSame(RuleResult::DONE, $results[0]->status);

        $creates = $this->data->callsOf('create');
        self::assertCount(1, $creates);
        self::assertSame('Salida', $creates[0]['entity']);
        self::assertSame(['ventaId' => 'v1', 'estado' => 'Activa'], $creates[0]['data']);
        self::assertSame('user-system', $creates[0]['actor'], 'rules run as Sistema, not as whoever saved');

        self::assertSame(
            [['p1', '-3'], ['p2', '-5']],
            array_map(static fn (array $c): array => [$c['id'], $c['delta']], $this->data->callsOf('adjust')),
        );
        self::assertEquals(7.0, $this->data->rows['Producto']['p1']['stock']);
        self::assertEquals(0.0, $this->data->rows['Producto']['p2']['stock']);

        self::assertSame('done', $this->runs->runs['run-1']['status']);
        self::assertSame(2, $this->runs->runs['run-1']['currentStep'], 'both top-level actions were completed');
    }

    public function test_editing_a_paid_sale_does_not_take_the_stock_off_again(): void
    {
        $this->seedSale();
        $this->paidSaleRule();

        // Already paid before and after; only the note changed.
        $change = $this->updated('Venta', 'v1', ['estado' => 'Pagada', 'aprobada' => true, 'nota' => 'a'], ['estado' => 'Pagada', 'aprobada' => true, 'nota' => 'b']);
        $results = $this->engine->run($change, AutomationMode::Atomic);

        self::assertSame(RuleResult::SKIPPED, $results[0]->status);
        self::assertSame(RuleResult::REASON_CONDITIONS, $results[0]->reason);
        self::assertSame([], $this->data->calls);
    }

    public function test_an_unapproved_sale_does_not_move_stock(): void
    {
        $this->seedSale();
        $this->paidSaleRule();

        $change = $this->updated('Venta', 'v1', ['estado' => 'Borrador', 'aprobada' => false], ['estado' => 'Pagada', 'aprobada' => false]);
        $results = $this->engine->run($change, AutomationMode::Atomic);

        self::assertSame(RuleResult::SKIPPED, $results[0]->status);
        self::assertSame([], $this->data->calls);
    }

    public function test_cancelling_a_paid_sale_gives_the_stock_back_and_cancels_its_exit(): void
    {
        $this->seedSale();
        $this->data->rows['Salida'] = ['s1' => ['ventaId' => 'v1', 'estado' => 'Activa']];
        $this->data->relateTo('Venta', 'v1', 'salidas', 'Salida', 's1');
        $this->rules->add([
            'name' => 'Venta anulada devuelve stock',
            'event' => 'afterUpdate',
            'conditions' => [
                ['field' => 'estado', 'operator' => 'equals', 'value' => 'Anulada'],
                ['field' => 'estado', 'operator' => 'was', 'value' => 'Pagada'],
            ],
            'actions' => [
                ['type' => 'updateRecord', 'relation' => 'salidas', 'set' => [['field' => 'estado', 'value' => 'Anulada']]],
                ['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
                    ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => 'cantidad'],
                ]],
            ],
        ]);

        // A draft that is cancelled never took any stock: nothing to give back.
        $fromDraft = $this->engine->run($this->updated('Venta', 'v1', ['estado' => 'Borrador'], ['estado' => 'Anulada'], 'a'), AutomationMode::Atomic);
        self::assertSame(RuleResult::SKIPPED, $fromDraft[0]->status);
        self::assertSame([], $this->data->calls);

        // A paid sale that is cancelled does.
        $fromPaid = $this->engine->run($this->updated('Venta', 'v1', ['estado' => 'Pagada'], ['estado' => 'Anulada'], 'b'), AutomationMode::Atomic);
        self::assertSame(RuleResult::DONE, $fromPaid[0]->status);

        self::assertSame('Anulada', $this->data->rows['Salida']['s1']['estado']);
        self::assertEquals(13.0, $this->data->rows['Producto']['p1']['stock']);
        self::assertEquals(10.0, $this->data->rows['Producto']['p2']['stock']);
    }

    // ------------------------------------------------------------------
    // Actions
    // ------------------------------------------------------------------

    public function test_a_created_record_can_be_referenced_by_a_later_action(): void
    {
        $this->rules->add([
            'event' => 'afterCreate',
            'actions' => [
                ['type' => 'createRecord', 'entity' => 'Salida', 'as' => 'salida', 'set' => [['field' => 'ventaId', 'formula' => 'id']]],
                ['type' => 'createRecord', 'entity' => 'Cliente', 'set' => [['field' => 'name', 'formula' => "created['salida']"]]],
            ],
        ]);

        $this->engine->run($this->created('Venta', 'v1', ['estado' => 'x']), AutomationMode::Atomic);

        self::assertSame([null, 'new-1'], $this->createdNames(), 'the second record carries the id of the first');
    }

    public function test_update_record_writes_literals_and_formulas_and_later_actions_see_the_result(): void
    {
        $this->seedSale();
        $this->data->rows['Venta']['v1']['total'] = 10;
        $this->rules->add([
            'actions' => [
                ['type' => 'updateRecord', 'set' => [['field' => 'nota', 'value' => 'x'], ['field' => 'total', 'formula' => 'total * 2']]],
                ['type' => 'updateRecord', 'set' => [['field' => 'nota', 'formula' => "nota ~ '!'"]]],
            ],
        ]);

        $this->engine->run($this->updated('Venta', 'v1', ['total' => 10], ['total' => 10, 'nota' => null]), AutomationMode::Atomic);

        $updates = $this->data->callsOf('update');
        self::assertSame(['nota' => 'x', 'total' => 20], $updates[0]['data']);
        self::assertSame(['nota' => 'x!'], $updates[1]['data'], 'the scope record was re-read after the first update');
    }

    public function test_adjust_field_on_a_belongs_to_relation_uses_the_foreign_key_of_the_scope_record(): void
    {
        $this->seedSale();
        $this->rules->add([
            'entityName' => 'VentaLinea',
            'event' => 'afterCreate',
            'actions' => [['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => '-cantidad']],
        ]);

        $this->engine->run($this->created('VentaLinea', 'l9', ['productoId' => 'p1', 'cantidad' => 2]), AutomationMode::Atomic);

        self::assertEquals(8.0, $this->data->rows['Producto']['p1']['stock']);
        self::assertEquals(5.0, $this->data->rows['Producto']['p2']['stock'], 'only the product of that line');
    }

    public function test_update_record_through_a_to_many_relation_reaches_every_record_of_it(): void
    {
        $this->seedSale();
        $this->data->rows['Salida'] = ['s1' => ['estado' => 'Activa'], 's2' => ['estado' => 'Activa']];
        $this->data->relateTo('Venta', 'v1', 'salidas', 'Salida', 's1', 's2');
        $this->rules->add(['actions' => [['type' => 'updateRecord', 'relation' => 'salidas', 'set' => [['field' => 'estado', 'value' => 'Cerrada']]]]]);

        $this->engine->run($this->updated('Venta', 'v1', ['estado' => 'a'], ['estado' => 'b']), AutomationMode::Atomic);

        self::assertSame('Cerrada', $this->data->rows['Salida']['s1']['estado']);
        self::assertSame('Cerrada', $this->data->rows['Salida']['s2']['estado']);
    }

    public function test_previous_and_target_are_available_to_the_formulas_of_an_action(): void
    {
        $this->seedSale();
        $this->rules->add(['actions' => [
            ['type' => 'updateRecord', 'relation' => 'cliente', 'set' => [['field' => 'ultimaCompra', 'formula' => "previous('estado') ~ '>' ~ target('estado')"]]],
            // Inside a forEachRelated the scope is the line; target() is still the sale.
            ['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
                ['type' => 'createRecord', 'entity' => 'Salida', 'set' => [['field' => 'estado', 'formula' => "target('estado')"]]],
            ]],
        ]]);

        $this->engine->run($this->payTheSale(), AutomationMode::Atomic);

        self::assertSame('Borrador>Pagada', $this->data->rows['Cliente']['c1']['ultimaCompra']);
        self::assertSame(['Pagada', 'Pagada'], array_map(static fn (array $c): mixed => $c['data']['estado'], $this->data->callsOf('create')));
    }

    public function test_an_adjustment_may_be_a_bare_number_and_floats_do_not_leak_noise(): void
    {
        $this->seedSale();
        $this->rules->add(['entityName' => 'VentaLinea', 'event' => 'afterCreate', 'actions' => [
            ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => 5],
            ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => '0.1 + 0.2'],
        ]]);

        $this->engine->run($this->created('VentaLinea', 'l9', ['productoId' => 'p1']), AutomationMode::Atomic);

        self::assertSame(['5', '0.3'], array_map(static fn (array $c): string => $c['delta'], $this->data->callsOf('adjust')));
    }

    public function test_an_adjustment_that_is_not_a_number_is_a_failure(): void
    {
        $this->seedSale();
        $this->rules->add(['entityName' => 'VentaLinea', 'event' => 'afterCreate', 'actions' => [
            ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => "'abc'"],
        ]]);

        try {
            $this->engine->run($this->created('VentaLinea', 'l9', ['productoId' => 'p1']), AutomationMode::Atomic);
            self::fail('expected a failure');
        } catch (AutomationRuleException $e) {
            self::assertStringContainsString('tiene que dar un número', $e->getMessage());
        }
        self::assertSame([], $this->data->callsOf('adjust'));
    }

    // ------------------------------------------------------------------
    // Relations
    // ------------------------------------------------------------------

    public function test_an_empty_to_one_relation_fails_unless_the_action_says_to_skip_it(): void
    {
        $this->seedSale();
        $this->rules->add(['entityName' => 'VentaLinea', 'event' => 'afterCreate', 'actions' => [
            ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => '-cantidad'],
        ]]);

        try {
            $this->engine->run($this->created('VentaLinea', 'l9', ['productoId' => null, 'cantidad' => 2]), AutomationMode::Atomic);
            self::fail('expected a failure');
        } catch (AutomationRuleException $e) {
            self::assertStringContainsString('está vacía', $e->getMessage());
        }
    }

    public function test_if_missing_skip_lets_an_empty_to_one_relation_pass(): void
    {
        $this->seedSale();
        $this->rules->add(['entityName' => 'VentaLinea', 'event' => 'afterCreate', 'actions' => [
            ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => '-cantidad', 'ifMissing' => 'skip'],
        ]]);

        $results = $this->engine->run($this->created('VentaLinea', 'l9', ['productoId' => null, 'cantidad' => 2]), AutomationMode::Atomic);

        self::assertSame(RuleResult::DONE, $results[0]->status);
        self::assertSame([], $this->data->callsOf('adjust'));
    }

    public function test_a_to_many_relation_with_no_records_is_not_an_error(): void
    {
        $this->seedSale();
        $this->rules->add(['actions' => [['type' => 'updateRecord', 'relation' => 'salidas', 'set' => [['field' => 'estado', 'value' => 'x']]]]]);

        $results = $this->engine->run($this->updated('Venta', 'v1', ['estado' => 'a'], ['estado' => 'b']), AutomationMode::Atomic);

        self::assertSame(RuleResult::DONE, $results[0]->status);
        self::assertSame([], $this->data->callsOf('update'));
    }

    public function test_a_relation_the_entity_does_not_have_is_a_failure(): void
    {
        $this->rules->add(['actions' => [['type' => 'updateRecord', 'relation' => 'nope', 'set' => [['field' => 'a', 'value' => 1]]]]]);

        $this->expectException(AutomationRuleException::class);
        $this->expectExceptionMessage('La relación "nope" no existe en "Venta"');

        $this->engine->run($this->updated('Venta', 'v1', ['estado' => 'a'], ['estado' => 'b']), AutomationMode::Atomic);
    }

    public function test_a_to_many_relation_is_read_page_by_page_until_every_record_is_processed(): void
    {
        $ids = [];
        for ($i = 1; $i <= 250; ++$i) {
            $this->data->rows['VentaLinea']["l{$i}"] = ['ventaId' => 'v1', 'cantidad' => 1];
            $ids[] = "l{$i}";
        }
        $this->data->relateTo('Venta', 'v1', 'lineas', 'VentaLinea', ...$ids);
        $this->rules->add(['actions' => [['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
            ['type' => 'updateRecord', 'set' => [['field' => 'cantidad', 'value' => 2]]],
        ]]]]);

        $results = $this->engine->run($this->updated('Venta', 'v1', ['estado' => 'a'], ['estado' => 'b']), AutomationMode::Atomic);

        self::assertSame(RuleResult::DONE, $results[0]->status);
        self::assertSame([0, 100, 200], array_column($this->data->relateCalls, 'offset'));
        self::assertCount(250, $this->data->callsOf('update'), 'none of the 250 was dropped');
    }

    // ------------------------------------------------------------------
    // Limits: a rule that goes over fails, it never quietly does half
    // ------------------------------------------------------------------

    public function test_a_relation_with_more_records_than_the_cap_fails_without_touching_any(): void
    {
        $this->seedSale();
        $this->data->rows['Salida'] = [];
        for ($i = 1; $i <= 5; ++$i) {
            $this->data->rows['Salida']["s{$i}"] = ['estado' => 'Activa'];
        }
        $this->data->relateTo('Venta', 'v1', 'salidas', 'Salida', 's1', 's2', 's3', 's4', 's5');
        $this->rules->add(['actions' => [['type' => 'updateRecord', 'relation' => 'salidas', 'set' => [['field' => 'estado', 'value' => 'x']]]]]);

        try {
            $this->buildEngine(maxRelatedRecords: 3)->run($this->updated('Venta', 'v1', ['estado' => 'a'], ['estado' => 'b']), AutomationMode::Atomic);
            self::fail('expected a failure');
        } catch (AutomationRuleException $e) {
            self::assertStringContainsString('más que el tope de 3', $e->getMessage());
        }

        self::assertSame([], $this->data->callsOf('update'), 'not even the first three were updated');
    }

    public function test_a_rule_that_runs_more_actions_than_the_cap_is_stopped(): void
    {
        $this->seedSale();
        for ($i = 3; $i <= 10; ++$i) {
            $this->data->rows['VentaLinea']["l{$i}"] = ['ventaId' => 'v1', 'cantidad' => 1];
        }
        $this->data->relateTo('Venta', 'v1', 'lineas', 'VentaLinea', ...array_map(static fn (int $i): string => "l{$i}", range(1, 10)));
        $this->rules->add(['actions' => [['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
            ['type' => 'updateRecord', 'set' => [['field' => 'cantidad', 'value' => 2]]],
        ]]]]);

        try {
            $this->buildEngine(maxActions: 5)->run($this->updated('Venta', 'v1', ['estado' => 'a'], ['estado' => 'b']), AutomationMode::Atomic);
            self::fail('expected a failure');
        } catch (AutomationRuleException $e) {
            self::assertStringContainsString('tope de 5 acciones', $e->getMessage());
        }
    }

    // ------------------------------------------------------------------
    // Failure, by mode
    // ------------------------------------------------------------------

    public function test_an_atomic_failure_escapes_naming_the_rule_and_the_step(): void
    {
        $this->seedSale();
        $this->data->failOn['update:Cliente#c1'] = 'boom';
        $id = $this->rules->add([
            'name' => 'Rebaja stock',
            'actions' => [
                ['type' => 'createRecord', 'entity' => 'Salida', 'set' => []],
                ['type' => 'updateRecord', 'relation' => 'cliente', 'set' => [['field' => 'ultimaCompra', 'value' => 'x']]],
            ],
        ]);

        try {
            $this->engine->run($this->payTheSale(), AutomationMode::Atomic);
            self::fail('an atomic failure must escape');
        } catch (AutomationRuleException $e) {
            self::assertSame($id, $e->ruleId);
            self::assertSame('Rebaja stock', $e->ruleName);
            self::assertSame(2, $e->step);
            self::assertSame('La regla automática "Rebaja stock" falló en el paso 2: boom', $e->getMessage());
            self::assertInstanceOf(\RuntimeException::class, $e->getPrevious());
        }
    }

    /** A rule started by another rule's write refuses the save: the refusal is not blamed on the first rule. */
    public function test_a_nested_rules_refusal_keeps_its_own_rule_and_message(): void
    {
        $this->seedSale();
        $this->data->onWrite = static function (): void {
            throw new AutomationRuleException('rule-b', 'Venta creada sin turno', 1, 'No hay turno abierto.', new RuleRejectedException('No hay turno abierto.'));
        };
        $this->rules->add([
            'name' => 'Asigna correlativo',
            'actions' => [
                ['type' => 'updateRecord', 'relation' => 'cliente', 'set' => [['field' => 'ultimaCompra', 'value' => 'x']]],
                ['type' => 'createRecord', 'entity' => 'Salida', 'set' => []],
            ],
        ]);

        try {
            $this->engine->run($this->payTheSale(), AutomationMode::Atomic);
            self::fail('the nested refusal must escape');
        } catch (AutomationRuleException $e) {
            self::assertSame('rule-b', $e->ruleId);
            self::assertSame('Venta creada sin turno', $e->ruleName);
            self::assertSame('No hay turno abierto.', $e->getMessage());
        }
    }

    public function test_an_eventual_log_names_the_nested_rule_that_refused(): void
    {
        $this->seedSale();
        $this->data->onWrite = static function (): void {
            throw new AutomationRuleException('rule-b', 'Venta creada sin turno', 1, 'No hay turno abierto.', new RuleRejectedException('No hay turno abierto.'));
        };
        $this->rules->add([
            'name' => 'Asigna correlativo', 'executionMode' => 'eventual',
            'actions' => [['type' => 'createRecord', 'entity' => 'Salida', 'set' => []]],
        ]);

        $results = $this->engine->run($this->payTheSale(), AutomationMode::Eventual);

        self::assertSame('La regla "Venta creada sin turno" rechazó el guardado: No hay turno abierto.', $results[0]->error);
        self::assertSame($results[0]->error, $this->runs->runs['run-1']['errorMessage']);
    }

    public function test_an_eventual_failure_is_logged_and_the_next_rule_still_runs(): void
    {
        $this->seedSale();
        $this->data->failOn['update:Cliente#c1'] = 'boom';
        $this->rules->add([
            'name' => 'Falla', 'executionMode' => 'eventual', 'sortOrder' => 0,
            'actions' => [['type' => 'updateRecord', 'relation' => 'cliente', 'set' => [['field' => 'ultimaCompra', 'value' => 'x']]]],
        ]);
        $this->rules->add([
            'name' => 'Sigue', 'executionMode' => 'eventual', 'sortOrder' => 1,
            'actions' => [['type' => 'createRecord', 'entity' => 'Salida', 'set' => []]],
        ]);

        $results = $this->engine->run($this->payTheSale(), AutomationMode::Eventual);

        self::assertSame([RuleResult::FAILED, RuleResult::DONE], array_map(static fn (RuleResult $r): string => $r->status, $results));
        self::assertSame('boom', $results[0]->error);
        self::assertSame(1, $results[0]->step);
        self::assertCount(1, $this->data->callsOf('create'), 'the second rule ran');

        self::assertSame('failed', $this->runs->runs['run-1']['status']);
        self::assertSame('boom', $this->runs->runs['run-1']['errorMessage']);
        self::assertSame(1, $this->runs->runs['run-1']['currentStep']);
        self::assertSame('done', $this->runs->runs['run-2']['status']);
    }

    public function test_a_broken_definition_fails_before_any_step_in_atomic_mode(): void
    {
        $this->rules->add(['name' => 'Rota', 'actions' => [['type' => 'teleport']]]);

        try {
            $this->engine->run($this->payTheSale(), AutomationMode::Atomic);
            self::fail('expected a failure');
        } catch (AutomationRuleException $e) {
            self::assertSame(0, $e->step);
            self::assertStringContainsString('falló antes de ejecutarse', $e->getMessage());
            self::assertStringContainsString('no es un tipo de acción válido', $e->getMessage());
        }
    }

    public function test_a_broken_definition_is_logged_in_eventual_mode_so_it_is_not_invisible(): void
    {
        $this->rules->add(['name' => 'Rota', 'executionMode' => 'eventual', 'actions' => [['type' => 'teleport']]]);

        $results = $this->engine->run($this->payTheSale(), AutomationMode::Eventual);

        self::assertSame(RuleResult::FAILED, $results[0]->status);
        self::assertSame(0, $results[0]->step);
        $failed = $this->runs->withStatus('failed');
        self::assertCount(1, $failed);
        self::assertStringContainsString('no es un tipo de acción válido', (string) $failed[0]['errorMessage']);
    }

    public function test_a_broken_condition_is_a_failure_not_a_silent_skip(): void
    {
        $this->rules->add(['name' => 'Condición rota', 'conditions' => [['operator' => 'formula', 'expression' => 'total +']]]);

        $this->expectException(AutomationRuleException::class);

        $this->engine->run($this->payTheSale(), AutomationMode::Atomic);
    }

    // ------------------------------------------------------------------
    // Idempotency, modes, events, order
    // ------------------------------------------------------------------

    public function test_the_same_trigger_runs_a_rule_only_once(): void
    {
        $this->seedSale();
        $this->paidSaleRule();

        $first = $this->engine->run($this->payTheSale('same'), AutomationMode::Atomic);
        $again = $this->engine->run($this->payTheSale('same'), AutomationMode::Atomic);

        self::assertSame(RuleResult::DONE, $first[0]->status);
        self::assertSame(RuleResult::SKIPPED, $again[0]->status);
        self::assertSame(RuleResult::REASON_CLAIMED, $again[0]->reason);
        self::assertCount(1, $this->data->callsOf('create'), 'the exit was created once');
        self::assertEquals(7.0, $this->data->rows['Producto']['p1']['stock'], 'the stock came off once');
    }

    public function test_a_different_trigger_is_a_different_run(): void
    {
        $this->seedSale();
        $this->paidSaleRule();

        $this->engine->run($this->payTheSale('one'), AutomationMode::Atomic);
        $second = $this->engine->run($this->payTheSale('two'), AutomationMode::Atomic);

        self::assertSame(RuleResult::DONE, $second[0]->status);
        self::assertCount(2, $this->data->callsOf('create'));
    }

    public function test_a_rule_only_runs_in_its_own_mode(): void
    {
        $this->rules->add(['executionMode' => 'atomic', 'actions' => [['type' => 'createRecord', 'entity' => 'Cliente', 'set' => [['field' => 'name', 'value' => 'A']]]]]);
        $this->rules->add(['executionMode' => 'eventual', 'actions' => [['type' => 'createRecord', 'entity' => 'Cliente', 'set' => [['field' => 'name', 'value' => 'E']]]]]);
        $change = $this->updated('Venta', 'v1', ['estado' => 'a'], ['estado' => 'b']);

        $this->engine->run($change, AutomationMode::Atomic);
        self::assertSame(['A'], $this->createdNames());

        $this->engine->run($change, AutomationMode::Eventual);
        self::assertSame(['A', 'E'], $this->createdNames());
    }

    public function test_each_kind_of_change_runs_only_the_rules_bound_to_it(): void
    {
        foreach (['afterCreate' => 'C', 'afterUpdate' => 'U', 'afterCreateOrUpdate' => 'CU', 'afterDelete' => 'D'] as $event => $label) {
            $this->rules->add(['event' => $event, 'actions' => [['type' => 'createRecord', 'entity' => 'Cliente', 'set' => [['field' => 'name', 'value' => $label]]]]]);
        }

        $this->engine->run($this->created('Venta', 'v1', ['estado' => 'a'], 'k1'), AutomationMode::Atomic);
        self::assertSame(['C', 'CU'], $this->createdNames());

        $this->data->calls = [];
        $this->engine->run($this->updated('Venta', 'v1', ['estado' => 'a'], ['estado' => 'b'], 'k2'), AutomationMode::Atomic);
        self::assertSame(['U', 'CU'], $this->createdNames());

        $this->data->calls = [];
        $this->engine->run($this->deleted('Venta', 'v1', ['estado' => 'b'], 'k3'), AutomationMode::Atomic);
        self::assertSame(['D'], $this->createdNames());
    }

    public function test_rules_run_in_sort_order(): void
    {
        $this->rules->add(['sortOrder' => 2, 'actions' => [['type' => 'createRecord', 'entity' => 'Cliente', 'set' => [['field' => 'name', 'value' => 'second']]]]]);
        $this->rules->add(['sortOrder' => 1, 'actions' => [['type' => 'createRecord', 'entity' => 'Cliente', 'set' => [['field' => 'name', 'value' => 'first']]]]]);

        $this->engine->run($this->updated('Venta', 'v1', ['estado' => 'a'], ['estado' => 'b']), AutomationMode::Atomic);

        self::assertSame(['first', 'second'], $this->createdNames());
    }

    public function test_an_inactive_rule_or_a_rule_of_another_entity_does_nothing(): void
    {
        $this->rules->add(['isActive' => false]);
        $this->rules->add(['entityName' => 'Producto']);

        $results = $this->engine->run($this->updated('Venta', 'v1', ['estado' => 'a'], ['estado' => 'b']), AutomationMode::Atomic);

        self::assertSame([], $results);
        self::assertSame([], $this->data->calls);
        self::assertSame([], $this->runs->runs, 'a rule that is not considered leaves no trace');
    }

    public function test_a_rule_whose_conditions_do_not_hold_leaves_no_run_behind(): void
    {
        $this->rules->add(['conditions' => [['field' => 'estado', 'operator' => 'equals', 'value' => 'nunca']]]);

        $this->engine->run($this->updated('Venta', 'v1', ['estado' => 'a'], ['estado' => 'b']), AutomationMode::Atomic);

        self::assertSame([], $this->runs->runs, 'only a rule that actually runs claims anything');
    }

    // ------------------------------------------------------------------
    // Rules trigger rules, with a loop guard and a depth cap
    // ------------------------------------------------------------------

    public function test_a_write_that_loops_back_to_the_same_rule_and_record_is_skipped_as_a_cycle(): void
    {
        $this->seedSale();
        $this->rules->add(['actions' => [
            ['type' => 'updateRecord', 'set' => [['field' => 'nota', 'value' => 'a']]],
            ['type' => 'updateRecord', 'set' => [['field' => 'nota', 'value' => 'b']]],
        ]]);

        // What DataAccess will do after each write: report the change to the engine.
        $nested = [];
        $other = $this->updated('Venta', 'v1', ['estado' => 'x'], ['estado' => 'y'], 'inner');
        $this->data->onWrite = function () use (&$nested, $other): void {
            $nested[] = $this->engine->run($other, AutomationMode::Atomic);
        };

        $this->engine->run($this->updated('Venta', 'v1', ['estado' => 'a'], ['estado' => 'b']), AutomationMode::Atomic);

        self::assertCount(2, $nested);
        foreach ($nested as $results) {
            self::assertSame(RuleResult::REASON_CYCLE, $results[0]->reason, 'the same rule on the same record is already running');
        }
        self::assertCount(2, $this->data->callsOf('update'));
    }

    public function test_the_guard_is_released_after_a_run_and_after_a_failure(): void
    {
        $this->rules->add(['name' => 'Falla', 'actions' => [['type' => 'updateRecord', 'relation' => 'nope', 'set' => [['field' => 'a', 'value' => 1]]]]]);

        try {
            $this->engine->run($this->updated('Venta', 'v1', ['estado' => 'a'], ['estado' => 'b'], 'one'), AutomationMode::Atomic);
            self::fail('expected a failure');
        } catch (AutomationRuleException) {
            // expected
        }

        // If the failure had left the guard on, this run would return [] without
        // even looking at the rule. It fails again - the same rule is still
        // broken - which proves the engine did run.
        $ranAgain = false;
        try {
            $this->engine->run($this->updated('Venta', 'v1', ['estado' => 'a'], ['estado' => 'b'], 'two'), AutomationMode::Atomic);
        } catch (AutomationRuleException) {
            $ranAgain = true;
        }

        self::assertTrue($ranAgain, 'the guard must not stay on after a failure');
    }

    public function test_the_guard_is_released_after_a_successful_run(): void
    {
        $this->rules->add(['actions' => [['type' => 'createRecord', 'entity' => 'Cliente', 'set' => []]]]);

        $first = $this->engine->run($this->updated('Venta', 'v1', ['estado' => 'a'], ['estado' => 'b'], 'one'), AutomationMode::Atomic);
        $second = $this->engine->run($this->updated('Venta', 'v1', ['estado' => 'a'], ['estado' => 'b'], 'two'), AutomationMode::Atomic);

        self::assertSame(RuleResult::DONE, $first[0]->status);
        self::assertSame(RuleResult::DONE, $second[0]->status, 'a locked engine would have answered with nothing');
    }
}
