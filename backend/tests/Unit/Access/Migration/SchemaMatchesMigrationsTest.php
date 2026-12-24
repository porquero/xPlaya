<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Migration;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Migration\ExpectedEffects;
use Xplaya\Core\Access\Migration\MigrationFile;
use Xplaya\Core\Access\Migration\SqlStatementSplitter;

/**
 * A database created from schema.sql has to pass "xplaya:migrate --baseline":
 * whatever the migrations create must also be in schema.sql.
 */
final class SchemaMatchesMigrationsTest extends TestCase
{
    public function test_schema_sql_has_every_table_and_column_the_migrations_create(): void
    {
        $database = dirname(__DIR__, 5) . '/database';
        $paths = glob($database . '/migraciones/*.sql') ?: [];
        usort($paths, 'strnatcasecmp');
        self::assertNotEmpty($paths);

        $splitter = new SqlStatementSplitter();
        $files = array_map(
            static fn (string $path): MigrationFile => new MigrationFile(
                basename($path),
                '',
                $splitter->split((string) file_get_contents($path)),
            ),
            $paths,
        );
        $expected = ExpectedEffects::of($files);

        $tables = $this->tablesOf($splitter->split((string) file_get_contents($database . '/schema.sql')));

        $missing = [];
        foreach ($expected->tables() as $table) {
            if (!isset($tables[$table])) {
                $missing[] = $table;
            }
        }
        foreach ($expected->columns() as $table => $columns) {
            foreach ($columns as $column) {
                if (!in_array($column, $tables[$table] ?? [], true)) {
                    $missing[] = $table . '.' . $column;
                }
            }
        }

        self::assertSame([], $missing);
    }

    /**
     * @param list<string> $statements
     *
     * @return array<string, list<string>> Table => column names.
     */
    private function tablesOf(array $statements): array
    {
        $tables = [];
        foreach ($statements as $statement) {
            if (preg_match('/^\s*CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?\s*\((.*)\)/is', $statement, $m) !== 1) {
                continue;
            }
            preg_match_all('/^\s*`?([a-z_][a-z0-9_]*)`?\s+[A-Z]/m', $m[2], $columns);
            $tables[strtolower($m[1])] = $columns[1];
        }

        return $tables;
    }
}
