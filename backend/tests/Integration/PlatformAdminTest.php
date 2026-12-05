<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\HumanUserGatewayInterface;
use Xplaya\Core\Access\Exception\AccessException;
use Xplaya\Core\Access\Exception\RecordLockedException;
use Xplaya\Core\Access\GlobalPermissionResolver;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Permission\GlobalPermission;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SchemaSynchronizer;
use Xplaya\Core\Http\UserAdminAssignment;
use Xplaya\Core\Security\Human\XplayaUser;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * The platform administrator (User.isAdmin) reaches every entity and every
 * global permission with no role at all - but the business rules (a locked
 * record, a read-only field) still bind them, and a user that is not an
 * administrator gains nothing from this.
 */
final class PlatformAdminTest extends KernelTestCase
{
    private Connection $connection;
    private DataAccessInterface $dataAccess;
    private GlobalPermissionResolver $permissions;
    private SchemaSynchronizer $synchronizer;
    private UserContext $admin;
    private UserContext $noRoles;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->dataAccess = $container->get(DataAccessInterface::class);
        $this->permissions = $container->get('test.xplaya.global_permissions');
        $this->synchronizer = $container->get('test.xplaya.schema_synchronizer');

        $this->reloadFixtures();

        $this->synchronizer->createEntity('Venta', 'venta');
        $this->synchronizer->addField('Venta', 'estado', 'estado', FieldType::String, nullable: true);

        $this->admin = new UserContext('user-camila', [], [], UserType::Regular, isPlatformAdmin: true);
        $this->noRoles = new UserContext('user-matias', [], [], UserType::Regular);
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

    public function test_an_administrator_without_roles_reads_and_writes_everything(): void
    {
        $id = $this->dataAccess->create('Venta', ['name' => 'V1', 'estado' => 'Abierta'], $this->admin);

        self::assertSame('V1', $this->dataAccess->find('Venta', $id, $this->admin)['name']);
        self::assertCount(1, $this->dataAccess->list('Venta', new QueryCriteria(limit: 10), $this->admin)->rows);

        $this->dataAccess->update('Venta', $id, ['estado' => 'Cerrada'], $this->admin);
        self::assertSame('Cerrada', $this->connection->fetchOne('SELECT estado FROM xplaya_venta WHERE id = ?', [$id]));

        $this->dataAccess->delete('Venta', $id, $this->admin);
    }

    public function test_a_user_without_roles_and_without_the_flag_reaches_nothing(): void
    {
        $this->expectException(AccessException::class);
        $this->dataAccess->create('Venta', ['name' => 'V1'], $this->noRoles);
    }

    public function test_an_administrator_holds_every_global_permission_and_others_hold_none(): void
    {
        foreach (GlobalPermission::cases() as $permission) {
            self::assertTrue($this->permissions->grants($this->admin, $permission), $permission->value);
            self::assertFalse($this->permissions->grants($this->noRoles, $permission), $permission->value);
        }
    }

    public function test_a_service_credential_context_is_never_an_administrator(): void
    {
        $service = new UserContext('user-service', [], [], UserType::Service);

        self::assertFalse($service->isPlatformAdmin);
        self::assertFalse($this->permissions->grants($service, GlobalPermission::Export));
    }

    public function test_the_administrator_still_cannot_edit_a_locked_record(): void
    {
        $id = $this->dataAccess->create('Venta', ['name' => 'V1', 'estado' => 'Abierta'], $this->admin);
        $this->dataAccess->setLocked('Venta', $id, true, $this->admin);

        try {
            $this->dataAccess->update('Venta', $id, ['name' => 'Otro'], $this->admin);
            self::fail('a locked record refuses even an administrator');
        } catch (RecordLockedException) {
        }

        $this->dataAccess->setLocked('Venta', $id, false, $this->admin);
        $this->dataAccess->update('Venta', $id, ['name' => 'Otro'], $this->admin);
    }

    public function test_the_administrator_still_cannot_write_a_read_only_field(): void
    {
        $id = $this->dataAccess->create('Venta', ['name' => 'V1', 'estado' => 'Abierta'], $this->admin);
        $this->synchronizer->setFieldReadOnly('Venta', 'estado', true);

        self::assertNotContains('estado', $this->dataAccess->editableFieldNames('Venta', $id, $this->admin));

        $this->expectException(AccessException::class);
        $this->dataAccess->update('Venta', $id, ['estado' => 'Cerrada'], $this->admin);
    }

    public function test_the_administrator_flag_has_guard_rails(): void
    {
        /** @var UserAdminAssignment $assignment */
        $assignment = self::getContainer()->get('test.xplaya.user_admin_assignment');
        $users = self::getContainer()->get(HumanUserGatewayInterface::class);

        $this->connection->executeStatement("UPDATE xplaya_user SET is_admin = 0, user_type = 'regular'");
        $this->connection->executeStatement("UPDATE xplaya_user SET user_type = 'service' WHERE id = 'user-rocio'");

        // Granting works for a regular user; a service credential is refused.
        self::assertNotNull($assignment->apply('user-camila', 'regular', true, 'user-matias'));
        self::assertTrue($users->isAdmin('user-camila'));
        self::assertStringContainsString('Regular', (string) $assignment->apply('user-rocio', 'service', true, 'user-camila'));
        self::assertFalse($users->isAdmin('user-rocio'));

        // Nobody removes their own privilege, and the last administrator stays.
        self::assertStringContainsString('ti mismo', (string) $assignment->apply('user-camila', 'regular', false, 'user-camila'));
        self::assertStringContainsString('al menos un administrador', (string) $assignment->apply('user-camila', 'regular', false, 'user-matias'));
        self::assertTrue($users->isAdmin('user-camila'));

        // With a second administrator the first can be demoted by the second.
        $assignment->apply('user-matias', 'regular', true, 'user-camila');
        self::assertSame(2, $users->countAdmins());
        $assignment->apply('user-camila', 'regular', false, 'user-matias');
        self::assertFalse($users->isAdmin('user-camila'));
    }

    /** @param array<int, string> $roles */
    private function actAs(array $roles, bool $isAdmin = false): AuthorizationCheckerInterface
    {
        $user = new XplayaUser('user-x', 'X', 'x@example.com', null, $roles, [], $isAdmin);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        return self::getContainer()->get(AuthorizationCheckerInterface::class);
    }

    public function test_an_area_permission_opens_its_screens_to_a_role_and_to_the_administrator_only(): void
    {
        $this->connection->executeStatement("INSERT INTO xplaya_role_permission_global (role_id, permission, value) VALUES ('role-sales-rep', 'printTemplateManage', 'yes')");

        $delegated = $this->actAs(['role-sales-rep']);
        self::assertTrue($delegated->isGranted('xplaya.printTemplateManage'));
        self::assertFalse($delegated->isGranted('xplaya.automationManage'));
        self::assertFalse($delegated->isGranted('xplaya.menuManage'));
        self::assertFalse($delegated->isGranted('ROLE_ADMIN'));

        $admin = $this->actAs([], isAdmin: true);
        self::assertTrue($admin->isGranted('xplaya.automationManage'));
        self::assertTrue($admin->isGranted('xplaya.menuManage'));
        self::assertTrue($admin->isGranted('ROLE_ADMIN'));
    }
}
