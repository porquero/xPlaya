<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Automation\InvalidAutomationRuleException;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\AutomationAdministrator;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * The administrator against the real schema: the fields and relations an
 * administrator creates with the Entity Manager are the ones a rule may use,
 * and a rule saved through it really runs.
 */
final class AutomationAdministratorTest extends KernelTestCase
{
    private Connection $connection;
    private DataAccessInterface $dataAccess;
    private AutomationAdministrator $admin;
    private SchemaSynchronizer $synchronizer;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->dataAccess = $container->get(DataAccessInterface::class);
        $this->admin = $container->get('test.xplaya.automation_administrator');
        $this->synchronizer = $container->get('test.xplaya.schema_synchronizer');

        $this->reloadFixtures();
        // The system ships a base rule; these tests count only their own.
        $this->connection->executeStatement('DELETE FROM xplaya_automation_rule');

        $s = $this->synchronizer;
        $s->createEntity('Producto', 'producto');
        $s->addField('Producto', 'stock', 'stock', FieldType::Decimal, nullable: true);
        $s->createEntity('Venta', 'venta');
        $s->addField('Venta', 'estado', 'estado', FieldType::String, nullable: true);
        $s->createEntity('Linea', 'linea');
        $s->addField('Linea', 'cantidad', 'cantidad', FieldType::Decimal, nullable: true);
        $s->createRelation('Linea', 'Venta', 'venta', 'lineas', 'venta_id');
        $s->createRelation('Linea', 'Producto', 'producto', 'lineas', 'producto_id');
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

    /** @return array<int, array<string, mixed>> */
    private function takeStockOff(): array
    {
        return [['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
            ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'stock', 'by' => '-cantidad'],
        ]]];
    }

    public function test_a_rule_over_entities_made_with_the_entity_manager_is_accepted_and_runs(): void
    {
        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        $this->admin->create(
            'Venta pagada rebaja stock',
            'Venta',
            'afterUpdate',
            'atomic',
            [['field' => 'estado', 'operator' => 'equals', 'value' => 'Pagada'], ['field' => 'estado', 'operator' => 'changed']],
            $this->takeStockOff(),
        );

        $product = $this->dataAccess->create('Producto', ['name' => 'Pan', 'stock' => 10], $camila);
        $sale = $this->dataAccess->create('Venta', ['name' => 'V1', 'estado' => 'Borrador'], $camila);
        $this->dataAccess->create('Linea', ['name' => 'L1', 'cantidad' => 4, 'ventaId' => $sale, 'productoId' => $product], $camila);

        $this->dataAccess->update('Venta', $sale, ['estado' => 'Pagada'], $camila);

        self::assertEqualsWithDelta(6.0, (float) $this->connection->fetchOne('SELECT stock FROM xplaya_producto WHERE id = ?', [$product]), 0.0001);
    }

    public function test_the_relations_and_fields_a_rule_names_must_exist_in_the_real_schema(): void
    {
        try {
            $this->admin->create('Rota', 'Venta', 'afterUpdate', 'atomic', [], [
                ['type' => 'forEachRelated', 'relation' => 'lineas', 'actions' => [
                    ['type' => 'adjustField', 'relation' => 'producto', 'field' => 'existencias', 'by' => '-cantidad'],
                ]],
            ]);
            self::fail('the rule names a field Producto does not have');
        } catch (InvalidAutomationRuleException $e) {
            self::assertSame(['actions[0].actions[0].field: "existencias" no es un campo de Producto.'], $e->issues);
        }

        self::assertSame([], $this->admin->all());
    }

    public function test_a_field_that_was_deleted_after_the_rule_was_saved_stops_the_rule_from_being_switched_on(): void
    {
        $id = $this->admin->create('Rebaja', 'Venta', 'afterUpdate', 'atomic', [], $this->takeStockOff());
        $this->admin->setActive($id, false);

        $this->synchronizer->deleteField('Producto', 'stock');

        $this->expectException(InvalidAutomationRuleException::class);
        $this->admin->setActive($id, true);
    }
}
