<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Permission\AccessLevel;
use Xplaya\Core\Access\Permission\Action;
use Xplaya\Core\Access\Permission\GlobalPermission;
use Xplaya\Core\Access\Permission\GlobalPermissionValue;
use Xplaya\Core\Admin\PermissionAdministrator;

/**
 * PermissionAdministrator (B002) end to end, through the real
 * container and a real database: the entity x action x scope matrix, field
 * exceptions, and role-level global permissions - the frontend
 * left for later, over the same three tables
 * (xplaya_role_permission/_field/_global) that DefaultRolePermissionGateway
 * already writes to for a narrower purpose (the automatic grant on a
 * new entity).
 *
 * Uses the seeded 'role-sales-rep' role (database/seed_demo.sql) - a normal
 * role, neither synthetic nor grantsFullEntityAccess - and the 'Role' entity
 * itself as the target of matrix/field-exception writes, because it is the
 * one seeded entity that supports NEITHER 'own' NOR 'team' scope
 * (RoleDefinition::supportsOwnScope()/supportsTeamScope() both false),
 * which is exactly what the invalid-scope tests need.
 *
 * Fixture reload copied from SchemaSynchronizerTest::reloadFixtures().
 */
final class PermissionAdministrationTest extends KernelTestCase
{
    private const ROLE = 'role-sales-rep';

    private Connection $connection;
    private PermissionAdministrator $administrator;
    private EntityMetaProviderInterface $entities;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->administrator = $container->get('test.xplaya.permission_administrator');
        $this->entities = $container->get(EntityMetaProviderInterface::class);

        $this->reloadFixtures();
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

    // ------------------------------------------------------------
    // Roles
    // ------------------------------------------------------------

    public function test_list_roles_returns_the_seeded_roles_ordered_by_name(): void
    {
        $names = array_column($this->administrator->listRoles(), 'name');

        self::assertContains('Sales Representative', $names);
        self::assertSame($names, self::sortedCopy($names));
    }

    public function test_find_role_returns_the_expected_shape(): void
    {
        $role = $this->administrator->findRole(self::ROLE);

        self::assertSame(self::ROLE, $role['id']);
        self::assertSame('Sales Representative', $role['name']);
        self::assertFalse($role['grantsFullEntityAccess']);
        self::assertFalse($role['isSynthetic']);
    }

    public function test_find_role_throws_for_an_unknown_role(): void
    {
        $this->expectException(\LogicException::class);

        $this->administrator->findRole('role-does-not-exist');
    }

    /** @param list<string> $values */
    private static function sortedCopy(array $values): array
    {
        $sorted = $values;
        sort($sorted, SORT_STRING);

        return $sorted;
    }

    // ------------------------------------------------------------
    // Entity x action x scope matrix
    // ------------------------------------------------------------

    public function test_the_matrix_defaults_every_registered_entity_to_no_access(): void
    {
        $matrix = $this->administrator->entityPermissionMatrix(self::ROLE);

        self::assertArrayHasKey('Account', $matrix);
        self::assertArrayHasKey('Role', $matrix);

        foreach (Action::cases() as $action) {
            self::assertSame(AccessLevel::No, $matrix['Role']['levels'][$action->value]);
        }
    }

    public function test_saving_the_matrix_is_reflected_back_by_the_matrix_reader(): void
    {
        $this->administrator->saveEntityPermissionMatrix(self::ROLE, [
            'Account' => [
                Action::Read->value => AccessLevel::All->value,
                Action::Edit->value => AccessLevel::Team->value,
            ],
        ]);

        $matrix = $this->administrator->entityPermissionMatrix(self::ROLE);

        self::assertSame(AccessLevel::All, $matrix['Account']['levels'][Action::Read->value]);
        self::assertSame(AccessLevel::Team, $matrix['Account']['levels'][Action::Edit->value]);
        // Untouched actions keep their previous (seeded) value rather than
        // being reset - saveEntityPermissionMatrix() only upserts what it
        // is given.
        self::assertSame(AccessLevel::No, $matrix['Account']['levels'][Action::Delete->value]);
    }

