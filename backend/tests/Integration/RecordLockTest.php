<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\AutomationRuleGatewayInterface;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\SystemActorProviderInterface;
use Xplaya\Core\Access\Exception\RecordLockedException;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\UserContext;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Xplaya\Core\Admin\SchemaSynchronizer;
use Xplaya\Core\Security\Human\XplayaUser;

/**
 * Record lock: the lockRecord/unlockRecord actions switch a record's locked
 * state; while it is on, people cannot edit or delete it, but rules (running
 * as the system) still can.
 */
final class RecordLockTest extends KernelTestCase
{
    private Connection $connection;
    private DataAccessInterface $dataAccess;
    private AutomationRuleGatewayInterface $rules;
    private SchemaSynchronizer $synchronizer;
    private UserContext $camila;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->dataAccess = $container->get(DataAccessInterface::class);
        $this->rules = $container->get(AutomationRuleGatewayInterface::class);
        $this->synchronizer = $container->get('test.xplaya.schema_synchronizer');

        $this->reloadFixtures();

        $this->synchronizer->createEntity('Venta', 'venta');
        $this->synchronizer->addField('Venta', 'estado', 'estado', FieldType::String, nullable: true);
        $this->synchronizer->createEntity('Linea', 'linea');
        $this->synchronizer->createRelation('Linea', 'Venta', 'venta', 'lineas', 'venta_id');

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

    /** @param array<int, array<string, mixed>> $conditions @param array<int, array<string, mixed>> $actions */
    private function addRule(string $id, string $entity, array $conditions, array $actions): void
    {
        $this->rules->insert($id, "Regla {$id}", $entity, 'afterCreateOrUpdate', 'atomic', true, $conditions, $actions, 'manual', 0);
    }

    private function closeRule(): void
    {
        $this->addRule('lock', 'Venta', [['field' => 'estado', 'operator' => 'equals', 'value' => 'Cerrada']], [['type' => 'lockRecord']]);
        $this->addRule('unlock', 'Venta', [['field' => 'estado', 'operator' => 'equals', 'value' => 'Reabierta']], [['type' => 'unlockRecord']]);
    }

    public function test_a_rule_locks_the_record_and_people_can_no_longer_edit_or_delete_it(): void
    {
        $this->closeRule();
        $id = $this->dataAccess->create('Venta', ['name' => 'V1', 'estado' => 'Abierta'], $this->camila);
        self::assertFalse($this->dataAccess->isLocked('Venta', $id, $this->camila));

        $this->dataAccess->update('Venta', $id, ['estado' => 'Cerrada'], $this->camila);
        self::assertTrue($this->dataAccess->isLocked('Venta', $id, $this->camila));
        self::assertSame([$id], $this->dataAccess->lockedIds('Venta', [$id, 'otro']));

        try {
            $this->dataAccess->update('Venta', $id, ['name' => 'Nuevo'], $this->camila);
            self::fail('a locked record must refuse edits');
        } catch (RecordLockedException) {
        }

        try {
            $this->dataAccess->delete('Venta', $id, $this->camila);
            self::fail('a locked record must refuse deletion');
        } catch (RecordLockedException) {
        }

        self::assertSame('V1', $this->connection->fetchOne('SELECT name FROM xplaya_venta WHERE id = ?', [$id]));
    }

    public function test_the_system_actor_can_still_write_and_unlock_a_locked_record(): void
    {
        $this->closeRule();
        $id = $this->dataAccess->create('Venta', ['name' => 'V1', 'estado' => 'Abierta'], $this->camila);
        $this->dataAccess->update('Venta', $id, ['estado' => 'Cerrada'], $this->camila);

        $system = self::getContainer()->get(SystemActorProviderInterface::class)->actor();
        $this->dataAccess->update('Venta', $id, ['name' => 'Ajustada por regla'], $system);
        self::assertSame('Ajustada por regla', $this->connection->fetchOne('SELECT name FROM xplaya_venta WHERE id = ?', [$id]));

        $this->dataAccess->setLocked('Venta', $id, false, $system);
        self::assertFalse($this->dataAccess->isLocked('Venta', $id, $this->camila));
        $this->dataAccess->update('Venta', $id, ['name' => 'Editable otra vez'], $this->camila);
    }

    public function test_unlocking_by_rule_lets_people_edit_again(): void
    {
        $this->closeRule();
        $id = $this->dataAccess->create('Venta', ['name' => 'V1', 'estado' => 'Abierta'], $this->camila);
        $this->dataAccess->update('Venta', $id, ['estado' => 'Cerrada'], $this->camila);

        // The record is locked, so a person cannot reopen it; the rule that
        // unlocks fires from a system write.
        $system = self::getContainer()->get(SystemActorProviderInterface::class)->actor();
        $this->dataAccess->update('Venta', $id, ['estado' => 'Reabierta'], $system);

        self::assertFalse($this->dataAccess->isLocked('Venta', $id, $this->camila));
        $this->dataAccess->update('Venta', $id, ['name' => 'Libre'], $this->camila);
    }

    public function test_a_rule_can_lock_the_parent_through_a_relation(): void
    {
        $this->addRule('lockParent', 'Linea', [['field' => 'name', 'operator' => 'equals', 'value' => 'cerrar']], [['type' => 'lockRecord', 'relation' => 'venta']]);
        $venta = $this->dataAccess->create('Venta', ['name' => 'V1', 'estado' => 'Abierta'], $this->camila);
        $this->dataAccess->create('Linea', ['name' => 'cerrar', 'ventaId' => $venta], $this->camila);

        self::assertTrue($this->dataAccess->isLocked('Venta', $venta, $this->camila));
    }

    public function test_a_lock_action_on_a_missing_relation_is_rejected_when_the_rule_is_saved(): void
    {
        $this->expectException(\Throwable::class);
        $admin = self::getContainer()->get('test.xplaya.automation_administrator');
        $admin->create('Mala', 'Venta', 'afterCreateOrUpdate', 'atomic', [], [['type' => 'lockRecord', 'relation' => 'noExiste']]);
    }

    private function actAs(array $roles, bool $isAdmin = false): void
    {
        $user = new XplayaUser('user-x', 'X', 'x@example.com', null, $roles, [], $isAdmin);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    public function test_a_role_with_the_global_permission_can_lock_without_being_an_administrator(): void
    {
        $this->connection->executeStatement("INSERT INTO xplaya_role_permission_global (role_id, permission, value) VALUES ('role-sales-rep', 'lockRecord', 'yes')");
        $this->actAs(['role-sales-rep']);

        self::assertTrue(self::getContainer()->get('test.xplaya.record_lock_access')->canLock());
    }

    public function test_an_administrator_can_lock_without_the_permission_and_others_cannot(): void
    {
        $access = self::getContainer()->get('test.xplaya.record_lock_access');

        $this->actAs(['role-finance'], true);
        self::assertTrue($access->canLock());

        $this->actAs(['role-finance']);
        self::assertFalse($access->canLock());
    }

    public function test_refuses_to_lock_without_the_permission(): void
    {
        $this->actAs(['role-sales-rep']);

        $this->expectException(AccessDeniedException::class);
        self::getContainer()->get('test.xplaya.record_lock_access')->assertCanLock();
    }
}
