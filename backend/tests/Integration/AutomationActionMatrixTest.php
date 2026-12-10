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
        $synchronizer->addField('Pedido', 'actions', 'actions', FieldType::Matrix, nullable: true, matrixColumns: MatrixColumn::parseLines("color,Color\nvalue,Valor,numero"), matrixActions: true);
        $synchronizer->addField('Pedido', 'discount', 'discount', FieldType::Decimal, nullable: true);

        $this->camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
    }

    public function test_a_rule_offers_the_actions_and_sets_one_cell_by_action_code(): void
    {
        $this->rules->insert('offer', 'Ofrecer', 'Pedido', 'afterCreateOrUpdate', 'atomic', true, [
            ['field' => 'estado', 'operator' => 'equals', 'value' => 'Nuevo'],
            ['field' => 'estado', 'operator' => 'changed'],
        ], [
            ['type' => 'updateRecord', 'set' => [['field' => 'actions', 'value' => ['approve', 'reject']]]],
            ['type' => 'updateRecord', 'set' => [['field' => 'actions.approve.value', 'value' => 15]]],
        ], 'manual', 0);

        $id = $this->dataAccess->create('Pedido', ['name' => 'P1', 'estado' => 'Nuevo'], $this->camila);

        $rows = $this->dataAccess->find('Pedido', $id, $this->camila)['actions'];
        self::assertSame(['approve', 'reject'], array_column($rows, 'code'));
        self::assertEquals(15, $rows[0]['value']);
        self::assertNull($rows[1]['value']);
    }

    public function test_offers_actions_with_a_pending_value_on_create_and_refreshes_it_on_update(): void
    {
        $this->rules->insert('offer', 'Ofrecer', 'Pedido', 'afterCreate', 'atomic', true, [
            ['field' => 'discount', 'operator' => 'notEmpty'],
        ], [
            ['type' => 'updateRecord', 'set' => [['field' => 'actions', 'value' => ['approve', 'reject']]]],
            ['type' => 'updateRecord', 'set' => [
                ['field' => 'actions.approve.color', 'value' => '#2fb344'],
                ['field' => 'actions.reject.color', 'value' => '#d63939'],
                ['field' => 'actions.approve.value', 'formula' => 'discount'],
            ]],
        ], 'manual', 0);
        $this->rules->insert('refresh', 'Actualizar', 'Pedido', 'afterUpdate', 'atomic', true, [
            ['field' => 'discount', 'operator' => 'changed'],
            ['field' => 'actions', 'operator' => 'notEmpty'],
        ], [
            ['type' => 'updateRecord', 'set' => [['field' => 'actions.approve.value', 'formula' => 'discount']]],
        ], 'manual', 0);

        $id = $this->dataAccess->create('Pedido', ['name' => 'P1', 'discount' => '15'], $this->camila);
        $rows = $this->dataAccess->find('Pedido', $id, $this->camila)['actions'];
        self::assertSame(['approve', 'reject'], array_column($rows, 'code'));
        self::assertSame(['#2fb344', '#d63939'], array_column($rows, 'color'));
        self::assertEquals(15, $rows[0]['value']);

        $this->dataAccess->update('Pedido', $id, ['discount' => '20'], $this->camila);
        self::assertEquals(20, $this->dataAccess->find('Pedido', $id, $this->camila)['actions'][0]['value']);
    }

    public function test_a_rule_reacts_to_the_chosen_action_and_reads_its_cells(): void
    {
        $this->rules->insert('offer', 'Ofrecer', 'Pedido', 'afterCreate', 'atomic', true, [
            ['field' => 'discount', 'operator' => 'notEmpty'],
        ], [
            ['type' => 'updateRecord', 'set' => [['field' => 'actions', 'value' => ['approve', 'reject']]]],
            ['type' => 'updateRecord', 'set' => [['field' => 'actions.approve.value', 'formula' => 'discount']]],
        ], 'manual', 0);
        $this->rules->insert('approved', 'Aprobado', 'Pedido', 'afterUpdate', 'atomic', true, [
            ['operator' => 'formula', 'expression' => "chosenAction(actions) == 'approve'"],
            ['field' => 'actions', 'operator' => 'changed'],
        ], [
            ['type' => 'updateRecord', 'set' => [['field' => 'estado', 'formula' => "'Aprobado: ' ~ actionCell(actions, 'approve', 'value')"]]],
        ], 'manual', 0);

        $id = $this->dataAccess->create('Pedido', ['name' => 'P1', 'discount' => '15'], $this->camila);
        self::assertNull($this->dataAccess->find('Pedido', $id, $this->camila)['estado']);

        $rows = $this->dataAccess->find('Pedido', $id, $this->camila)['actions'];
        $this->dataAccess->update('Pedido', $id, ['actions' => \Xplaya\Core\Access\MatrixValue::withSelected($rows, 'approve')], $this->camila);

        self::assertSame('Aprobado: 15', $this->dataAccess->find('Pedido', $id, $this->camila)['estado']);
    }

    public function test_the_plan_flow_works_with_json_text_and_numbers_written_as_text(): void
    {
        $this->rules->insert('offer', 'Ofrecer', 'Pedido', 'afterCreate', 'atomic', true, [
            ['operator' => 'formula', 'expression' => 'discount > 10'],
            ['field' => 'actions', 'operator' => 'empty'],
        ], [
            ['type' => 'updateRecord', 'set' => [['field' => 'actions', 'value' => '["accept","reject"]']]],
            ['type' => 'updateRecord', 'set' => [['field' => 'actions.accept.value', 'formula' => 'discount']]],
            ['type' => 'updateRecord', 'set' => [['field' => 'discount', 'value' => '0']]],
        ], 'manual', 0);
        $this->rules->insert('accepted', 'Aceptar', 'Pedido', 'afterUpdate', 'atomic', true, [
            ['field' => 'actions', 'operator' => 'changed'],
            ['operator' => 'formula', 'expression' => "chosenAction(actions) == 'accept'"],
        ], [
            ['type' => 'updateRecord', 'set' => [['field' => 'discount', 'formula' => "actionCell(actions, 'accept', 'value')"]]],
        ], 'manual', 0);

        $id = $this->dataAccess->create('Pedido', ['name' => 'P1', 'discount' => '15'], $this->camila);
        $row = $this->dataAccess->find('Pedido', $id, $this->camila);
        self::assertEquals(0, $row['discount']);
        self::assertSame(['accept', 'reject'], array_column($row['actions'], 'code'));

        $this->dataAccess->update('Pedido', $id, ['actions' => \Xplaya\Core\Access\MatrixValue::withSelected($row['actions'], 'accept')], $this->camila);
        self::assertEquals(15, $this->dataAccess->find('Pedido', $id, $this->camila)['discount']);
    }

    public function test_a_button_title_is_stored_and_must_stay_short(): void
    {
        $this->synchronizer()->addField('Pedido', 'withTitle', 'with_title', FieldType::Matrix, nullable: true, matrixColumns: MatrixColumn::withActionDefaults([]), matrixActions: true);
        $id = $this->dataAccess->create('Pedido', ['name' => 'P1'], $this->camila);
        $rows = [['code' => 'accept', 'label' => 'Aceptar', 'selected' => false, 'color' => '#2fb344', 'title' => 'Solicitado 15% de descuento']];
        $this->dataAccess->update('Pedido', $id, ['withTitle' => $rows], $this->camila);
        self::assertSame('Solicitado 15% de descuento', $this->dataAccess->find('Pedido', $id, $this->camila)['withTitle'][0]['title']);

        $rows[0]['title'] = str_repeat('x', 201);
        $this->expectException(\Xplaya\Core\Access\Exception\InvalidMatrixValueException::class);
        $this->dataAccess->update('Pedido', $id, ['withTitle' => $rows], $this->camila);
    }

    private function synchronizer(): \Xplaya\Core\Admin\SchemaSynchronizer
    {
        return self::getContainer()->get('test.xplaya.schema_synchronizer');
    }
}
