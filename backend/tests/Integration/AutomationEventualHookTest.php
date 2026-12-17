<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Automation\RuleResult;
use Xplaya\Core\Access\Contract\AutomationEngineInterface;
use Xplaya\Core\Access\Contract\AutomationRuleGatewayInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Exception\AutomationRuleException;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * Eventual rules against a real database: they run after the save is
 * confirmed, a failure never undoes the save, each step is its own
 * transaction, and a failed run can be resumed.
 *
 * Same sales-and-stock model as AutomationAtomicHookTest.
 */
final class AutomationEventualHookTest extends KernelTestCase
{
    private Connection $connection;
    private DataAccessInterface $dataAccess;
    private AutomationEngineInterface $engine;
    private AutomationRuleGatewayInterface $rules;
    private SchemaSynchronizer $synchronizer;
    private UserContext $camila;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->dataAccess = $container->get(DataAccessInterface::class);
        $this->engine = $container->get(AutomationEngineInterface::class);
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
    private function addRule(string $id, string $entity, string $event, array $conditions, array $actions, string $mode = 'eventual'): void
    {
        $this->rules->insert($id, "Regla {$id}", $entity, $event, $mode, true, $conditions, $actions, 'manual', 0);
    }

    private function paid(): array
    {
        return [
            ['field' => 'estado', 'operator' => 'equals', 'value' => 'Pagada'],
            ['field' => 'estado', 'operator' => 'changed'],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function paidSaleActions(bool $failAfterAdjusting = false): array
    {
        $perLine = [['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => '-cantidad']];
        if ($failAfterAdjusting) {
            $perLine[] = ['type' => 'updateRecord', 'relation' => 'noExiste', 'set' => [['field' => 'estado', 'value' => 'x']]];
        }

        return [
            ['type' => 'createRecord', 'entity' => 'Salida', 'set' => [
                ['field' => 'ventaId', 'formula' => 'id'],
                ['field' => 'estado', 'value' => 'Activa'],
            ]],
            ['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => $perLine],
        ];
    }

    private function stock(string $productId): float
    {
        return (float) $this->connection->fetchOne('SELECT stock FROM xplaya_producto WHERE id = ?', [$productId]);
    }

    private function rows(string $sql, array $params = []): int
    {
        return (int) $this->connection->fetchOne($sql, $params);
    }

    /** @return array<string, mixed> */
    private function onlyRun(): array
    {
        $runs = $this->connection->fetchAllAssociative('SELECT * FROM xplaya_automation_run');
        self::assertCount(1, $runs);

        return $runs[0];
    }

    public function test_an_eventual_rule_runs_after_the_save_and_logs_it(): void
    {
        $ids = $this->seedSale();
        $this->addRule('pay', 'Venta', 'afterCreateOrUpdate', $this->paid(), $this->paidSaleActions());

        $this->dataAccess->update('Venta', $ids['venta'], ['estado' => 'Pagada'], $this->camila);

        self::assertEqualsWithDelta(7.0, $this->stock($ids['p1']), 0.0001);
        self::assertEqualsWithDelta(0.0, $this->stock($ids['p2']), 0.0001);
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM xplaya_salida'));

        $run = $this->onlyRun();
        self::assertSame(['done', 'eventual', 2], [$run['status'], $run['execution_mode'], (int) $run['current_step']]);
        self::assertNotNull($run['change_snapshot']);
    }

    public function test_an_eventual_failure_never_undoes_the_save_and_never_reaches_the_caller(): void
    {
        $ids = $this->seedSale();
        $this->addRule('pay', 'Venta', 'afterCreateOrUpdate', $this->paid(), $this->paidSaleActions(failAfterAdjusting: true));

        $this->dataAccess->update('Venta', $ids['venta'], ['estado' => 'Pagada'], $this->camila);

        self::assertSame('Pagada', $this->connection->fetchOne('SELECT estado FROM xplaya_venta WHERE id = ?', [$ids['venta']]), 'the sale stays saved');
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM xplaya_salida'), 'step 1 was confirmed on its own');

        $run = $this->onlyRun();
        self::assertSame('failed', $run['status']);
        self::assertSame(2, (int) $run['current_step']);
        self::assertStringContainsString('noExiste', (string) $run['error_message']);
    }

    public function test_a_step_that_fails_halfway_leaves_nothing_of_itself_behind(): void
    {
        $ids = $this->seedSale();
        $this->addRule('pay', 'Venta', 'afterCreateOrUpdate', $this->paid(), $this->paidSaleActions(failAfterAdjusting: true));

        $this->dataAccess->update('Venta', $ids['venta'], ['estado' => 'Pagada'], $this->camila);

        // The first line's product was adjusted before the step failed; the step's transaction undid it.
        self::assertEqualsWithDelta(10.0, $this->stock($ids['p1']), 0.0001);
        self::assertEqualsWithDelta(5.0, $this->stock($ids['p2']), 0.0001);
    }

    public function test_retry_resumes_from_the_failed_step_once_the_rule_is_fixed(): void
    {
        $ids = $this->seedSale();
        $this->addRule('pay', 'Venta', 'afterCreateOrUpdate', $this->paid(), $this->paidSaleActions(failAfterAdjusting: true));
        $this->dataAccess->update('Venta', $ids['venta'], ['estado' => 'Pagada'], $this->camila);
        $runId = (string) $this->onlyRun()['id'];

        $this->rules->update('pay', 'Regla pay', 'afterCreateOrUpdate', 'eventual', true, $this->paid(), $this->paidSaleActions(), 0);
        $result = $this->engine->retry($runId);

        self::assertSame(RuleResult::DONE, $result->status);
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM xplaya_salida'), 'the exit of step 1 was not created again');
        self::assertEqualsWithDelta(7.0, $this->stock($ids['p1']), 0.0001, 'the stock came off exactly once');
        self::assertEqualsWithDelta(0.0, $this->stock($ids['p2']), 0.0001);

        $run = $this->onlyRun();
        self::assertSame('done', $run['status']);
        self::assertNull($run['error_message']);
    }

    public function test_a_finished_run_cannot_be_retried(): void
    {
        $ids = $this->seedSale();
        $this->addRule('pay', 'Venta', 'afterCreateOrUpdate', $this->paid(), $this->paidSaleActions());
        $this->dataAccess->update('Venta', $ids['venta'], ['estado' => 'Pagada'], $this->camila);

        $this->expectException(\InvalidArgumentException::class);
        $this->engine->retry((string) $this->onlyRun()['id']);
    }

    public function test_an_eventual_rule_of_a_deletion_runs_after_the_delete(): void
    {
        $ids = $this->seedSale();
        $this->addRule('on-delete', 'Venta', 'afterDelete', [], [
            ['type' => 'createRecord', 'entity' => 'Producto', 'set' => [['field' => 'name', 'value' => 'huella']]],
        ]);

        $this->dataAccess->delete('Venta', $ids['venta'], $this->camila);

        self::assertSame(1, $this->rows('SELECT deleted FROM xplaya_venta WHERE id = ?', [$ids['venta']]));
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM xplaya_producto WHERE name = 'huella'"));
        self::assertSame('done', $this->onlyRun()['status']);
    }

    public function test_when_an_atomic_rule_fails_the_eventual_ones_never_run(): void
    {
        $ids = $this->seedSale();
        $this->addRule('atomic-broken', 'Venta', 'afterUpdate', [], [
            ['type' => 'updateRecord', 'relation' => 'noExiste', 'set' => [['field' => 'estado', 'value' => 'x']]],
        ], 'atomic');
        $this->addRule('later', 'Venta', 'afterUpdate', [], [
            ['type' => 'createRecord', 'entity' => 'Salida', 'set' => []],
        ]);

        try {
            $this->dataAccess->update('Venta', $ids['venta'], ['estado' => 'Pagada'], $this->camila);
            self::fail('the atomic failure must reach the caller');
        } catch (AutomationRuleException) {
            // expected
        }

        self::assertSame('Borrador', $this->connection->fetchOne('SELECT estado FROM xplaya_venta WHERE id = ?', [$ids['venta']]));
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM xplaya_automation_run'), 'no trace: the save never happened');
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM xplaya_salida'));
    }

    public function test_what_an_eventual_rule_creates_triggers_other_eventual_rules(): void
    {
        $ids = $this->seedSale();
        $this->addRule('pay', 'Venta', 'afterCreateOrUpdate', $this->paid(), $this->paidSaleActions());
        $this->addRule('on-exit', 'Salida', 'afterCreate', [], [
            ['type' => 'createRecord', 'entity' => 'Producto', 'set' => [['field' => 'name', 'value' => 'cascade']]],
        ]);

        $this->dataAccess->update('Venta', $ids['venta'], ['estado' => 'Pagada'], $this->camila);

        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM xplaya_producto WHERE name = 'cascade'"));
        self::assertSame(2, $this->rows('SELECT COUNT(*) FROM xplaya_automation_run'), 'one run per rule that fired');
    }
}
