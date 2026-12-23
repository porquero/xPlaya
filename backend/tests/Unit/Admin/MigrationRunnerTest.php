<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Contract\MigrationGatewayInterface;
use Xplaya\Core\Access\Contract\SchemaLockInterface;
use Xplaya\Core\Access\Migration\MigrationFailedException;
use Xplaya\Core\Admin\MigrationRunner;

/** PHP puro: un gateway en memoria y una carpeta temporal con archivos .sql. */
final class MigrationRunnerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/xplaya-mig-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
    }

    public function test_runs_pending_files_in_natural_order_and_records_them(): void
    {
        $this->file('93-b.sql', 'SELECT 93');
        $this->file('120-a.sql', 'SELECT 120');
        $this->file('120b-c.sql', "SELECT '120b'; SELECT 2");
        $gateway = new FakeMigrationGateway(['seed.sql' => 'x']);

        $ran = $this->runner($gateway)->migrate($this->dir);

        $this->assertSame(['93-b.sql', '120-a.sql', '120b-c.sql'], $ran);
        $this->assertSame(['SELECT 93', 'SELECT 120', "SELECT '120b'", 'SELECT 2'], $gateway->executed);
        $this->assertSame([], $this->runner($gateway)->migrate($this->dir), 'la segunda corrida no repite nada');
    }

    public function test_refuses_to_run_on_a_database_with_no_migration_recorded(): void
    {
        $this->file('1-a.sql', 'CREATE TABLE t (id INT)');
        $gateway = new FakeMigrationGateway();

        $this->expectException(MigrationFailedException::class);
        $this->expectExceptionMessage('--baseline');
        try {
            $this->runner($gateway)->migrate($this->dir);
        } finally {
            $this->assertSame([], $gateway->executed);
        }
    }

    public function test_baseline_marks_without_executing_and_can_stop_at_a_file(): void
    {
        $this->file('1-a.sql', 'CREATE TABLE a (id INT)');
        $this->file('2-b.sql', 'CREATE TABLE b (id INT)');
        $this->file('3-c.sql', 'CREATE TABLE c (id INT)');
        $gateway = new FakeMigrationGateway();

        $marked = $this->runner($gateway)->baseline($this->dir, '2-b.sql');

        $this->assertSame(['1-a.sql', '2-b.sql'], $marked);
        $this->assertSame([], $gateway->executed);
        $this->assertSame(['3-c.sql'], $this->runner($gateway)->migrate($this->dir));
    }

    public function test_baseline_refuses_when_the_database_lacks_what_the_files_create(): void
    {
        $this->file('1-a.sql', 'CREATE TABLE xplaya_a (id INT)');
        $this->file('2-b.sql', 'CREATE TABLE xplaya_b (id INT); ALTER TABLE xplaya_a ADD COLUMN extra INT NULL');
        $gateway = new FakeMigrationGateway(existing: ['xplaya_a']);

        try {
            $this->runner($gateway)->baseline($this->dir);
            $this->fail('Debía negarse.');
        } catch (MigrationFailedException $e) {
            $this->assertStringContainsString('tabla xplaya_b', $e->getMessage());
            $this->assertStringContainsString('columna xplaya_a.extra', $e->getMessage());
            $this->assertStringNotContainsString('tabla xplaya_a,', $e->getMessage());
        }

        $this->assertSame([], $gateway->applied(), 'no marca nada si algo falta');
    }

    public function test_baseline_with_force_marks_even_when_something_is_missing(): void
    {
        $this->file('1-a.sql', 'CREATE TABLE xplaya_a (id INT)');
        $gateway = new FakeMigrationGateway(existing: []);

        $this->assertSame(['1-a.sql'], $this->runner($gateway)->baseline($this->dir, null, true));
    }

    public function test_baseline_does_not_expect_a_column_that_a_later_file_drops(): void
    {
        $this->file('1-a.sql', 'CREATE TABLE xplaya_a (id INT); ALTER TABLE xplaya_a ADD COLUMN old_col INT NULL');
        $this->file('2-b.sql', 'ALTER TABLE xplaya_a DROP COLUMN old_col');
        $gateway = new FakeMigrationGateway(existing: ['xplaya_a']);

        $this->assertSame(['1-a.sql', '2-b.sql'], $this->runner($gateway)->baseline($this->dir));
    }

    public function test_baseline_only_checks_the_files_it_is_about_to_mark(): void
    {
        $this->file('1-a.sql', 'CREATE TABLE xplaya_a (id INT)');
        $this->file('2-b.sql', 'CREATE TABLE xplaya_b (id INT)');
        $gateway = new FakeMigrationGateway(existing: ['xplaya_a']);

        $this->assertSame(['1-a.sql'], $this->runner($gateway)->baseline($this->dir, '1-a.sql'));
    }

    public function test_a_file_edited_after_it_ran_blocks_everything(): void
    {
        $this->file('1-a.sql', 'SELECT 1');
        $gateway = new FakeMigrationGateway();
        $runner = $this->runner($gateway);
        $runner->baseline($this->dir);
        $this->file('1-a.sql', 'SELECT 2');
        $this->file('2-b.sql', 'SELECT 3');

        $this->expectException(MigrationFailedException::class);
        $this->expectExceptionMessage('1-a.sql');
        $runner->migrate($this->dir);
    }

    public function test_line_endings_do_not_change_the_checksum(): void
    {
        $this->file('1-a.sql', "SELECT 1;\nSELECT 2;\n");
        $gateway = new FakeMigrationGateway();
        $runner = $this->runner($gateway);
        $runner->baseline($this->dir);
        $this->file('1-a.sql', "SELECT 1;\r\nSELECT 2;\r\n");

        $this->assertSame([], $runner->status($this->dir)['changed']);
    }

    public function test_stops_at_the_first_failure_and_records_nothing_for_that_file(): void
    {
        $this->file('1-a.sql', 'SELECT 1');
        $this->file('2-b.sql', 'SELECT 2; BOOM; SELECT 3');
        $this->file('3-c.sql', 'SELECT 4');
        $gateway = new FakeMigrationGateway(['0-seed.sql' => 'x'], failOn: 'BOOM');

        try {
            $this->runner($gateway)->migrate($this->dir);
            $this->fail('Debía fallar.');
        } catch (MigrationFailedException $e) {
            $this->assertStringContainsString('2-b.sql en la sentencia 2 de 3', $e->getMessage());
        }

        $this->assertSame(['SELECT 1', 'SELECT 2'], $gateway->executed);
        $this->assertSame(['0-seed.sql', '1-a.sql'], array_keys($gateway->applied()));
    }

    public function test_does_not_run_when_another_migration_holds_the_lock(): void
    {
        $this->file('1-a.sql', 'SELECT 1');
        $gateway = new FakeMigrationGateway(['0-seed.sql' => 'x']);
        $runner = new MigrationRunner($gateway, new FakeLock(false));

        $this->expectException(MigrationFailedException::class);
        $runner->migrate($this->dir);
    }

    private function runner(FakeMigrationGateway $gateway): MigrationRunner
    {
        return new MigrationRunner($gateway, new FakeLock(true));
    }

    private function file(string $name, string $content): void
    {
        file_put_contents($this->dir . '/' . $name, $content);
    }
}

