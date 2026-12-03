<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The repair migration for bases where the seeded Parameter fields collided
 * with ids already used by another entity: it must leave Parameter with its
 * four fields, rename legacy ids, and be safe to run twice.
 */
final class SeededFieldIdsTest extends KernelTestCase
{
    private Connection $connection;
    private string $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get('test.xplaya.connection');
        $this->database = dirname(__DIR__, 3) . '/database';

        foreach ($this->connection->fetchFirstColumn('SHOW TABLES') as $table) {
            $this->connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
        }
        $this->load('schema.sql');
        $this->load('seed_demo.sql');
    }

    private function load(string $file): void
    {
        $sql = file_get_contents($this->database . '/' . $file);
        self::assertIsString($sql);
        $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? '';
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $this->connection->executeStatement($statement);
        }
    }

    /** @return array<int, string> */
    private function parameterFieldIds(): array
    {
        return $this->connection->fetchFirstColumn(
            "SELECT f.id FROM xplaya_field_definition f JOIN xplaya_entity_definition e ON e.id = f.entity_definition_id WHERE e.name = 'Parameter' AND f.deleted = 0 ORDER BY f.id",
        );
    }

    private function breakParameter(): void
    {
        $this->connection->executeStatement("DELETE FROM xplaya_field_definition WHERE entity_definition_id = 'ed-parameter'");
        $this->connection->executeStatement("DELETE FROM xplaya_entity_list_layout WHERE entity_name = 'Parameter'");
    }

    public function test_a_fresh_install_gives_parameter_its_four_fields(): void
    {
        self::assertSame(['fd-parameter-code', 'fd-parameter-detail', 'fd-parameter-name', 'fd-parameter-value'], $this->parameterFieldIds());
    }

    public function test_repair_restores_the_fields_even_when_a_foreign_entity_holds_the_old_ids(): void
    {
        $this->breakParameter();
        $this->connection->executeStatement(
            "INSERT INTO xplaya_field_definition (id, entity_definition_id, logical_name, column_name, field_type, nullable, is_ready, created_at, modified_at) VALUES ('fd-par-name', 'ed-other', 'name', 'name', 'string', 1, 1, NOW(), NOW())",
        );

        $this->load('migraciones/95-ids-de-campos-sembrados.sql');

        self::assertSame(['fd-parameter-code', 'fd-parameter-detail', 'fd-parameter-name', 'fd-parameter-value'], $this->parameterFieldIds());
        self::assertSame(
            'ed-other',
            $this->connection->fetchOne("SELECT entity_definition_id FROM xplaya_field_definition WHERE id = 'fd-par-name'"),
            'a row of another entity is never touched',
        );
        self::assertSame(
            ['name', 'code', 'value'],
            json_decode((string) $this->connection->fetchOne("SELECT columns FROM xplaya_entity_list_layout WHERE entity_name = 'Parameter'"), true),
        );
    }

    public function test_repair_renames_legacy_ids_and_keeps_the_admins_changes(): void
    {
        $this->connection->executeStatement("UPDATE xplaya_field_definition SET id = 'fd-par-code', help_text = 'Texto propio' WHERE id = 'fd-parameter-code'");

        $this->load('migraciones/95-ids-de-campos-sembrados.sql');

        self::assertSame(['fd-parameter-code', 'fd-parameter-detail', 'fd-parameter-name', 'fd-parameter-value'], $this->parameterFieldIds());
        self::assertSame('Texto propio', $this->connection->fetchOne("SELECT help_text FROM xplaya_field_definition WHERE id = 'fd-parameter-code'"));
    }

    public function test_repair_can_run_twice_without_duplicating(): void
    {
        $this->breakParameter();

        $this->load('migraciones/95-ids-de-campos-sembrados.sql');
        $this->load('migraciones/95-ids-de-campos-sembrados.sql');

        self::assertCount(4, $this->parameterFieldIds());
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM xplaya_entity_list_layout WHERE entity_name = 'Parameter'"));
    }
}
