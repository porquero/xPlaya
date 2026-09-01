<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\FieldSecurity;
use Xplaya\Core\Access\ScopeResolver;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Schema\Definition\AccountDefinition;
use Xplaya\Core\Schema\Definition\ContactDefinition;
use Xplaya\Core\Schema\EntityRegistry;
use Xplaya\Core\Schema\Definition\RoleDefinition;
use Xplaya\Core\Schema\Definition\TaskDefinition;
use Xplaya\Core\Schema\Definition\TeamDefinition;
use Xplaya\Core\Schema\Definition\UserDefinition;
use Xplaya\Core\Access\Permission\Action;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Infrastructure\Persistence\PdoPermissionGateway;

/**
 * Exercises ScopeResolver + FieldSecurity against a REAL database loaded
 * with database/schema.sql + database/seed_demo.sql - no mocks, matching
 * the project's own testing philosophy (see backend/README/tests layout
 * in docs/01: "Integration: contra MySQL/MariaDB real, no mocks").
 *
 * These exact assertions were run and passed against a throwaway MariaDB
 * instance while building this class (see docs/05) - this file is that
 * verification made permanent and repeatable on your machine.
 *
 * Requires a database reachable via the XPLAYA_TEST_DSN/USER/PASS env vars
 * (defaults below assume a local MariaDB with a `xplaya_test` database
 * already loaded: mysql -u root xplaya_test < database/schema.sql &&
 * mysql -u root xplaya_test < database/seed_demo.sql).
 */
final class AccessLayerTest extends TestCase
{
    private PDO $pdo;
    private ScopeResolver $scopeResolver;
    private FieldSecurity $fieldSecurity;

    protected function setUp(): void
    {
        $dsn = getenv('XPLAYA_TEST_DSN') ?: 'mysql:host=127.0.0.1;dbname=xplaya_test;charset=utf8mb4';
        $user = getenv('XPLAYA_TEST_DB_USER') ?: 'root';
        $pass = getenv('XPLAYA_TEST_DB_PASS') ?: '';

        try {
            $this->pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        } catch (\PDOException $e) {
            self::markTestSkipped('xplaya_test database not reachable: ' . $e->getMessage());
        }

        $gateway = new PdoPermissionGateway($this->pdo);

        // In production these come from the container (tagged iterator);
        // built by hand here so this test stays independent of the kernel -
        // ContainerWiringTest is what checks the wiring itself.
        $entities = new EntityRegistry([
            new UserDefinition(),
            new TeamDefinition(),
            new RoleDefinition(),
            new AccountDefinition(),
            new ContactDefinition(),
            new TaskDefinition(),
        ]);

        $this->scopeResolver = new ScopeResolver($gateway, $entities);
        $this->fieldSecurity = new FieldSecurity($gateway, $entities);
    }

    private function fetchRow(string $table, string $id): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM {$table} WHERE id = :id");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row, "fixture row {$table}#{$id} not found - is seed_demo.sql loaded?");

        return $row;
    }

    /** @return array<int,string> */
    private function idsMatchingPredicate(string $table, \Xplaya\Core\Access\Query\ScopePredicate $predicate): array
    {
        $sql = "SELECT id FROM {$table} WHERE deleted = 0 AND {$predicate->where->sql} ORDER BY id";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($predicate->where->parameters);

        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'id');
    }

    public function test_multi_role_user_gets_the_union_of_both_roles_not_a_ranking(): void
    {
        // Requirement 3 (multi-role user): Rocio = Sales Rep + Account Manager,
        // both team-scoped. She must see both seed accounts, via the union of
        // team-sales (Sales Rep) and team-actmgmt (Account Manager).
        $rocio = new UserContext('user-rocio', ['role-sales-rep', 'role-acct-mgr'], ['team-sales', 'team-actmgmt'], UserType::Regular);

        $predicate = $this->scopeResolver->resolve($rocio, 'Account', Action::Read);
        self::assertFalse($predicate->fullAccess);
        self::assertFalse($predicate->noAccess);

        self::assertSame(['acct-andes-sur', 'acct-el-pilar'], $this->idsMatchingPredicate('xplaya_account', $predicate));
    }

    public function test_multi_team_resource_resolves_through_either_membership(): void
    {
        // Requirement 2 (multi-team resource): acct-andes-sur belongs to BOTH
        // team-sales and team-actmgmt. Matias, who is only in team-sales,
        // must still see it through that single membership.
        $matias = new UserContext('user-matias', ['role-sales-rep'], ['team-sales'], UserType::Regular);

        $predicate = $this->scopeResolver->resolve($matias, 'Account', Action::Read);
        self::assertContains('acct-andes-sur', $this->idsMatchingPredicate('xplaya_account', $predicate));
    }

    public function test_all_scope_short_circuits_to_full_access(): void
    {
        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        $predicate = $this->scopeResolver->resolve($camila, 'Account', Action::Read);
        self::assertTrue($predicate->fullAccess);
    }

    public function test_no_matching_permission_row_denies_access_before_any_query(): void
    {
        $ignacio = new UserContext('user-ignacio', ['role-finance'], ['team-finance'], UserType::Regular);

        $predicate = $this->scopeResolver->resolve($ignacio, 'Contact', Action::Read);
        self::assertTrue($predicate->noAccess);
    }

    public function test_field_masking_is_scoped_to_roles_with_access_to_this_row_not_the_actors_full_role_list(): void
    {
        // Requirement 1 (sensitive field) + the v1 finding that survived
        // into this implementation (docs/00 §2): Matias only holds
        // role-sales-rep, which cannot read creditLimit. If FieldSecurity
        // were computed over his full role list this would still be true
        // (he only has one role) - the real proof is the row-scoping test
        // right below, using Rocio's two roles on the SAME row.
        $andesSur = $this->fetchRow('xplaya_account', 'acct-andes-sur');
        $matias = new UserContext('user-matias', ['role-sales-rep'], ['team-sales'], UserType::Regular);

        $rolesWithAccess = $this->scopeResolver->rolesWithAccessToRow($matias, 'Account', Action::Read, $andesSur);
        self::assertSame(['role-sales-rep'], $rolesWithAccess);

        $readable = $this->fieldSecurity->readableFields($rolesWithAccess, 'Account');
        self::assertNotContains('creditLimit', $readable);
    }

    public function test_second_role_on_the_same_row_unlocks_the_sensitive_field(): void
    {
        $andesSur = $this->fetchRow('xplaya_account', 'acct-andes-sur');
        $rocio = new UserContext('user-rocio', ['role-sales-rep', 'role-acct-mgr'], ['team-sales', 'team-actmgmt'], UserType::Regular);

        $rolesWithAccess = $this->scopeResolver->rolesWithAccessToRow($rocio, 'Account', Action::Read, $andesSur);
        sort($rolesWithAccess);
        self::assertSame(['role-acct-mgr', 'role-sales-rep'], $rolesWithAccess);

        self::assertContains('creditLimit', $this->fieldSecurity->readableFields($rolesWithAccess, 'Account'));
        self::assertContains('creditLimit', $this->fieldSecurity->editableFields($rolesWithAccess, 'Account'));
    }

    public function test_system_fields_never_come_from_field_security(): void
    {
        $andesSur = $this->fetchRow('xplaya_account', 'acct-andes-sur');
        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        $rolesWithAccess = $this->scopeResolver->rolesWithAccessToRow($camila, 'Account', Action::Read, $andesSur);
        $readable = $this->fieldSecurity->readableFields($rolesWithAccess, 'Account');

        self::assertNotContains('id', $readable);
        self::assertNotContains('createdAt', $readable);
    }
}
