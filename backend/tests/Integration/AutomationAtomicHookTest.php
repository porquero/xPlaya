<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\AutomationRuleGatewayInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\NumericAdjusterInterface;
use Xplaya\Core\Access\Exception\AccessDeniedException;
use Xplaya\Core\Access\Exception\AutomationRuleException;
use Xplaya\Core\Access\Exception\FieldNotAllowedException;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * The automation engine wired into DataAccess in atomic mode, against a real
 * database and the real permission engine.
 *
 * The model is the sales-and-stock example used throughout the design:
 *
 *   Venta (estado) --< Linea (cantidad) >-- Producto (stock)
 *   Venta --< Salida (estado)
 *
 * Built with SchemaSynchronizer like any entity an administrator creates, so
 * the permissions Sistema needs arrive the way they do in a real instance.
 *
 * The tests that matter most are the rollback ones: a rule that fails halfway
 * must leave NOTHING behind - not what its earlier actions wrote, not the claim
 * that said it had started, and not the save that triggered it.
 *
 * Fixture reload copied from SystemSettingsTest::reloadFixtures().
 */
final class AutomationAtomicHookTest extends KernelTestCase
{
    private Connection $connection;
    private DataAccessInterface $dataAccess;
    private NumericAdjusterInterface $adjuster;
    private AutomationRuleGatewayInterface $rules;
    private SchemaSynchronizer $synchronizer;
    private UserContext $camila;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->dataAccess = $container->get(DataAccessInterface::class);
        $this->adjuster = $container->get(NumericAdjusterInterface::class);
        $this->rules = $container->get(AutomationRuleGatewayInterface::class);
        $this->synchronizer = $container->get('test.xplaya.schema_synchronizer');

        $this->reloadFixtures();
        // The system ships a base rule; these tests count only their own.
        $this->connection->executeStatement('DELETE FROM xplaya_automation_rule');
        $this->buildSalesModel();

