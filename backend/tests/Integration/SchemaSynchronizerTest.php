<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Query\QueryCriteria;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Admin\SchemaSynchronizer;

/**
 * SchemaSynchronizer end to end, through the real container and a real
 * database (docs/10 §7): CREATE TABLE and ALTER TABLE really run, and are
 * verified back against information_schema exactly like the class itself
 * does - a test that only checked the entity_definition/field_definition
 * rows would miss a DDL statement that silently failed.
 *
 * Fixture reload copied from DataAccessTest::reloadFixtures() - see that
 * class for why the comment-stripping regex looks the way it does.
 */
final class SchemaSynchronizerTest extends KernelTestCase
{
    private Connection $connection;
    private SchemaSynchronizer $synchronizer;
    private EntityMetaProviderInterface $entities;
    private DataAccessInterface $dataAccess;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->connection = $container->get('test.xplaya.connection');
        $this->synchronizer = $container->get('test.xplaya.schema_synchronizer');
        $this->entities = $container->get(EntityMetaProviderInterface::class);
        $this->dataAccess = $container->get(DataAccessInterface::class);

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

    public function test_creating_an_entity_produces_a_verified_ready_table(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: true, supportsTeamScope: false);

        $definition = $this->connection->fetchAssociative(
            'SELECT is_ready, supports_own_scope FROM xplaya_entity_definition WHERE name = ?',
            ['Vendor'],
        );
        self::assertNotFalse($definition);
        self::assertSame(1, (int) $definition['is_ready']);
        self::assertSame(1, (int) $definition['supports_own_scope']);

        $columns = $this->connection->fetchFirstColumn(
            "SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor'",
        );
        self::assertEqualsCanonicalizing(
            ['id', 'created_at', 'modified_at', 'created_by_id', 'modified_by_id', 'assigned_user_id', 'deleted'],
            $columns,
        );

        // The catalog row database/schema.sql §1 was seeded for exactly this.
        $catalog = $this->connection->fetchAssociative('SELECT is_custom FROM xplaya_entity_type WHERE name = ?', ['Vendor']);
        self::assertNotFalse($catalog);
        self::assertSame(1, (int) $catalog['is_custom']);

        self::assertTrue($this->entities->has('Vendor'));
    }

    public function test_an_entity_without_own_scope_gets_no_assigned_user_id_column(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);

        $columns = $this->connection->fetchFirstColumn(
            "SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor'",
        );
        self::assertNotContains('assigned_user_id', $columns);
        self::assertFalse($this->entities->get('Vendor')->supportsOwnScope);
    }

    public function test_creating_the_same_entity_name_twice_is_rejected(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);

        $this->expectException(\LogicException::class);
        $this->synchronizer->createEntity('Vendor', 'vendor_two', supportsOwnScope: false, supportsTeamScope: false);
    }

    public function test_adding_a_nullable_field_is_instant_and_verified(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true);

        $column = $this->connection->fetchAssociative(
            "SELECT IS_NULLABLE, COLUMN_TYPE FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor' AND column_name = 'tax_id'",
        );
        self::assertNotFalse($column);
        self::assertSame('YES', $column['IS_NULLABLE']);

        $field = $this->connection->fetchAssociative('SELECT is_ready FROM xplaya_field_definition WHERE column_name = ?', ['tax_id']);
        self::assertSame(1, (int) $field['is_ready']);

        self::assertNotNull($this->entities->get('Vendor')->fieldByLogicalName('taxId'));
    }

    public function test_a_not_null_field_without_a_default_is_rejected_before_touching_the_database(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);

        try {
            $this->synchronizer->addField('Vendor', 'active', 'active', FieldType::Bool, nullable: false);
            self::fail('expected an InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            // expected
        }

        $columns = $this->connection->fetchFirstColumn(
            "SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'xplaya_vendor'",
        );
        self::assertNotContains('active', $columns, 'the rejected field must never reach the database');
    }

    public function test_a_not_null_field_with_an_explicit_default_is_instant_and_applies_to_new_rows(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);
        $this->synchronizer->addField('Vendor', 'active', 'active', FieldType::Bool, nullable: false, defaultValue: '1');

        $this->connection->executeStatement(
            "INSERT INTO xplaya_vendor (id, created_at, modified_at, deleted) VALUES ('vend-1', NOW(), NOW(), 0)",
        );
        $active = $this->connection->fetchOne('SELECT active FROM xplaya_vendor WHERE id = ?', ['vend-1']);
        self::assertSame(1, (int) $active, 'MariaDB fills the explicit default on the row inserted above (docs/10 §2)');
    }

    public function test_id_and_enum_field_types_are_rejected(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);

        foreach ([FieldType::Id, FieldType::Enum] as $unsupported) {
            try {
                $this->synchronizer->addField('Vendor', 'x' . $unsupported->value, 'x_' . $unsupported->value, $unsupported, nullable: true);
                self::fail(sprintf('expected FieldType::%s to be rejected', $unsupported->name));
            } catch (\InvalidArgumentException) {
                // expected
            }
        }
    }

    public function test_adding_a_field_to_an_unknown_entity_is_rejected(): void
    {
        $this->expectException(\LogicException::class);
        $this->synchronizer->addField('NotAnEntity', 'x', 'x', FieldType::String, nullable: true);
    }

    public function test_the_same_field_cannot_be_added_twice(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true);

        $this->expectException(\LogicException::class);
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id_2', FieldType::String, nullable: true);
    }

    /**
     * The point of the whole chain (docs/10 §7): once created, a DB-defined
     * entity is not a special case anywhere else - DataAccess reads and
     * writes it through the same permission engine as Account or Task,
     * because both now arrive through the same EntityMetaProviderInterface
     * (CompositeEntityMetaProvider).
     */
    public function test_a_created_entity_is_fully_usable_through_the_real_permission_engine(): void
    {
        $this->synchronizer->createEntity('Vendor', 'vendor', supportsOwnScope: false, supportsTeamScope: false);
        $this->synchronizer->addField('Vendor', 'taxId', 'tax_id', FieldType::String, nullable: true);

        // role-admin's grants in seed_demo.sql are a fixed list that
        // predates Vendor - grant it here, exactly what an administrator
        // would do next through role_permission (out of SchemaSynchronizer's
        // scope, docs/10 §7).
        foreach (['create', 'read', 'edit', 'delete'] as $action) {
            $this->connection->executeStatement(
                'INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level) VALUES (?, ?, ?, ?)',
                ['role-admin', 'Vendor', $action, 'all'],
            );
        }

        $camila = new UserContext('user-camila', ['role-admin'], [], UserType::Regular);

        $id = $this->dataAccess->create('Vendor', ['taxId' => '76.123.456-7'], $camila);
        $vendor = $this->dataAccess->find('Vendor', $id, $camila);

        self::assertNotNull($vendor);
        self::assertSame('76.123.456-7', $vendor['taxId']);

        $result = $this->dataAccess->list('Vendor', new QueryCriteria(), $camila);
        self::assertSame(1, $result->total);
    }
}
