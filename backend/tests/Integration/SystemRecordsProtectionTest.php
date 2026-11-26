<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\HumanUserGatewayInterface;
use Xplaya\Core\Access\Exception\ProtectedRecordException;
use Xplaya\Core\Access\Permission\Action;
use Xplaya\Core\Access\Permission\GlobalPermission;
use Xplaya\Core\Access\Permission\GlobalPermissionValue;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\SystemRecords;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\PermissionAdministrator;

/**
 * The Sistema user and role are what every automation runs as. Nothing may
 * change or delete them - the generic screens and the API, the user screen's
 * password/teams/roles, the permission screens - or assign the role to someone
 * else. An administrator is exactly who would otherwise be able to.
 */
final class SystemRecordsProtectionTest extends KernelTestCase
{
    private Connection $connection;
    private DataAccessInterface $dataAccess;
    private HumanUserGatewayInterface $humanUsers;
    private PermissionAdministrator $permissions;
    private UserContext $camila;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->dataAccess = $container->get(DataAccessInterface::class);
        $this->humanUsers = $container->get(HumanUserGatewayInterface::class);
        $this->permissions = $container->get('test.xplaya.permission_administrator');

        $this->reloadFixtures();

        // The seeded administrator: role-admin holds every action on every entity.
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

    public function test_only_the_sistema_user_and_role_are_protected(): void
    {
        self::assertTrue(SystemRecords::isProtected('User', 'user-system'));
        self::assertTrue(SystemRecords::isProtected('Role', 'role-system'));
        self::assertFalse(SystemRecords::isProtected('User', 'role-system'), 'an id is protected only for its own entity');
        self::assertFalse(SystemRecords::isProtected('Role', 'role-admin'));
        self::assertFalse(SystemRecords::isProtected('Producto', 'user-system'));
    }

    public function test_an_administrator_cannot_edit_or_delete_the_sistema_user_or_role(): void
    {
        foreach ([['User', 'user-system', ['name' => 'Otro']], ['Role', 'role-system', ['name' => 'Otro']]] as [$type, $id, $changes]) {
            try {
                $this->dataAccess->update($type, $id, $changes, $this->camila);
                self::fail("editing {$type} {$id} must be refused");
            } catch (ProtectedRecordException) {
                self::addToAssertionCount(1);
            }

            try {
                $this->dataAccess->delete($type, $id, $this->camila);
                self::fail("deleting {$type} {$id} must be refused");
            } catch (ProtectedRecordException) {
                self::addToAssertionCount(1);
            }
        }

        self::assertSame('Sistema', $this->connection->fetchOne("SELECT name FROM xplaya_user WHERE id = 'user-system'"));
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT deleted FROM xplaya_role WHERE id = 'role-system'"));
    }

    public function test_other_users_and_roles_are_edited_as_always(): void
    {
        $this->dataAccess->update('Role', 'role-admin', ['description' => 'cambiada'], $this->camila);

        self::assertSame('cambiada', $this->connection->fetchOne("SELECT description FROM xplaya_role WHERE id = 'role-admin'"));
    }

    public function test_the_sistema_user_cannot_get_a_password_an_admin_flag_teams_or_roles(): void
    {
        foreach ([
            fn () => $this->humanUsers->updatePasswordHash('user-system', 'hash'),
            fn () => $this->humanUsers->setAdmin('user-system', true),
            fn () => $this->humanUsers->replaceUserTeams('user-system', []),
            fn () => $this->humanUsers->replaceUserRoles('user-system', ['role-admin']),
        ] as $operation) {
            try {
                $operation();
                self::fail('changing the Sistema user must be refused');
            } catch (ProtectedRecordException) {
                self::addToAssertionCount(1);
            }
        }

        self::assertSame(['role-system'], $this->humanUsers->findRoleIds('user-system'));
    }

    public function test_the_sistema_role_cannot_be_handed_to_a_person(): void
    {
        $userId = $this->dataAccess->create('User', ['name' => 'Persona', 'email' => 'persona@example.test', 'userType' => 'regular'], $this->camila);

        $this->expectException(ProtectedRecordException::class);
        $this->humanUsers->replaceUserRoles($userId, ['role-system']);
    }

    public function test_the_permissions_of_the_sistema_role_cannot_be_edited_from_the_permission_screens(): void
    {
        foreach ([
            fn () => $this->permissions->saveEntityPermissionMatrix('role-system', ['Account' => [Action::Read->value => 'no']]),
            fn () => $this->permissions->setFieldException('role-system', 'Account', 'name', true, false),
            fn () => $this->permissions->removeFieldException('role-system', 'Account', 'name'),
            fn () => $this->permissions->setGlobalPermission('role-system', GlobalPermission::Assignment, GlobalPermissionValue::No),
            fn () => $this->permissions->removeGlobalPermission('role-system', GlobalPermission::Assignment),
        ] as $operation) {
            try {
                $operation();
                self::fail('changing the permissions of role-system must be refused');
            } catch (ProtectedRecordException) {
                self::addToAssertionCount(1);
            }
        }

        self::assertGreaterThan(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM xplaya_role_permission WHERE role_id = 'role-system' AND access_level = 'all'"));
    }

    public function test_the_permissions_of_other_roles_are_still_editable(): void
    {
        $this->permissions->setGlobalPermission('role-admin', GlobalPermission::Export, GlobalPermissionValue::Yes);

        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM xplaya_role_permission_global WHERE role_id = 'role-admin' AND permission = 'export'"));
    }
}
