<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Connector\PullReport;

/**
 * Storage of the timetable, the cursor and the history of the scheduled reads
 * (xplaya_connector_pull_state and xplaya_connector_pull_run). The time is the
 * database's, so every process agrees on when a run is due.
 */
interface PullGatewayInterface
{
    /** Gives an operation a timetable entry, due right now, if it has none. */
    public function ensureState(string $operationId): void;

    /**
     * Operations whose moment has come and that are not already being read.
     *
     * @return list<array{operationId: string, nextRunAt: string, cursor: ?string}>
     */
    public function findDue(): array;

    /** One operation as if it were due now (the "run now" button), unless it is being read. */
    public function findOne(string $operationId): ?array;

    /**
     * Moves the operation to its next moment and marks it as being read. Only
     * one caller wins a given moment. False when someone else already did.
     */
    public function claim(string $operationId, string $expectedNextRunAt, string $newNextRunAt): bool;

    /** Releases the "being read" mark; with $cursor, also stores where the next read starts. */
    public function finish(string $operationId, ?string $cursor, bool $moveCursor): void;

    /** Notes a run in the history. */
    public function recordRun(PullReport $report): void;

    /**
     * Every scheduled read with where it stands, and its latest runs.
     *
     * @return array<string, array{nextRunAt: string, cursor: ?string, running: bool, runs: list<array<string, mixed>>}>
     */
    public function overview(int $runsPerOperation): array;
}
