<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Install;

use PDO;
use Xplaya\Core\Access\Contract\InstallDatabaseInterface;
use Xplaya\Core\Access\Install\InstallException;
use Xplaya\Core\Access\Install\InstallInput;
use Xplaya\Core\Access\Meta\TableNaming;
use Xplaya\Core\Access\Migration\SqlStatementSplitter;
use Xplaya\Core\Infrastructure\Persistence\PdoMigrationGateway;

/**
 * Opens its own connection with the credentials typed in the installer: at
 * that moment the application has no database configured yet.
 */
final class PdoInstallDatabase implements InstallDatabaseInterface
{
    private ?PDO $pdo = null;

    public function __construct(private readonly TableNaming $naming = new TableNaming())
    {
    }

    public function open(InstallInput $input): string
    {
        try {
            $this->pdo = new PDO(
                sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $input->dbHost, (int) $input->dbPort, $input->dbName),
                $input->dbUser,
                $input->dbPassword,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10],
            );
            $version = (string) $this->pdo->query('SELECT VERSION()')->fetchColumn();
        } catch (\PDOException $e) {
            throw new InstallException('connection', $e->getMessage());
        }

        return self::serverVersion($version);
    }

    /** "10.11.14-MariaDB-0ubuntu" => "10.11.14-MariaDB"; refuses servers that are too old. */
    public static function serverVersion(string $version): string
    {
        $maria = stripos($version, 'mariadb') !== false;
        // Old protocols prefix MariaDB versions with "5.5.5-".
        $clean = preg_replace('/^5\.5\.5-/', '', $version) ?? $version;
        if (preg_match('/^\d+\.\d+\.\d+/', $clean, $m) !== 1 || version_compare($m[0], $maria ? '10.6.0' : '8.0.0', '<')) {
            throw new InstallException('server_version', $version);
        }

        return $maria ? $m[0] . '-MariaDB' : $m[0];
    }

    public function hasEngineTables(): bool
    {
        return $this->engineTables() !== [];
    }

    public function assertCanCreateTables(): void
    {
        $probe = $this->naming->physical('install_probe');
        try {
            $this->pdo()->exec("CREATE TABLE {$probe} (id INT) ENGINE=InnoDB");
            $this->pdo()->exec("DROP TABLE {$probe}");
        } catch (\PDOException $e) {
            throw new InstallException('privileges', $e->getMessage());
        }
    }

    public function loadSqlFile(string $path): void
    {
        $sql = @file_get_contents($path);
        if ($sql === false) {
            throw new InstallException('missing_file', basename($path));
        }
        if (str_starts_with($sql, "\xEF\xBB\xBF")) {
            $sql = substr($sql, 3);
        }
        foreach ((new SqlStatementSplitter())->split($sql) as $statement) {
            $this->pdo()->exec($statement);
        }
    }

    public function createAdministrator(string $name, string $email, string $passwordHash): void
    {
        $id = bin2hex(random_bytes(9));
        $this->pdo()->prepare(
            "INSERT INTO {$this->naming->physical('user')} (id, name, email, user_type, password_hash, is_admin)
             VALUES (?, ?, ?, 'regular', ?, 1)"
        )->execute([$id, $name, $email, $passwordHash]);
        $this->pdo()->prepare("INSERT INTO {$this->naming->physical('user_role')} (user_id, role_id) VALUES (?, 'role-admin')")
            ->execute([$id]);
    }

    public function saveRegionalSettings(InstallInput $input): void
    {
        $currencyId = 'moneda-' . strtolower($input->currencyCode);
        $this->pdo()->prepare(
            "INSERT INTO {$this->naming->physical('moneda')} (id, name, codigo, tasa_conversion, simbolo)
             VALUES (?, ?, ?, 1.00, ?)"
        )->execute([$currencyId, $input->currencyName, $input->currencyCode, $input->currencySymbol]);
        $this->pdo()->prepare(
            "INSERT INTO {$this->naming->physical('system_setting')} (id, base_currency_id, date_format, time_format, time_zone)
             VALUES (1, ?, ?, ?, ?)"
        )->execute([$currencyId, $input->dateFormat, $input->timeFormat, $input->timeZone]);
    }

    public function markMigrationsApplied(array $files): void
    {
        $gateway = new PdoMigrationGateway($this->pdo(), $this->naming);
        $gateway->ensureTable();
        $applied = $gateway->applied();
        foreach ($files as $file) {
            if (!isset($applied[$file->name])) {
                $gateway->record($file->name, $file->checksum);
            }
        }
    }

    public function dropEngineTables(): void
    {
        foreach ($this->engineTables() as $table) {
            $this->pdo()->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`');
        }
    }

    /** @return list<string> */
    private function engineTables(): array
    {
        $statement = $this->pdo()->prepare(
            'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?'
        );
        $statement->execute([addcslashes($this->naming->physical(''), '_%\\') . '%']);

        return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    private function pdo(): PDO
    {
        return $this->pdo ?? throw new \LogicException('open() has to be called first.');
    }
}
