<?php

declare(strict_types=1);

namespace Xplaya\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;
use Xplaya\Core\Access\Contract\PostInstallInterface;
use Xplaya\Core\Access\Install\InstallException;
use Xplaya\Core\Access\Install\InstallInput;
use Xplaya\Core\Access\Migration\SqlStatementSplitter;
use Xplaya\Core\Admin\Install\InstallService;
use Xplaya\Core\Infrastructure\Install\EnvFileWriter;
use Xplaya\Core\Infrastructure\Install\PdoInstallDatabase;
use Xplaya\Core\Infrastructure\Persistence\DatabaseUrlEnvProcessor;

/**
 * Installs for real into the test database, which is emptied first, with the
 * project directory replaced by a temporary one.
 */
final class InstallServiceTest extends TestCase
{
    private const DATABASE_DIR = __DIR__ . '/../../../database';

    private string $projectDir;
    private PDO $pdo;
    /** @var array{host: string, port: string, name: string, user: string, password: string} */
    private array $db;

    protected function setUp(): void
    {
        $url = parse_url(DatabaseUrlEnvProcessor::normalize((string) ($_SERVER['DATABASE_URL'] ?? '')));
        $this->db = [
            'host' => $url['host'] ?? '127.0.0.1',
            'port' => (string) ($url['port'] ?? 3306),
            'name' => ltrim($url['path'] ?? '', '/'),
            'user' => rawurldecode($url['user'] ?? ''),
            'password' => rawurldecode($url['pass'] ?? ''),
        ];
        // Never anything but a disposable database: this empties it.
        if (!str_ends_with($this->db['name'], '_test')) {
            self::markTestSkipped('Necesita DATABASE_URL apuntando a una base *_test.');
        }
        try {
            $this->pdo = new PDO(
                "mysql:host={$this->db['host']};port={$this->db['port']};dbname={$this->db['name']};charset=utf8mb4",
                $this->db['user'],
                $this->db['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );
        } catch (\PDOException) {
            self::markTestSkipped('Sin base de datos de prueba.');
        }
        $this->emptyDatabase();

        $this->projectDir = sys_get_temp_dir() . '/xplaya-install-' . bin2hex(random_bytes(4));
        mkdir($this->projectDir . '/config', 0775, true);
        mkdir($this->projectDir . '/var');
        file_put_contents($this->projectDir . '/var/install.key', 'key');
        file_put_contents($this->projectDir . '/.env.local', "OTRA=1\nAPP_ENV=dev\n");
    }

    protected function tearDown(): void
    {
        foreach (['config/installed.lock', 'var/install.key', 'var/install.flock', '.env.local'] as $file) {
            @unlink($this->projectDir . '/' . $file);
        }
        @rmdir($this->projectDir . '/config');
        @rmdir($this->projectDir . '/var');
        @rmdir($this->projectDir);
    }

    public function test_installs_once_and_leaves_the_instance_ready(): void
    {
        $pending = $this->service()->install($this->input(), null);

        self::assertSame([], $pending);
        self::assertSame('1', (string) $this->scalar("SELECT COUNT(*) FROM xplaya_user WHERE email = 'ana@example.org' AND is_admin = 1"));
        self::assertTrue(password_verify('una-clave-larga', (string) $this->scalar("SELECT password_hash FROM xplaya_user WHERE email = 'ana@example.org'")));
        self::assertSame('role-admin', $this->scalar("SELECT role_id FROM xplaya_user_role"));
        self::assertSame('moneda-clp', $this->scalar('SELECT base_currency_id FROM xplaya_system_setting WHERE id = 1'));
        self::assertSame(
            (string) count(glob(self::DATABASE_DIR . '/migraciones/*.sql') ?: []),
            (string) $this->scalar('SELECT COUNT(*) FROM xplaya_migration'),
        );
        self::assertSame('0', (string) $this->scalar("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'xplaya_account'"));

        $env = (new Dotenv())->parse((string) file_get_contents($this->projectDir . '/.env.local'));
        self::assertSame('1', $env['OTRA']);
        self::assertSame('prod', $env['APP_ENV']);
        self::assertSame(64, strlen($env['APP_SECRET']));
        self::assertStringContainsString('@' . $this->db['host'] . ':', $env['DATABASE_URL']);
        self::assertFileExists($this->projectDir . '/config/installed.lock');
        self::assertFileDoesNotExist($this->projectDir . '/var/install.key');

        $this->assertRefused('installed', $this->service(), null);
    }

    public function test_a_new_installation_has_the_data_the_migrations_add(): void
    {
        $this->service()->install($this->input(), null);
        $before = $this->rowCounts();

        foreach (glob(self::DATABASE_DIR . '/migraciones/*.sql') ?: [] as $file) {
            foreach ((new SqlStatementSplitter())->split((string) file_get_contents($file)) as $statement) {
                $code = ltrim((string) preg_replace('#^\s*(--[^\n]*\n|/\*.*?\*/)\s*#s', '', $statement));
                while (str_starts_with($code, '--')) {
                    $code = ltrim((string) preg_replace('/^--[^\n]*\n?/', '', $code));
                }
                // Not expected: what the example data brings (Account,
                // Contact) and the old action buttons, retired later.
                $unwanted = preg_match("/'(Account|Contact|Task\.actions|Task\.response)\b|fd-task-actions/", $code) === 1;
                if (!$unwanted && preg_match('/^INSERT\s+IGNORE/i', $code) === 1) {
                    try {
                        $this->pdo->exec($code);
                    } catch (\PDOException $e) {
                        // A later migration retired that column or table.
                        if (!in_array($e->getCode(), ['42S22', '42S02'], true)) {
                            throw $e;
                        }
                    }
                }
            }
        }

        $added = [];
        foreach ($this->rowCounts() as $table => $count) {
            if ($count !== $before[$table]) {
                $added[$table] = $count - $before[$table];
            }
        }

        self::assertSame([], $added, 'Filas que solo traen las migraciones: faltan en schema.sql o seed_base.sql.');
    }

    public function test_refuses_a_database_that_already_has_the_tables(): void
    {
        $this->pdo->exec('CREATE TABLE xplaya_user (id INT)');

        $this->assertRefused('database_not_empty', $this->service(), null);
        self::assertSame('1', (string) $this->scalar("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'xplaya_user'"));
    }

    public function test_refuses_a_configured_instance_without_connecting(): void
    {
        $this->assertRefused('installed', $this->service(), 'mysql://a:b@127.0.0.1/c');
    }

    public function test_a_failure_leaves_the_database_empty_so_it_can_be_tried_again(): void
    {
        mkdir($this->projectDir . '/.env.local.tmp');
        try {
            $this->assertRefused('not_writable', $this->service(), null);
        } finally {
            rmdir($this->projectDir . '/.env.local.tmp');
        }

        self::assertSame('0', (string) $this->scalar('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'));
        self::assertFileDoesNotExist($this->projectDir . '/config/installed.lock');
    }

    private function assertRefused(string $reason, InstallService $service, ?string $databaseUrl): void
    {
        try {
            $service->install($this->input(), $databaseUrl);
            self::fail('Se esperaba el rechazo ' . $reason);
        } catch (InstallException $e) {
            self::assertSame($reason, $e->reason, $e->getMessage());
        }
    }

    private function service(): InstallService
    {
        $postInstall = new class implements PostInstallInterface {
            public function run(array $env): array
            {
                return [];
            }
        };

        return new InstallService(
            new PdoInstallDatabase(),
            new EnvFileWriter($this->projectDir),
            $postInstall,
            self::DATABASE_DIR,
            $this->projectDir,
        );
    }

    private function input(): InstallInput
    {
        return InstallInput::fromArray([
            'dbHost' => $this->db['host'],
            'dbPort' => $this->db['port'],
            'dbName' => $this->db['name'],
            'dbUser' => $this->db['user'],
            'dbPassword' => $this->db['password'],
            'adminName' => 'Ana',
            'adminEmail' => 'ana@example.org',
            'adminPassword' => 'una-clave-larga',
            'timeZone' => 'America/Santiago',
            'currencyCode' => 'CLP',
            'currencyName' => 'Peso Chileno',
            'currencySymbol' => '$',
        ]);
    }

    private function emptyDatabase(): void
    {
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $this->pdo->exec('DROP TABLE `' . $table . '`');
        }
    }

    /** @return array<string, int> */
    private function rowCounts(): array
    {
        $counts = [];
        foreach ($this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $counts[(string) $table] = (int) $this->scalar('SELECT COUNT(*) FROM `' . $table . '`');
        }

        return $counts;
    }

    private function scalar(string $sql): mixed
    {
        return $this->pdo->query($sql)->fetchColumn();
    }
}
