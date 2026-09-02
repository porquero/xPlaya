<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Exception\AssignmentNotAllowedException;
use Xplaya\Core\Access\GlobalPermissionResolver;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Access\Permission\GlobalPermission;
use Xplaya\Core\Access\Permission\GlobalPermissionValue;
use Xplaya\Core\Access\Permission\UserType;

/**
 * The third axis: role-level permissions, the ones that hang off no entity
 * (docs/09). Two things are pinned here - that "not set" grants nothing
 * because there is nothing enclosing a role-level permission to inherit
 * from, and that the one permission actually wired to behaviour,
 * assignment, composes with field security instead of replacing it.
 */
final class GlobalPermissionTest extends KernelTestCase
{
    private GlobalPermissionResolver $resolver;
    private DataAccessInterface $dataAccess;
    private Connection $connection;

    private UserContext $matias;   // Sales Rep - assignment NOT SET
    private UserContext $rocio;    // Sales Rep + Account Manager - one silent, one 'team'
    private UserContext $camila;   // Administrator - assignment 'all'

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->resolver = $container->get('test.xplaya.global_permissions');
        $this->dataAccess = $container->get(DataAccessInterface::class);

        $database = dirname(__DIR__, 3) . '/database';
        foreach (['schema.sql', 'seed_demo.sql'] as $file) {
            if ($file === 'schema.sql') {
                foreach ($this->connection->fetchFirstColumn('SHOW TABLES') as $table) {
                    $this->connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
                }
            }
            // See DataAccessTest::reloadFixtures() for why this strips
            // from '--' to end of line anywhere, not just whole-comment
            // lines: an inline comment's own semicolon can otherwise cut
            // a statement in half under a naive split on ';'.
            $sql = preg_replace('/--.*$/m', '', (string) file_get_contents($database . '/' . $file)) ?? '';
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                $this->connection->executeStatement($statement);
            }
        }

        $this->matias = new UserContext('user-matias', ['role-sales-rep'], ['team-sales'], UserType::Regular);
        $this->rocio  = new UserContext('user-rocio', ['role-sales-rep', 'role-acct-mgr'], ['team-sales', 'team-actmgmt'], UserType::Regular);
        $this->camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);
    }

    public function test_not_set_grants_nothing_because_nothing_encloses_it(): void
    {
        // Sales Representative never mentions assignment.
        self::assertSame(
            GlobalPermissionValue::No,
            $this->resolver->resolve($this->matias, GlobalPermission::Assignment),
        );

        // And a permission no role in the system declares at all.
        self::assertSame(
            GlobalPermissionValue::No,
            $this->resolver->resolve($this->camila, GlobalPermission::Export),
        );
    }

    public function test_roles_merge_permissively_and_a_silent_role_does_not_vote(): void
    {
        // Sales Rep says nothing, Account Manager says 'team'.
        self::assertSame(
            GlobalPermissionValue::Team,
            $this->resolver->resolve($this->rocio, GlobalPermission::Assignment),
        );
    }

    public function test_data_privacy_is_not_inherited_from_broad_entity_access(): void
    {
        // Rocio has full CRUD over three entities and still does not get it.
        self::assertFalse($this->resolver->grants($this->rocio, GlobalPermission::DataPrivacy));
        self::assertTrue($this->resolver->grants($this->camila, GlobalPermission::DataPrivacy));
    }

    public function test_self_assignment_is_always_allowed(): void
    {
        // Which is exactly what the most restrictive value means.
        $id = $this->dataAccess->create('Account', ['name' => 'Propia'], $this->matias);

        self::assertSame(
            'user-matias',
            $this->connection->fetchOne('SELECT assigned_user_id FROM xplaya_account WHERE id = ?', [$id]),
        );
    }

    public function test_without_the_permission_a_record_cannot_be_handed_to_someone_else(): void
    {
        $this->expectException(AssignmentNotAllowedException::class);
        $this->dataAccess->create('Account', ['name' => 'X', 'assignedUserId' => 'user-rocio'], $this->matias);
    }

    public function test_team_assignment_reaches_teammates_and_stops_there(): void
    {
        // Rocio shares team-sales with Matias, and shares nothing with Ignacio.
        $id = $this->dataAccess->create('Account', ['name' => 'Para Matias', 'assignedUserId' => 'user-matias'], $this->rocio);
        self::assertSame(
            'user-matias',
            $this->connection->fetchOne('SELECT assigned_user_id FROM xplaya_account WHERE id = ?', [$id]),
        );

        $this->expectException(AssignmentNotAllowedException::class);
        $this->dataAccess->create('Account', ['name' => 'X', 'assignedUserId' => 'user-ignacio'], $this->rocio);
    }

    public function test_field_permission_and_assignment_permission_are_different_questions(): void
    {
        // Rocio may touch assignedUserId - field security allows it. What
        // she may not do is point it at someone outside her teams. Two
        // gates, both have to open (docs/09).
        $id = $this->dataAccess->create('Account', ['name' => 'Suya'], $this->rocio);

        $this->expectException(AssignmentNotAllowedException::class);
        $this->dataAccess->update('Account', $id, ['assignedUserId' => 'user-ignacio'], $this->rocio);
    }

    public function test_a_value_outside_the_parameter_domain_is_refused_not_guessed(): void
    {
        // export is a boolean permission; storing 'team' is a configuration
        // error and saying so beats inventing an interpretation.
        $this->connection->executeStatement(
            "INSERT INTO xplaya_role_permission_global (role_id, permission, value)
             VALUES ('role-admin', 'export', 'team')",
        );

        $this->expectException(\LogicException::class);
        $this->resolver->resolve($this->camila, GlobalPermission::Export);
    }
}
