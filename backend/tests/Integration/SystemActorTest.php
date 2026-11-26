<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\SystemActorProviderInterface;
use Xplaya\Core\Access\Exception\AccessDeniedException;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * The "Sistema" actor, end to end against a real database: the rows
 * database/schema.sql seeds for it, the provider that builds its UserContext,
 * and what the real permission engine lets it do.
 *
 * The point of the actor is that nothing about it is special to DataAccess: it
 * is a service user with a role whose permission rows grant everything, and
 * the permission engine applies those rows like any others. These tests check
 * the seed and then use the engine as it is.
 *
 * Fixture reload copied from SystemSettingsTest::reloadFixtures().
 */
final class SystemActorTest extends KernelTestCase
{
    private const ACCOUNT = 'acct-andes-sur';

    private Connection $connection;
    private SystemActorProviderInterface $provider;
    private DataAccessInterface $dataAccess;
    private SchemaSynchronizer $synchronizer;
    private UserContext $system;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->provider = $container->get(SystemActorProviderInterface::class);
        $this->dataAccess = $container->get(DataAccessInterface::class);
        $this->synchronizer = $container->get('test.xplaya.schema_synchronizer');

        $this->reloadFixtures();
        $this->system = $this->provider->actor();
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

    // ------------------------------------------------------------------
    // The provider and the seed
    // ------------------------------------------------------------------

    public function test_the_provider_returns_the_service_actor_with_the_system_role(): void
    {
        self::assertSame('user-system', $this->system->userId);
        self::assertSame(['role-system'], $this->system->roleIds);
        self::assertSame([], $this->system->teamIds);
        self::assertSame(UserType::Service, $this->system->userType);
        self::assertTrue($this->system->isServiceCredential());
    }

    public function test_nobody_can_sign_in_as_sistema(): void
    {
        $user = $this->connection->fetchAssociative(
            'SELECT name, user_type, password_hash, api_token_selector, is_admin, is_active FROM xplaya_user WHERE id = ?',
            ['user-system'],
        );

        self::assertNotFalse($user);
        self::assertSame('Sistema', $user['name']);
        self::assertSame('service', $user['user_type'], 'a service user is never loaded by the form login');
        self::assertNull($user['password_hash']);
        self::assertNull($user['api_token_selector'], 'no token selector: no bearer token can resolve to this user');
        self::assertSame(0, (int) $user['is_admin']);
        self::assertSame(1, (int) $user['is_active']);
    }

    public function test_the_role_is_synthetic_is_linked_to_the_user_and_may_assign_records(): void
    {
        $role = $this->connection->fetchAssociative('SELECT name, is_synthetic, grants_full_entity_access FROM xplaya_role WHERE id = ?', ['role-system']);
        self::assertNotFalse($role);
        self::assertSame('Sistema', $role['name']);
        self::assertSame(1, (int) $role['is_synthetic'], 'a synthetic role can only go to service users');
        self::assertSame(1, (int) $role['grants_full_entity_access'], 'so entities created later reach this role on their own');

        self::assertSame(
            1,
            (int) $this->connection->fetchOne("SELECT COUNT(*) FROM xplaya_user_role WHERE user_id = 'user-system' AND role_id = 'role-system' AND deleted = 0"),
        );
        self::assertSame(
            'all',
            $this->connection->fetchOne("SELECT value FROM xplaya_role_permission_global WHERE role_id = 'role-system' AND permission = 'assignment'"),
        );
    }

    public function test_it_holds_every_action_on_every_catalogued_entity(): void
    {
        $types = $this->connection->fetchFirstColumn('SELECT name FROM xplaya_entity_type');
        self::assertNotEmpty($types);

        self::assertSame(
            count($types),
            (int) $this->connection->fetchOne("SELECT COUNT(DISTINCT entity_type) FROM xplaya_role_permission WHERE role_id = 'role-system'"),
            'one set of rows per catalogued entity, none missing',
        );
        self::assertSame(
            count($types) * 4,
            (int) $this->connection->fetchOne("SELECT COUNT(*) FROM xplaya_role_permission WHERE role_id = 'role-system' AND access_level = 'all' AND deleted = 0"),
            'create, read, edit and delete, all with the widest scope',
        );
    }

    // ------------------------------------------------------------------
    // What the real permission engine lets it do
    // ------------------------------------------------------------------

