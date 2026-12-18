<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\AutomationRuleGatewayInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SchemaSynchronizer;

/** A total on the parent kept right by the lines: save, edit and delete of a line. */
final class SumToParentTest extends KernelTestCase
{
    private Connection $connection;
    private DataAccessInterface $dataAccess;
    private UserContext $camila;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->connection = $container->get('test.xplaya.connection');
        $this->dataAccess = $container->get(DataAccessInterface::class);
        $rules = $container->get(AutomationRuleGatewayInterface::class);
        /** @var SchemaSynchronizer $s */
        $s = $container->get('test.xplaya.schema_synchronizer');
        $database = dirname(__DIR__, 3) . '/database';

        foreach (['schema.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql);
            if ($file === 'schema.sql') {
                foreach ($this->connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $this->connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }
            $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? '';
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                $this->connection->executeStatement($statement);
            }
        }
        $container->get(EntityMetaProviderInterface::class)->invalidate();
        $this->connection->executeStatement('DELETE FROM xplaya_automation_rule');

        $s->createEntity('Orden', 'orden');
        $s->addField('Orden', 'subTotal', 'sub_total', FieldType::Decimal, nullable: true);
        $s->createEntity('Item', 'item');
        $s->addField('Item', 'total', 'total', FieldType::Decimal, nullable: true);
        $s->createRelation('Item', 'Orden', 'orden', 'items', 'orden_id');

        $action = [['type' => 'sumToParent', 'relation' => 'orden', 'source' => 'total', 'field' => 'subTotal']];
        $rules->insert('sum-save', 'Subtotal al guardar', 'Item', 'afterCreateOrUpdate', 'atomic', true, [], $action, 'manual', 0);
        $rules->insert('sum-delete', 'Subtotal al borrar', 'Item', 'afterDelete', 'atomic', true, [], $action, 'manual', 0);

        $this->camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
    }

    private function subTotal(string $orden): float
    {
        return (float) $this->dataAccess->find('Orden', $orden, $this->camila)['subTotal'];
    }

    public function test_the_parent_total_follows_create_edit_and_delete_of_its_lines(): void
    {
        $orden = $this->dataAccess->create('Orden', ['name' => 'OC'], $this->camila);
        $otra = $this->dataAccess->create('Orden', ['name' => 'Otra'], $this->camila);

        $a = $this->dataAccess->create('Item', ['name' => 'A', 'total' => 100, 'ordenId' => $orden], $this->camila);
        $b = $this->dataAccess->create('Item', ['name' => 'B', 'total' => 50, 'ordenId' => $orden], $this->camila);
        $this->dataAccess->create('Item', ['name' => 'C', 'total' => 7, 'ordenId' => $otra], $this->camila);
        self::assertSame(150.0, $this->subTotal($orden));
        self::assertSame(7.0, $this->subTotal($otra));

        $this->dataAccess->update('Item', $a, ['total' => 120], $this->camila);
        self::assertSame(170.0, $this->subTotal($orden));

        $this->dataAccess->delete('Item', $b, $this->camila);
        self::assertSame(120.0, $this->subTotal($orden));
        self::assertSame(7.0, $this->subTotal($otra));
    }
}