    public function test_saving_the_matrix_twice_overwrites_rather_than_duplicating(): void
    {
        $this->administrator->saveEntityPermissionMatrix(self::ROLE, [
            'Account' => [Action::Read->value => AccessLevel::All->value],
        ]);
        $this->administrator->saveEntityPermissionMatrix(self::ROLE, [
            'Account' => [Action::Read->value => AccessLevel::Team->value],
        ]);

        $count = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM xplaya_role_permission WHERE role_id = ? AND entity_type = ? AND action = ?',
            [self::ROLE, 'Account', Action::Read->value],
        );
        self::assertSame(1, $count);

        $matrix = $this->administrator->entityPermissionMatrix(self::ROLE);
        self::assertSame(AccessLevel::Team, $matrix['Account']['levels'][Action::Read->value]);
    }

    public function test_saving_the_matrix_rejects_an_unknown_entity(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->administrator->saveEntityPermissionMatrix(self::ROLE, [
            'NoSuchEntity' => [Action::Read->value => AccessLevel::All->value],
        ]);
    }

    public function test_saving_the_matrix_rejects_own_scope_on_an_entity_that_does_not_support_it(): void
    {
        // Role supports neither 'own' nor 'team' (RoleDefinition).
        $this->expectException(\InvalidArgumentException::class);

        $this->administrator->saveEntityPermissionMatrix(self::ROLE, [
            'Role' => [Action::Read->value => AccessLevel::Own->value],
        ]);
    }

    public function test_saving_the_matrix_rejects_team_scope_on_an_entity_that_does_not_support_it(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->administrator->saveEntityPermissionMatrix(self::ROLE, [
            'Role' => [Action::Read->value => AccessLevel::Team->value],
        ]);
    }

    public function test_an_invalid_cell_rejects_the_whole_submission_writing_nothing(): void
    {
        // Two-pass validate-then-write: a bad cell for 'Role' must not let
        // the otherwise-valid 'Account' write through either.
        $before = $this->administrator->entityPermissionMatrix(self::ROLE)['Account']['levels'][Action::Read->value];
        try {
            $this->administrator->saveEntityPermissionMatrix(self::ROLE, [
                'Account' => [Action::Read->value => AccessLevel::All->value],
                'Role' => [Action::Read->value => AccessLevel::Own->value],
            ]);
            self::fail('Expected an InvalidArgumentException.');
        } catch (\InvalidArgumentException) {
            // expected
        }

        $matrix = $this->administrator->entityPermissionMatrix(self::ROLE);
        self::assertSame($before, $matrix['Account']['levels'][Action::Read->value]);
    }

    // ------------------------------------------------------------
    // Field exceptions
    // ------------------------------------------------------------

    public function test_field_exception_rows_default_to_inherited_for_every_securable_field(): void
    {
        $rows = $this->administrator->fieldExceptionRows(self::ROLE, 'Role');

        self::assertNotEmpty($rows);
        foreach ($rows as $row) {
            self::assertNull($row['exception']);
        }
        self::assertContains('name', array_column($rows, 'field'));
        // System fields (id, createdAt, modifiedAt, deleted) are never
        // role-configurable.
        self::assertNotContains('id', array_column($rows, 'field'));
    }

    public function test_setting_a_field_exception_is_reflected_back_by_the_rows_reader(): void
    {
        $this->administrator->setFieldException(self::ROLE, 'Role', 'description', canRead: true, canEdit: false);

        $rows = $this->administrator->fieldExceptionRows(self::ROLE, 'Role');
        $byField = array_column($rows, null, 'field');

        self::assertSame(['canRead' => true, 'canEdit' => false], $byField['description']['exception']);
        self::assertNull($byField['name']['exception']);
    }

    public function test_setting_a_field_exception_rejects_edit_without_read(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->administrator->setFieldException(self::ROLE, 'Role', 'description', canRead: false, canEdit: true);
    }

    public function test_setting_a_field_exception_rejects_a_non_securable_field(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        // 'id' is FieldVisibility::System, never role-configurable.
        $this->administrator->setFieldException(self::ROLE, 'Role', 'id', canRead: true, canEdit: false);
    }

    public function test_removing_a_field_exception_soft_deletes_and_reverts_to_inherited(): void
    {
        $this->administrator->setFieldException(self::ROLE, 'Role', 'description', canRead: true, canEdit: true);

        $this->administrator->removeFieldException(self::ROLE, 'Role', 'description');

        $rows = $this->administrator->fieldExceptionRows(self::ROLE, 'Role');
        $byField = array_column($rows, null, 'field');
        self::assertNull($byField['description']['exception']);

        $deleted = (int) $this->connection->fetchOne(
            'SELECT deleted FROM xplaya_role_permission_field WHERE role_id = ? AND entity_type = ? AND field = ?',
            [self::ROLE, 'Role', 'description'],
        );
        self::assertSame(1, $deleted);
    }

    public function test_re_setting_a_removed_field_exception_revives_the_row_instead_of_duplicating(): void
    {
        $this->administrator->setFieldException(self::ROLE, 'Role', 'description', canRead: true, canEdit: false);
        $this->administrator->removeFieldException(self::ROLE, 'Role', 'description');
        $this->administrator->setFieldException(self::ROLE, 'Role', 'description', canRead: true, canEdit: true);

        $count = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM xplaya_role_permission_field WHERE role_id = ? AND entity_type = ? AND field = ?',
            [self::ROLE, 'Role', 'description'],
        );
        self::assertSame(1, $count);

        $rows = $this->administrator->fieldExceptionRows(self::ROLE, 'Role');
        $byField = array_column($rows, null, 'field');
        self::assertSame(['canRead' => true, 'canEdit' => true], $byField['description']['exception']);
    }

    // ------------------------------------------------------------
    // Global permissions
    // ------------------------------------------------------------

    public function test_global_permissions_are_empty_for_a_role_with_none_set(): void
    {
        self::assertSame([], $this->administrator->globalPermissions(self::ROLE));
    }

    public function test_setting_a_global_permission_is_reflected_back_by_the_reader(): void
    {
        $this->administrator->setGlobalPermission(self::ROLE, GlobalPermission::Assignment, GlobalPermissionValue::Team);

        $values = $this->administrator->globalPermissions(self::ROLE);
        self::assertSame(GlobalPermissionValue::Team, $values[GlobalPermission::Assignment->value]);
    }

    public function test_setting_a_global_permission_rejects_a_value_outside_its_domain(): void
    {
        // DataPrivacy only accepts No/Yes (a boolean permission), never Team.
        $this->expectException(\InvalidArgumentException::class);

        $this->administrator->setGlobalPermission(self::ROLE, GlobalPermission::DataPrivacy, GlobalPermissionValue::Team);
    }

    public function test_removing_a_global_permission_soft_deletes_and_reverts_to_not_set(): void
    {
        $this->administrator->setGlobalPermission(self::ROLE, GlobalPermission::Export, GlobalPermissionValue::Yes);

        $this->administrator->removeGlobalPermission(self::ROLE, GlobalPermission::Export);

        $values = $this->administrator->globalPermissions(self::ROLE);
        self::assertArrayNotHasKey(GlobalPermission::Export->value, $values);

        $deleted = (int) $this->connection->fetchOne(
            'SELECT deleted FROM xplaya_role_permission_global WHERE role_id = ? AND permission = ?',
            [self::ROLE, GlobalPermission::Export->value],
        );
        self::assertSame(1, $deleted);
    }

    public function test_re_setting_a_removed_global_permission_revives_the_row_instead_of_duplicating(): void
    {
        $this->administrator->setGlobalPermission(self::ROLE, GlobalPermission::Export, GlobalPermissionValue::Yes);
        $this->administrator->removeGlobalPermission(self::ROLE, GlobalPermission::Export);
        $this->administrator->setGlobalPermission(self::ROLE, GlobalPermission::Export, GlobalPermissionValue::No);

        $count = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM xplaya_role_permission_global WHERE role_id = ? AND permission = ?',
            [self::ROLE, GlobalPermission::Export->value],
        );
        self::assertSame(1, $count);

        $values = $this->administrator->globalPermissions(self::ROLE);
        self::assertSame(GlobalPermissionValue::No, $values[GlobalPermission::Export->value]);
    }
}