    public function test_it_can_read_every_catalogued_entity(): void
    {
        foreach ($this->connection->fetchFirstColumn('SELECT name FROM xplaya_entity_type') as $type) {
            try {
                $this->dataAccess->list((string) $type, new QueryCriteria(limit: 1), $this->system);
            } catch (\Throwable $e) {
                self::fail("Sistema could not list {$type}: {$e->getMessage()}");
            }
        }

        $this->addToAssertionCount(1);
    }

    public function test_it_reads_and_edits_a_record_that_a_user_without_roles_cannot_touch(): void
    {
        $nobody = new UserContext('user-nobody', [], [], UserType::Regular);

        $denied = false;
        try {
            $this->dataAccess->find('Account', self::ACCOUNT, $nobody);
        } catch (AccessDeniedException) {
            $denied = true;
        }
        self::assertTrue($denied, 'a user with no role must not read the account');

        $row = $this->dataAccess->find('Account', self::ACCOUNT, $this->system);
        self::assertNotNull($row);
        self::assertSame('Constructora Andes Sur SpA', $row['name']);
        self::assertArrayHasKey('creditLimit', $row, 'no field exception hides a sensitive field from Sistema');

        $this->dataAccess->update('Account', self::ACCOUNT, ['name' => 'Renombrada por Sistema'], $this->system);

        self::assertSame(
            ['Renombrada por Sistema', 'user-system'],
            array_values($this->connection->fetchNumeric('SELECT name, modified_by_id FROM xplaya_account WHERE id = ?', [self::ACCOUNT])),
            'the audit column shows Sistema, not a person',
        );
    }

    public function test_it_can_create_where_a_read_only_service_credential_cannot(): void
    {
        $integration = new UserContext('user-svc-bi', ['role-integration'], [], UserType::Service);

        $denied = false;
        try {
            $this->dataAccess->create('Account', ['name' => 'Denied'], $integration);
        } catch (AccessDeniedException) {
            $denied = true;
        }
        self::assertTrue($denied, 'the demo integration role is read-only');

        $id = $this->dataAccess->create('Account', ['name' => 'Created by Sistema'], $this->system);

        self::assertNotNull($this->dataAccess->find('Account', $id, $this->system));
    }

    public function test_a_record_it_creates_is_authored_by_and_assigned_to_sistema_unless_told_otherwise(): void
    {
        $byDefault = $this->dataAccess->create('Account', ['name' => 'By default'], $this->system);
        $assigned = $this->dataAccess->create('Account', ['name' => 'Assigned', 'assignedUserId' => 'user-rocio'], $this->system);

        self::assertSame(
            ['user-system', 'user-system'],
            array_values($this->connection->fetchNumeric('SELECT created_by_id, assigned_user_id FROM xplaya_account WHERE id = ?', [$byDefault])),
            'without an explicit owner the record would belong to Sistema',
        );
        self::assertSame(
            'user-rocio',
            $this->connection->fetchOne('SELECT assigned_user_id FROM xplaya_account WHERE id = ?', [$assigned]),
            'the global permission "assignment" lets Sistema give a record to a person',
        );
    }

    public function test_it_can_delete(): void
    {
        $id = $this->dataAccess->create('Account', ['name' => 'To delete'], $this->system);

        $this->dataAccess->delete('Account', $id, $this->system);

        self::assertNull($this->dataAccess->find('Account', $id, $this->system));
        self::assertSame(
            1,
            (int) $this->connection->fetchOne('SELECT deleted FROM xplaya_account WHERE id = ?', [$id]),
            'regla 9: a soft delete, the row stays',
        );
    }

    public function test_an_entity_created_later_is_usable_by_sistema_without_extra_setup(): void
    {
        $this->synchronizer->createEntity('Widget', 'widget');

        self::assertSame(
            4,
            (int) $this->connection->fetchOne("SELECT COUNT(*) FROM xplaya_role_permission WHERE role_id = 'role-system' AND entity_type = 'Widget' AND access_level = 'all' AND deleted = 0"),
        );

        $id = $this->dataAccess->create('Widget', ['name' => 'First widget'], $this->system);
        $row = $this->dataAccess->find('Widget', $id, $this->system);

        self::assertNotNull($row);
        self::assertSame('First widget', $row['name']);
    }
}
