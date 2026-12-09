<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\AutomationRuleGatewayInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\MatrixColumn;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;

/**
 * An action matrix driven by automation rules: a rule offers the actions and
 * writes one cell of one action, by its code.
 */
final class AutomationActionMatrixTest extends KernelTestCase
{
    private DataAccessInterface $dataAccess;
    private AutomationRuleGatewayInterface $rules;
    private UserContext $camila;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        /** @var Connection $connection */
        $connection = $container->get('test.xplaya.connection');
        $this->dataAccess = $container->get(DataAccessInterface::class);
        $this->rules = $container->get(AutomationRuleGatewayInterface::class);

        $database = dirname(__DIR__, 3) . '/database';
        foreach (['schema.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql);
            if ($file === 'schema.sql') {
                foreach ($connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }
            $sql = preg_replace('/--.*$/m', '', $sql) ?? '';
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                $connection->executeStatement($statement);
            }
        }

        $synchronizer = $container->get('test.xplaya.schema_synchronizer');
        $synchronizer->createEntity('Pedido', 'pedido');
        $synchronizer->addField('Pedido', 'estado', 'estado', FieldType::String, nullable: true);
        $synchronizer->addField('Pedido', 'acciones', 'acciones', FieldType::Matrix, nullable: true, matrixColumns: MatrixColumn::parseLines('valor,Valor,numero'), matrixActions: true);

        $this->camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
    }

    public function test_a_rule_offers_the_actions_and_sets_one_cell_by_action_code(): void
    {
        $this->rules->insert('offer', 'Ofrecer', 'Pedido', 'afterCreateOrUpdate', 'atomic', true, [
            ['field' => 'estado', 'operator' => 'equals', 'value' => 'Nuevo'],
            ['field' => 'estado', 'operator' => 'changed'],
        ], [
            ['type' => 'updateRecord', 'set' => [['field' => 'acciones', 'value' => ['aprobar', 'rechazar']]]],
            ['type' => 'updateRecord', 'set' => [['field' => 'acciones.aprobar.valor', 'value' => 15]]],
        ], 'manual', 0);

        $id = $this->dataAccess->create('Pedido', ['name' => 'P1', 'estado' => 'Nuevo'], $this->camila);

        $rows = $this->dataAccess->find('Pedido', $id, $this->camila)['acciones'];
        self::assertSame(['aprobar', 'rechazar'], array_column($rows, 'codigo'));
        self::assertEquals(15, $rows[0]['valor']);
        self::assertNull($rows[1]['valor']);
    }
}