final class FakeLock implements SchemaLockInterface
{
    public function __construct(private readonly bool $free)
    {
    }

    public function acquire(string $resource, float $ttlSeconds): bool
    {
        return $this->free;
    }

    public function release(string $resource): void
    {
    }
}

final class FakeMigrationGateway implements MigrationGatewayInterface
{
    /** @var list<string> */
    public array $executed = [];

    /**
     * @param array<string, string> $applied
     * @param list<string>|null     $existing "tabla" or "tabla.columna" present in the database; null = everything exists
     */
    public function __construct(
        private array $applied = [],
        private readonly ?string $failOn = null,
        private readonly ?array $existing = null,
    ) {
    }

    public function allowLongIdle(): void
    {
    }

    public function tableExists(string $table): bool
    {
        return $this->existing === null || in_array($table, $this->existing, true);
    }

    public function columnExists(string $table, string $column): bool
    {
        return $this->existing === null || in_array($table . '.' . $column, $this->existing, true);
    }

    public function ensureTable(): void
    {
    }

    public function applied(): array
    {
        return $this->applied;
    }

    public function execute(string $statement): void
    {
        if ($statement === $this->failOn) {
            throw new \RuntimeException('syntax error');
        }
        $this->executed[] = $statement;
    }

    public function record(string $name, string $checksum): void
    {
        $this->applied[$name] = $checksum;
    }
}
