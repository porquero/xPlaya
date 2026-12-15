<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Connector\OutboundCall;
use Xplaya\Core\Access\Connector\OutboundCallRow;

/**
 * Storage of the outgoing call queue (xplaya_outbound_call). Writing a call
 * goes through the same database connection as the save that caused it, so in
 * atomic mode the call exists if and only if the save is confirmed.
 *
 * The time is the database's, never PHP's: a retry delay and a claim lock are
 * measured on the one clock every process agrees on.
 */
interface OutboundCallGatewayInterface
{
    /**
     * Queues a call. Returns false, and writes nothing, when a call with the
     * same idempotency key already exists: queueing the same thing twice is a
     * no-op.
     */
    public function enqueue(OutboundCall $call): bool;

    /**
     * Takes up to $limit calls that are due and returns the ones this process
     * won. A call is due when it is pending or failed and its time has come,
     * or when it was being sent and its claim expired (the process died). A
     * call is skipped while an older unfinished call exists for the same
     * connector and record, so successive states never arrive reversed.
     *
     * @return list<OutboundCall>
     */
    public function claimDue(int $limit, int $lockSeconds): array;

    public function markDone(string $id, int $httpStatus, string $responseExcerpt): void;

    /** Back to the queue, to be tried again after $delaySeconds. */
    public function markFailed(string $id, ?int $httpStatus, string $error, int $delaySeconds): void;

    /** Finished for good: no more attempts. */
    public function markDead(string $id, ?int $httpStatus, string $error): void;

    /**
     * The queue for the administration screen, newest first.
     *
     * @return list<OutboundCallRow>
     */
    public function search(?string $status, ?string $connectorId, int $limit, int $offset): array;

    public function findRow(string $id): ?OutboundCallRow;

    /** Puts a failed or dead call back in the queue to be sent at once, with its attempts counted from zero. False when it is not in such a state. */
    public function requeue(string $id): bool;

    /** Gives up a pending or failed call for good. False when it is not in such a state. */
    public function discard(string $id, string $note): bool;

    /**
     * Empties the stored body and the answer of calls that finished more than
     * $olderThanDays days ago (an UPDATE, never a DELETE), keeping the line
     * itself as a record that it happened.
     *
     * @return int calls emptied
     */
    public function purgeContent(int $olderThanDays): int;

    /** Notes a problem on a call that otherwise worked, without changing its outcome. */
    public function appendNote(string $id, string $note): void;
}
