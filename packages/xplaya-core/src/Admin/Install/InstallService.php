<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\Install;

use Xplaya\Core\Access\Contract\InstallConfigWriterInterface;
use Xplaya\Core\Access\Contract\InstallDatabaseInterface;
use Xplaya\Core\Access\Contract\PostInstallInterface;
use Xplaya\Core\Access\Install\InstallException;
use Xplaya\Core\Access\Install\InstallInput;
use Xplaya\Core\Access\Install\InstallState;
use Xplaya\Core\Access\Migration\MigrationFolder;

/**
 * Installs an instance: schema, the data every installation needs, the first
 * administrator, the regional settings and the configuration file. It runs
 * once: afterwards a marker file, the configuration and the tables themselves
 * each refuse a second run. The web screen and the console share it.
 */
final class InstallService
{
    public function __construct(
        private readonly InstallDatabaseInterface $database,
        private readonly InstallConfigWriterInterface $config,
        private readonly PostInstallInterface $postInstall,
        private readonly string $databaseDir,
        private readonly string $projectDir,
    ) {
    }

    /**
     * @param string|null $currentDatabaseUrl The DATABASE_URL the instance has now.
     *
     * @return list<string> Steps left to run by hand (see PostInstallInterface).
     */
    public function install(InstallInput $input, ?string $currentDatabaseUrl): array
    {
        if (InstallState::isInstalled($this->projectDir, $currentDatabaseUrl)) {
            throw new InstallException('installed');
        }

        $errors = $input->errors();
        if ($errors !== []) {
            throw new InstallException('fields', fieldErrors: $errors);
        }

        $lock = $this->lock();
        try {
            $serverVersion = $this->database->open($input);
            if ($this->database->hasEngineTables()) {
                throw new InstallException('database_not_empty');
            }
            $this->database->assertCanCreateTables();

            try {
                $env = $this->write($input, $serverVersion);
            } catch (\Throwable $e) {
                $this->database->dropEngineTables();

                throw $e instanceof InstallException ? $e : new InstallException('failed', $e->getMessage());
            }

            if (@file_put_contents($this->projectDir . '/' . InstallState::MARKER, date(DATE_ATOM) . "\n") === false) {
                // The configuration written above already closes the installer.
                $pending = ['marker'];
            }
            @unlink($this->projectDir . '/var/install.key');

            return [...($pending ?? []), ...$this->postInstall->run($env)];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array<string, string> */
    private function write(InstallInput $input, string $serverVersion): array
    {
        $this->database->loadSqlFile($this->databaseDir . '/schema.sql');
        $this->database->loadSqlFile($this->databaseDir . '/seed_base.sql');
        $this->database->createAdministrator(
            $input->adminName,
            $input->adminEmail,
            $input->adminPasswordHash !== '' ? $input->adminPasswordHash : password_hash($input->adminPassword, PASSWORD_BCRYPT),
        );
        $this->database->saveRegionalSettings($input);
        // schema.sql already has the final shape: there is nothing to run.
        $this->database->markMigrationsApplied(MigrationFolder::read($this->databaseDir . '/migraciones'));

        return $this->config->write($input, $serverVersion);
    }

    /** @return resource */
    private function lock()
    {
        $dir = $this->projectDir . '/var';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $handle = @fopen($dir . '/install.flock', 'c');
        if ($handle === false) {
            throw new InstallException('not_writable', 'var');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            throw new InstallException('running');
        }

        return $handle;
    }
}
