<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Repair migration giving role-system access to entities seeded after it was created. */
final class SystemRoleSeededEntitiesTest extends KernelTestCase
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
        $this->load('seed_base.sql');
        $this->load('seed_demo.sql');
    }

    private function load(string $file): void
    {
        $sql = (string) file_get_contents($this->database . '/' . $file);
    foreach ((new \Xplaya\Core\Access\Migration\SqlStatementSplitter())->split($sql) as $statement) {
            $this->connection->executeStatement($statement);
        }
    }

    private function parameterActions(): int
    {
        return (int) $this->connection->fetchOne("SELECT COUNT(*) FROM xplaya_role_permission WHERE role_id = 'role-system' AND entity_type = 'Parameter' AND access_level = 'all' AND deleted = 0");
    }

    public function test_repair_gives_role_system_the_missing_entity_and_is_repeatable(): void
    {
        $this->connection->executeStatement("DELETE FROM xplaya_role_permission WHERE role_id = 'role-system' AND entity_type = 'Parameter'");
        self::assertSame(0, $this->parameterActions());

        $this->load('migraciones/96-permisos-del-sistema-en-entidades-sembradas.sql');
        $this->load('migraciones/96-permisos-del-sistema-en-entidades-sembradas.sql');

        self::assertSame(4, $this->parameterActions());
    }
}