        $this->camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
    }

    private function reloadFixtures(): void
    {
        $database = dirname(__DIR__, 3) . '/database';

        foreach (['schema.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql, "cannot read {$file}");

            if ($file === 'schema.sql') {
                foreach ($this->connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $this->connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }

            $sql = preg_replace('/--.*$/m', '', $sql) ?? '';
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                $this->connection->executeStatement($statement);
            }
        }
    }

    private function buildSalesModel(): void
    {
        $s = $this->synchronizer;

        $s->createEntity('Producto', 'producto');
        $s->addField('Producto', 'stock', 'stock', FieldType::Decimal, nullable: true);
        $s->addField('Producto', 'doble', 'doble', FieldType::Decimal, nullable: true);

        $s->createEntity('Venta', 'venta');
        $s->addField('Venta', 'estado', 'estado', FieldType::String, nullable: true);

        $s->createEntity('Linea', 'linea');
        $s->addField('Linea', 'cantidad', 'cantidad', FieldType::Decimal, nullable: true);

        $s->createEntity('Salida', 'salida');
        $s->addField('Salida', 'estado', 'estado', FieldType::String, nullable: true);

        $s->createRelation('Linea', 'Venta', 'venta', 'lineas', 'venta_id');
        $s->createRelation('Linea', 'Producto', 'producto', 'lineas', 'producto_id');
        $s->createRelation('Salida', 'Venta', 'venta', 'salidas', 'venta_id');
    }

    /** @return array{venta: string, p1: string, p2: string} */
    private function seedSale(): array
    {
        $p1 = $this->dataAccess->create('Producto', ['name' => 'Pan', 'stock' => 10], $this->camila);
        $p2 = $this->dataAccess->create('Producto', ['name' => 'Leche', 'stock' => 5], $this->camila);
        $venta = $this->dataAccess->create('Venta', ['name' => 'V1', 'estado' => 'Borrador'], $this->camila);
        $this->dataAccess->create('Linea', ['name' => 'L1', 'cantidad' => 3, 'ventaId' => $venta, 'productoId' => $p1], $this->camila);
        $this->dataAccess->create('Linea', ['name' => 'L2', 'cantidad' => 5, 'ventaId' => $venta, 'productoId' => $p2], $this->camila);

        return ['venta' => $venta, 'p1' => $p1, 'p2' => $p2];
    }

    /**
     * @param array<int, array<string, mixed>> $conditions
     * @param array<int, array<string, mixed>> $actions
     */
    private function addRule(string $id, string $entity, string $event, array $conditions, array $actions, string $mode = 'atomic'): void
    {
        $this->rules->insert($id, "Regla {$id}", $entity, $event, $mode, true, $conditions, $actions, 'manual', 0);
    }

    /** The "paid sale takes its stock off" rule; $breakIt makes its second action fail. */
    private function addPaidSaleRule(bool $breakIt = false): void
    {
        $this->addRule(
            'pay',
            'Venta',
            'afterCreateOrUpdate',
            [
                ['field' => 'estado', 'operator' => 'equals', 'value' => 'Pagada'],
                ['field' => 'estado', 'operator' => 'changed'],
            ],
            [
                ['type' => 'createRecord', 'entity' => 'Salida', 'set' => [
                    ['field' => 'ventaId', 'formula' => 'id'],
                    ['field' => 'estado', 'value' => 'Activa'],
                ]],
                ['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
                    // Adjusting a text field is rejected: the rule fails on its second step.
                    ['type' => 'adjustField', 'relation' => 'producto', 'field' => $breakIt ? 'name' : 'stock', 'by' => '-cantidad'],
                ]],
            ],
        );
    }

    private function stock(string $productId): float
    {
        return (float) $this->connection->fetchOne('SELECT stock FROM xplaya_producto WHERE id = ?', [$productId]);
    }

    private function rows(string $sql, array $params = []): int
    {
        return (int) $this->connection->fetchOne($sql, $params);
    }

    // ------------------------------------------------------------------
    // The rule runs, as Sistema, inside the save
    // ------------------------------------------------------------------

    public function test_paying_a_sale_creates_its_exit_and_takes_the_stock_off_as_sistema(): void
    {
        $ids = $this->seedSale();
        $this->addPaidSaleRule();

        $this->dataAccess->update('Venta', $ids['venta'], ['estado' => 'Pagada'], $this->camila);

        self::assertSame('Pagada', $this->connection->fetchOne('SELECT estado FROM xplaya_venta WHERE id = ?', [$ids['venta']]));
        self::assertEqualsWithDelta(7.0, $this->stock($ids['p1']), 0.0001);
        self::assertEqualsWithDelta(0.0, $this->stock($ids['p2']), 0.0001);

        $exit = $this->connection->fetchAssociative('SELECT estado, venta_id, created_by_id FROM xplaya_salida');
        self::assertNotFalse($exit);
        self::assertSame('Activa', $exit['estado']);
        self::assertSame($ids['venta'], $exit['venta_id']);
        self::assertSame('user-system', $exit['created_by_id'], 'the exit is authored by Sistema, not by the salesperson');

        $run = $this->connection->fetchAssociative('SELECT status, current_step, execution_mode FROM xplaya_automation_run');
        self::assertSame(['done', 2, 'atomic'], [$run['status'], (int) $run['current_step'], $run['execution_mode']]);
    }

    public function test_editing_a_paid_sale_does_not_take_the_stock_off_again(): void
    {
        $ids = $this->seedSale();
        $this->addPaidSaleRule();

        $this->dataAccess->update('Venta', $ids['venta'], ['estado' => 'Pagada'], $this->camila);
        $this->dataAccess->update('Venta', $ids['venta'], ['name' => 'V1 editada'], $this->camila);

        self::assertEqualsWithDelta(7.0, $this->stock($ids['p1']), 0.0001, 'the stock came off once');
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM xplaya_salida'));
    }

    public function test_a_rule_also_runs_when_the_record_is_created(): void
    {
        $this->addPaidSaleRule();

        $id = $this->dataAccess->create('Venta', ['name' => 'Ya pagada', 'estado' => 'Pagada'], $this->camila);

        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM xplaya_salida WHERE venta_id = ?', [$id]), 'the field "arrives" with a value, so it has changed');
    }

    public function test_a_user_who_cannot_edit_products_still_triggers_the_rule_that_adjusts_them(): void
    {
        $ids = $this->seedSale();
        $this->addPaidSaleRule();

        // Can save sales and read everything, but has no edit right on Producto.
        $this->connection->executeStatement("INSERT INTO xplaya_role (id, name, description, is_synthetic, grants_full_entity_access) VALUES ('role-cashier', 'Cajero', 'x', 0, 0)");
        foreach (['Venta' => ['read', 'edit'], 'Linea' => ['read'], 'Producto' => ['read'], 'Salida' => ['read']] as $entity => $actions) {
            foreach ($actions as $action) {
                $this->connection->executeStatement(
                    "INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level) VALUES ('role-cashier', ?, ?, 'all')",
                    [$entity, $action],
                );
            }
        }
        $cashier = new UserContext('user-cashier', ['role-cashier'], [], UserType::Regular);

        $denied = false;
        try {
            $this->dataAccess->update('Producto', $ids['p1'], ['stock' => 1], $cashier);
        } catch (AccessDeniedException) {
            $denied = true;
        }
        self::assertTrue($denied, 'the cashier really cannot edit products');

        $this->dataAccess->update('Venta', $ids['venta'], ['estado' => 'Pagada'], $cashier);

        self::assertEqualsWithDelta(7.0, $this->stock($ids['p1']), 0.0001, 'the rule acted as Sistema');
    }

    // ------------------------------------------------------------------
    // Atomicity: a failed rule leaves nothing behind
    // ------------------------------------------------------------------

    public function test_a_rule_that_fails_halfway_undoes_the_save_and_everything_it_wrote(): void
    {
        $ids = $this->seedSale();
        $this->addPaidSaleRule(breakIt: true);

        try {
            $this->dataAccess->update('Venta', $ids['venta'], ['estado' => 'Pagada'], $this->camila);
            self::fail('the failure of an atomic rule must reach the caller');
        } catch (AutomationRuleException $e) {
            self::assertSame('pay', $e->ruleId);
            self::assertSame(2, $e->step);
            self::assertStringContainsString('Regla pay', $e->getMessage());
        }

        self::assertSame('Borrador', $this->connection->fetchOne('SELECT estado FROM xplaya_venta WHERE id = ?', [$ids['venta']]), 'the save that triggered the rule was undone');
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM xplaya_salida'), 'the exit the first action created was undone');
        self::assertEqualsWithDelta(10.0, $this->stock($ids['p1']), 0.0001);
        self::assertEqualsWithDelta(5.0, $this->stock($ids['p2']), 0.0001);
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM xplaya_automation_run'), 'and so was the claim that said the rule had started');
    }

    public function test_a_failed_creation_leaves_no_record_behind(): void
    {
        // A new sale has no lines yet, so the second step is the one that breaks.
        $this->addRule('on-create', 'Venta', 'afterCreate', [], [
            ['type' => 'createRecord', 'entity' => 'Salida', 'set' => [['field' => 'ventaId', 'formula' => 'id']]],
            ['type' => 'updateRecord', 'relation' => 'noExiste', 'set' => [['field' => 'estado', 'value' => 'x']]],
        ]);
        $before = $this->rows('SELECT COUNT(*) FROM xplaya_venta');

        try {
            $this->dataAccess->create('Venta', ['name' => 'Nueva', 'estado' => 'Borrador'], $this->camila);
            self::fail('the failure of an atomic rule must reach the caller');
        } catch (AutomationRuleException) {
            // expected
        }

        self::assertSame($before, $this->rows('SELECT COUNT(*) FROM xplaya_venta'), 'the sale that was being created does not exist');
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM xplaya_salida'), 'neither does what the rule had already created');
    }

    public function test_after_a_failure_the_same_save_can_be_retried_once_the_rule_is_fixed(): void
    {
        $ids = $this->seedSale();
        $this->addPaidSaleRule(breakIt: true);

        try {
            $this->dataAccess->update('Venta', $ids['venta'], ['estado' => 'Pagada'], $this->camila);
        } catch (AutomationRuleException) {
            // expected
        }

        $this->rules->setActive('pay', false);
        $this->addRule('pay-fixed', 'Venta', 'afterCreateOrUpdate', [
            ['field' => 'estado', 'operator' => 'equals', 'value' => 'Pagada'],
            ['field' => 'estado', 'operator' => 'changed'],
        ], [
            ['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
                ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => '-cantidad'],
            ]],
        ]);
        $this->dataAccess->update('Venta', $ids['venta'], ['estado' => 'Pagada'], $this->camila);

        self::assertEqualsWithDelta(7.0, $this->stock($ids['p1']), 0.0001, 'a rolled-back attempt left no claim that would block the retry');
    }

    // ------------------------------------------------------------------
    // Deleting
    // ------------------------------------------------------------------

    public function test_a_delete_rule_can_read_what_hangs_off_the_record_it_is_deleting(): void
    {
        $ids = $this->seedSale();
        $this->addRule('give-back', 'Venta', 'afterDelete', [], [
            ['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
                ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => 'cantidad'],
            ]],
        ]);

        $this->dataAccess->delete('Venta', $ids['venta'], $this->camila);

        self::assertSame(1, $this->rows('SELECT deleted FROM xplaya_venta WHERE id = ?', [$ids['venta']]));
        self::assertEqualsWithDelta(13.0, $this->stock($ids['p1']), 0.0001);
        self::assertEqualsWithDelta(10.0, $this->stock($ids['p2']), 0.0001);
    }

    public function test_a_delete_whose_rule_fails_does_not_delete(): void
    {
        $ids = $this->seedSale();
        $this->addRule('broken', 'Venta', 'afterDelete', [], [
            ['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
                ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => 'cantidad'],
                ['type' => 'updateRecord', 'relation' => 'noExiste', 'set' => [['field' => 'a', 'value' => 1]]],
            ]],
        ]);

        try {
            $this->dataAccess->delete('Venta', $ids['venta'], $this->camila);
            self::fail('expected the rule to fail');
        } catch (AutomationRuleException) {
            // expected
        }

        self::assertSame(0, $this->rows('SELECT deleted FROM xplaya_venta WHERE id = ?', [$ids['venta']]), 'the record was not deleted');
        self::assertEqualsWithDelta(10.0, $this->stock($ids['p1']), 0.0001, 'and the stock the first step gave back was taken back');
    }

    // ------------------------------------------------------------------
    // Rules trigger rules (formulas first, then rules)
    // ------------------------------------------------------------------

    public function test_what_a_rule_creates_triggers_the_rules_of_the_created_entity(): void
    {
        $ids = $this->seedSale();
        $this->addPaidSaleRule();
        $this->addRule('on-exit', 'Salida', 'afterCreate', [], [
            ['type' => 'createRecord', 'entity' => 'Producto', 'set' => [['field' => 'name', 'value' => 'cascade']]],
        ]);

        $this->dataAccess->update('Venta', $ids['venta'], ['estado' => 'Pagada'], $this->camila);
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM xplaya_salida'));
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM xplaya_producto WHERE name = 'cascade'"), 'the rule on exits fired for the exit another rule created');
    }

    public function test_a_rule_adjusting_a_number_triggers_the_rules_of_that_record(): void
    {
        $ids = $this->seedSale();
        $this->addPaidSaleRule();
        $this->addRule('low-stock', 'Producto', 'afterUpdate', [
            ['field' => 'stock', 'operator' => 'changed'],
        ], [
            ['type' => 'createRecord', 'entity' => 'Salida', 'set' => [['field' => 'name', 'value' => 'aviso']]],
        ]);

        $this->dataAccess->update('Venta', $ids['venta'], ['estado' => 'Pagada'], $this->camila);

        self::assertSame(2, $this->rows("SELECT COUNT(*) FROM xplaya_salida WHERE name = 'aviso'"), 'one per adjusted product');
    }

    public function test_two_rules_that_start_each_other_stop_instead_of_looping(): void
    {
        $ids = $this->seedSale();
        $this->addRule('a', 'Venta', 'afterUpdate', [['field' => 'estado', 'operator' => 'changed']], [
            ['type' => 'updateRecord', 'set' => [['field' => 'name', 'value' => 'tocada']]],
        ]);

        // The rule updates its own record: it must not start itself again.
        $this->dataAccess->update('Venta', $ids['venta'], ['estado' => 'Pagada'], $this->camila);

        self::assertSame('tocada', $this->connection->fetchOne('SELECT name FROM xplaya_venta WHERE id = ?', [$ids['venta']]));
    }

    public function test_an_entity_without_rules_saves_exactly_as_before(): void
    {
        $id = $this->dataAccess->create('Producto', ['name' => 'Sin reglas', 'stock' => 1], $this->camila);
        $this->dataAccess->update('Producto', $id, ['stock' => 2], $this->camila);
        $this->dataAccess->delete('Producto', $id, $this->camila);

        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM xplaya_automation_run'));
        self::assertSame(1, $this->rows('SELECT deleted FROM xplaya_producto WHERE id = ?', [$id]));
    }

    // ------------------------------------------------------------------
    // DataAccess::adjustNumeric(): the engine's write path for numbers
    // ------------------------------------------------------------------

    public function test_adjust_numeric_changes_the_number_and_records_who_did_it(): void
    {
        $id = $this->dataAccess->create('Producto', ['name' => 'Pan', 'stock' => 10], $this->camila);

        $this->adjuster->adjustNumeric('Producto', $id, 'stock', '-4', $this->camila);

        self::assertEqualsWithDelta(6.0, $this->stock($id), 0.0001);
        self::assertSame('user-camila', $this->connection->fetchOne('SELECT modified_by_id FROM xplaya_producto WHERE id = ?', [$id]));
    }

    public function test_adjust_numeric_needs_edit_access_to_the_record(): void
    {
        $id = $this->dataAccess->create('Producto', ['name' => 'Pan', 'stock' => 10], $this->camila);
        $nobody = new UserContext('user-nobody', [], [], UserType::Regular);

        $this->expectException(AccessDeniedException::class);
        $this->adjuster->adjustNumeric('Producto', $id, 'stock', '1', $nobody);
    }

    public function test_adjust_numeric_refuses_a_field_that_is_not_a_number(): void
    {
        $id = $this->dataAccess->create('Producto', ['name' => 'Pan', 'stock' => 10], $this->camila);

        $this->expectException(\InvalidArgumentException::class);
        $this->adjuster->adjustNumeric('Producto', $id, 'name', '1', $this->camila);
    }

    public function test_adjust_numeric_refuses_a_field_that_does_not_exist(): void
    {
        $id = $this->dataAccess->create('Producto', ['name' => 'Pan', 'stock' => 10], $this->camila);

        $this->expectException(FieldNotAllowedException::class);
        $this->adjuster->adjustNumeric('Producto', $id, 'noExiste', '1', $this->camila);
    }

    public function test_adjust_numeric_keeps_the_entitys_computed_fields_in_step(): void
    {
        $this->synchronizer->setEntityFormula('Producto', 'doble: stock * 2');
        $id = $this->dataAccess->create('Producto', ['name' => 'Pan', 'stock' => 10], $this->camila);
        self::assertEqualsWithDelta(20.0, (float) $this->connection->fetchOne('SELECT doble FROM xplaya_producto WHERE id = ?', [$id]), 0.0001);

        $this->adjuster->adjustNumeric('Producto', $id, 'stock', '-4', $this->camila);

        self::assertEqualsWithDelta(12.0, (float) $this->connection->fetchOne('SELECT doble FROM xplaya_producto WHERE id = ?', [$id]), 0.0001, 'the formula ran again on the adjusted value');
    }
}
