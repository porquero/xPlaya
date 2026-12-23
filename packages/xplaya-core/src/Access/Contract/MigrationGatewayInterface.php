<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * The control table of the schema migrations (which .sql files of
 * database/migraciones/ this instance already ran) and the one door through
 * which their statements reach the database.
 */
interface MigrationGatewayInterface
{
    /** Stops the server from dropping the connection while it sits idle. */
    public function allowLongIdle(): void;

    /** Creates the control table when it does not exist yet. */
    public function ensureTable(): void;

    /** @return array<string, string> File name => checksum it had when it ran. */
    public function applied(): array;

    /** Runs one statement. Throws when the database rejects it. */
    public function execute(string $statement): void;

    public function record(string $name, string $checksum): void;

    public function tableExists(string $table): bool;

    public function columnExists(string $table, string $column): bool;
}
