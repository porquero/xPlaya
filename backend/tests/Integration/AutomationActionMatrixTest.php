<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Xplaya\Core\Access\MatrixValue;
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
    private UserContext $admin;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        /** @var Connection $connection */
        $connection = $container->get('test.xplaya.connection');
        $this->connection = $connection;
        $this->dataAccess = $container->get(DataAccessInterface::class);
        $this->rules = $container->get(AutomationRuleGatewayInterface::class);

        $database = dirname(__DIR__, 3) . '/database';
        foreach (['schema.sql', 'seed_base.sql', 'seed_demo.sql'] as $file) {
            $sql = file_get_contents($database . '/' . $file);
            self::assertIsString($sql);
            if ($file === 'schema.sql') {
                foreach ($connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }
            foreach ((new \Xplaya\Core\Access\Migration\SqlStatementSplitter())->split($sql) as $statement) {
                $connection->executeStatement($statement);
            }
        }

        $synchronizer = $container->get('test.xplaya.schema_synchronizer');
        $synchronizer->createEntity('Pedido', 'pedido');
        $synchronizer->addField('Pedido', 'estado', 'estado', FieldType::String, nullable: true);
        $synchronizer->addField('Pedido', 'actions', 'actions', FieldType::Matrix, nullable: true, matrixColumns: MatrixColumn::parseLines("color,Color\nvalue,Valor,numero"), matrixActions: true);
        $synchronizer->addField('Pedido', 'discount', 'discount', FieldType::Decimal, nullable: true);

        $this->camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
        $this->admin = new UserContext('user-admin', ['role-admin'], [], UserType::Regular, isPlatformAdmin: true);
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
        $this->dataAccess->update('Pedido', $id, ['actions' => \Xplaya\Core\Access\MatrixValue::withSelected($rows, 'approve')], $this->admin);

        self::assertSame('Aprobado: 15', $this->dataAccess->find('Pedido', $id, $this->camila)['estado']);
    }

    public function test_a_rule_can_reset_the_buttons_so_they_are_offered_again(): void
    {
        $this->rules->insert('offer', 'Ofrecer', 'Pedido', 'afterCreateOrUpdate', 'atomic', true, [
            ['field' => 'actions', 'operator' => 'empty'],
        ], [
            ['type' => 'updateRecord', 'set' => [['field' => 'actions', 'value' => ['generate']]]],
        ], 'manual', 0);
        $this->rules->insert('press', 'Pulsado', 'Pedido', 'afterUpdate', 'atomic', true, [
            ['field' => 'actions', 'operator' => 'changed'],
            ['operator' => 'formula', 'expression' => "chosenAction(actions) == 'generate'"],
        ], [
            ['type' => 'updateRecord', 'set' => [['field' => 'estado', 'formula' => "(estado ?? '') ~ 'x'"]]],
            ['type' => 'updateRecord', 'set' => [['field' => 'actions', 'value' => null]]],
        ], 'manual', 0);

        $id = $this->dataAccess->create('Pedido', ['name' => 'P1'], $this->camila);
        for ($i = 1; $i <= 2; $i++) {
            $rows = $this->dataAccess->find('Pedido', $id, $this->camila)['actions'];
            self::assertSame(['generate'], array_column($rows, 'code'));
            self::assertNull(MatrixValue::selectedCode($rows));

            $this->dataAccess->update('Pedido', $id, ['actions' => MatrixValue::withSelected($rows, 'generate')], $this->admin);
            self::assertSame(str_repeat('x', $i), $this->dataAccess->find('Pedido', $id, $this->camila)['estado']);
        }
    }

    public function test_a_person_still_cannot_undo_an_answer(): void
    {
        $id = $this->dataAccess->create('Pedido', ['name' => 'P1', 'actions' => ['approve']], $this->admin);
        $rows = $this->dataAccess->find('Pedido', $id, $this->admin)['actions'];
        $this->dataAccess->update('Pedido', $id, ['actions' => MatrixValue::withSelected($rows, 'approve')], $this->admin);

        $this->expectException(\Xplaya\Core\Access\Exception\InvalidActionResponseException::class);
        $this->dataAccess->update('Pedido', $id, ['actions' => null], $this->admin);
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

        $this->dataAccess->update('Pedido', $id, ['actions' => \Xplaya\Core\Access\MatrixValue::withSelected($row['actions'], 'accept')], $this->admin);
        self::assertEquals(15, $this->dataAccess->find('Pedido', $id, $this->camila)['discount']);
    }

    public function test_a_button_title_is_stored_and_must_stay_short(): void
    {
        $this->synchronizer()->addField('Pedido', 'withTitle', 'with_title', FieldType::Matrix, nullable: true, matrixColumns: MatrixColumn::withActionDefaults([]), matrixActions: true);
        $id = $this->dataAccess->create('Pedido', ['name' => 'P1'], $this->camila);
        $rows = [['code' => 'accept', 'label' => 'Aceptar', 'selected' => false, 'color' => '#2fb344', 'title' => 'Solicitado 15% de descuento']];
        $this->dataAccess->update('Pedido', $id, ['withTitle' => $rows], $this->admin);
        self::assertSame('Solicitado 15% de descuento', $this->dataAccess->find('Pedido', $id, $this->camila)['withTitle'][0]['title']);

        $rows[0]['title'] = str_repeat('x', 201);
        $this->expectException(\Xplaya\Core\Access\Exception\InvalidMatrixValueException::class);
        $this->dataAccess->update('Pedido', $id, ['withTitle' => $rows], $this->admin);
    }

    private function synchronizer(): \Xplaya\Core\Admin\SchemaSynchronizer
    {
        return self::getContainer()->get('test.xplaya.schema_synchronizer');
    }

    public function test_the_action_answer_permission_lets_a_reader_press_buttons_without_editing(): void
    {
        $id = $this->dataAccess->create('Pedido', ['name' => 'P1', 'estado' => 'Nuevo'], $this->camila);
        $rows = [['code' => 'approve', 'label' => 'Aprobar', 'selected' => false, 'color' => null, 'value' => null]];
        $this->dataAccess->update('Pedido', $id, ['actions' => $rows], $this->admin);

        $this->connection->executeStatement("INSERT INTO xplaya_role (id, name, description, is_synthetic, grants_full_entity_access) VALUES ('role-reader', 'Reader', 'x', 0, 0)");
        $this->connection->executeStatement("INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level, created_at, modified_at, deleted) VALUES ('role-reader', 'Pedido', 'read', 'all', NOW(), NOW(), 0)");
        $reader = new UserContext('user-reader', ['role-reader'], [], UserType::Regular);
        $this->connection->executeStatement("INSERT INTO xplaya_role (id, name, description, is_synthetic, grants_full_entity_access) VALUES ('role-answerer', 'Answerer', 'x', 0, 0)");
        $this->connection->executeStatement("INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level, created_at, modified_at, deleted) VALUES ('role-answerer', 'Pedido', 'read', 'all', NOW(), NOW(), 0)");
        $this->connection->executeStatement("INSERT INTO xplaya_role_permission_global (role_id, permission, value) VALUES ('role-answerer', 'actionAnswer', 'yes')");
        $answerer = new UserContext('user-answerer', ['role-answerer'], [], UserType::Regular);

        $answer = MatrixValue::withSelected(MatrixValue::decode($this->dataAccess->find('Pedido', $id, $reader)['actions']), 'approve');

        // Even someone who can edit everything cannot answer without the permission.
        $this->connection->executeStatement("INSERT INTO xplaya_role (id, name, description, is_synthetic, grants_full_entity_access) VALUES ('role-editor', 'Editor', 'x', 0, 0)");
        foreach (['read', 'edit'] as $action) {
            $this->connection->executeStatement("INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level, created_at, modified_at, deleted) VALUES ('role-editor', 'Pedido', '{$action}', 'all', NOW(), NOW(), 0)");
        }
        $editor = new UserContext('user-editor', ['role-editor'], [], UserType::Regular);
        try {
            $this->dataAccess->update('Pedido', $id, ['actions' => $answer], $editor);
            self::fail('an editor without actionAnswer must not answer');
        } catch (\Xplaya\Core\Access\Exception\AccessException) {
            self::assertTrue(true);
        }

        // Without the role permission the reader cannot answer, either way.
        try {
            $this->dataAccess->answerAction('Pedido', $id, ['actions' => $answer], $reader);
            self::fail('answerAction should need the role permission');
        } catch (\Xplaya\Core\Access\Exception\AccessException) {
            self::assertTrue(true);
        }

        // Other fields stay off limits: this is not an edit permission.
        try {
            $this->dataAccess->answerAction('Pedido', $id, ['estado' => 'Hackeado'], $answerer);
            self::fail('only the action fields may be written');
        } catch (\Xplaya\Core\Access\Exception\AccessException) {
            self::assertTrue(true);
        }

        $this->dataAccess->answerAction('Pedido', $id, ['actions' => $answer], $answerer);
        self::assertSame('approve', MatrixValue::selectedCode(MatrixValue::decode($this->dataAccess->find('Pedido', $id, $this->camila)['actions'])));
        self::assertSame('Nuevo', $this->dataAccess->find('Pedido', $id, $this->camila)['estado']);
    }

    /** @return array{0: string, 1: UserContext, 2: UserContext, 3: UserContext} the record, a manager, a user named in the rule and someone else */
    private function offeredWith(array $answerBy): array
    {
        $this->connection->executeStatement("INSERT INTO xplaya_role (id, name, description, is_synthetic, grants_full_entity_access) VALUES ('role-manager', 'Manager', 'x', 0, 0)");
        $this->connection->executeStatement("INSERT INTO xplaya_role (id, name, description, is_synthetic, grants_full_entity_access) VALUES ('role-clerk', 'Clerk', 'x', 0, 0)");
        foreach (['role-manager', 'role-clerk'] as $role) {
            $this->connection->executeStatement("INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level, created_at, modified_at, deleted) VALUES ('{$role}', 'Pedido', 'read', 'all', NOW(), NOW(), 0)");
        }
        $action = ['type' => 'updateRecord', 'set' => [['field' => 'actions', 'value' => ['approve', 'reject']]]];
        if ($answerBy !== []) {
            $action['answerBy'] = $answerBy;
        }
        $this->rules->insert('offer', 'Ofrecer', 'Pedido', 'afterCreate', 'atomic', true, [], [$action], 'manual', 0);

        $id = $this->dataAccess->create('Pedido', ['name' => 'P1', 'estado' => 'Nuevo'], $this->camila);

        return [
            $id,
            new UserContext('user-manager', ['role-manager'], [], UserType::Regular),
            new UserContext('user-named', ['role-clerk'], [], UserType::Regular),
            new UserContext('user-other', ['role-clerk'], [], UserType::Regular),
        ];
    }

    private function answers(string $id, UserContext $who): bool
    {
        $rows = MatrixValue::decode($this->dataAccess->find('Pedido', $id, $who)['actions']);
        try {
            $this->dataAccess->answerAction('Pedido', $id, ['actions' => MatrixValue::withSelected($rows, 'approve')], $who);

            return true;
        } catch (\Xplaya\Core\Access\Exception\AccessException) {
            return false;
        }
    }

    public function test_buttons_are_offered_to_administrators_only_unless_the_rule_says_otherwise(): void
    {
        [$id, $manager] = $this->offeredWith([]);

        self::assertSame(['admins', 'admins'], array_column($this->dataAccess->find('Pedido', $id, $this->admin)['actions'], 'who'));
        self::assertFalse($this->answers($id, $manager));
        self::assertTrue($this->answers($id, $this->admin));
    }

    public function test_a_rule_can_open_the_buttons_to_a_role_and_to_named_users(): void
    {
        [$id, $manager, , $other] = $this->offeredWith(['roles' => ['role-manager'], 'users' => ['user-named']]);

        self::assertSame('role:role-manager,user:user-named', $this->dataAccess->find('Pedido', $id, $this->admin)['actions'][0]['who']);
        self::assertFalse($this->answers($id, $other));
        self::assertTrue($this->answers($id, $manager));
    }

    public function test_a_named_user_can_answer_and_everyone_can_when_the_rule_says_all(): void
    {
        [$id, , $named, $other] = $this->offeredWith(['users' => ['user-named']]);
        self::assertFalse($this->answers($id, $other));
        self::assertTrue($this->answers($id, $named));
    }

    public function test_all_opens_the_buttons_to_anyone_who_can_read_the_record(): void
    {
        [$id, , , $other] = $this->offeredWith(['all' => true]);
        self::assertTrue($this->answers($id, $other));
    }

    public function test_the_audience_can_come_from_a_formula_and_never_widens_when_it_finds_nobody(): void
    {
        $this->connection->executeStatement("INSERT INTO xplaya_role (id, name, description, is_synthetic, grants_full_entity_access) VALUES ('role-clerk', 'Clerk', 'x', 0, 0)");
        $this->connection->executeStatement("INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level, created_at, modified_at, deleted) VALUES ('role-clerk', 'Pedido', 'read', 'all', NOW(), NOW(), 0)");
        $this->rules->insert('offer', 'Ofrecer', 'Pedido', 'afterCreate', 'atomic', true, [], [
            ['type' => 'updateRecord', 'answerBy' => ['usersFormula' => 'assignedUserId'], 'set' => [['field' => 'actions', 'value' => ['approve', 'reject']]]],
        ], 'manual', 0);

        // The assigned user must exist.
        $this->connection->executeStatement("INSERT INTO xplaya_user (id, name, email, user_type) VALUES ('user-named', 'Named', 'named@example.com', 'regular')");

        $withOwner = $this->dataAccess->create('Pedido', ['name' => 'P1', 'assignedUserId' => 'user-named'], $this->camila);
        $withoutOwner = $this->dataAccess->create('Pedido', ['name' => 'P2'], $this->camila);
        $named = new UserContext('user-named', ['role-clerk'], [], UserType::Regular);

        self::assertTrue($this->answers($withOwner, $named));
        self::assertFalse($this->answers($withoutOwner, $named));
    }

    public function test_nobody_but_an_administrator_can_change_who_answers(): void
    {
        [$id, , $named] = $this->offeredWith(['users' => ['user-named']]);
        $rows = MatrixValue::decode($this->dataAccess->find('Pedido', $id, $this->admin)['actions']);
        $rows[0]['who'] = 'all';

        $this->connection->executeStatement("INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level, created_at, modified_at, deleted) VALUES ('role-clerk', 'Pedido', 'edit', 'all', NOW(), NOW(), 0)");
        try {
            $this->dataAccess->update('Pedido', $id, ['actions' => $rows], $named);
            self::fail('an editor must not widen the audience');
        } catch (\Xplaya\Core\Access\Exception\AccessException) {
            self::assertTrue(true);
        }
        try {
            $this->dataAccess->answerAction('Pedido', $id, ['actions' => $rows], $named);
            self::fail('an answer must not widen the audience');
        } catch (\Xplaya\Core\Access\Exception\AccessException) {
            self::assertTrue(true);
        }

        $this->dataAccess->update('Pedido', $id, ['actions' => $rows], $this->admin);
        self::assertSame('all', $this->dataAccess->find('Pedido', $id, $this->admin)['actions'][0]['who']);
    }

    public function test_a_button_can_have_its_own_audience(): void
    {
        $this->rules->insert('offer', 'Ofrecer', 'Pedido', 'afterCreate', 'atomic', true, [], [
            ['type' => 'updateRecord', 'answerBy' => ['all' => true], 'set' => [['field' => 'actions', 'value' => ['approve', 'reject']]]],
            ['type' => 'updateRecord', 'set' => [['field' => 'actions.approve.who', 'value' => 'role:role-manager']]],
        ], 'manual', 0);
        $id = $this->dataAccess->create('Pedido', ['name' => 'P1'], $this->camila);

        self::assertSame(['role:role-manager', 'all'], array_column($this->dataAccess->find('Pedido', $id, $this->admin)['actions'], 'who'));
    }
}
