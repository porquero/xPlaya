<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Install\InstallInput;
use Xplaya\Core\Access\Migration\MigrationFile;

/** The database being installed. It only exists while the installer runs. */
interface InstallDatabaseInterface
{
    /**
     * Connects and checks the server is good enough.
     *
     * @return string The serverVersion to put in the database URL.
     */
    public function open(InstallInput $input): string;

    public function hasEngineTables(): bool;

    public function assertCanCreateTables(): void;

    public function loadSqlFile(string $path): void;

    public function createAdministrator(string $name, string $email, string $passwordHash): void;

    public function saveRegionalSettings(InstallInput $input): void;

    /** @param list<MigrationFile> $files */
    public function markMigrationsApplied(array $files): void;

    /** Undo: only ever called on a database that had no engine tables before. */
    public function dropEngineTables(): void;
}
