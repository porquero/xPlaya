<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * Persistence of the automation run log: one row per (rule, record, trigger
 * key).
 *
 * The unique key on that triple is what makes execution idempotent. A caller
 * that wants to run a rule first claims the run: only the claim that creates
 * the row may execute, any other gets false and skips.
 *
 * In atomic mode the claim happens inside the transaction of the save, so
 * the row exists only if that save was confirmed, and it disappears with a
 * rollback.
 *
 * Run shape in every method that returns one:
 *
 *   id, ruleId, ruleName (a copy taken when the run started), entityName,
 *   recordId, event, executionMode, triggerKey, status
 *   ('running'|'done'|'failed'), currentStep, errorMessage, startedAt,
 *   finishedAt, snapshot (the change that triggered it, as the text the
 *   caller gave to claim(), or null)
 *
 * @phpstan-type Run array{id: string, ruleId: string, ruleName: string, entityName: string, recordId: string, event: string, executionMode: string, triggerKey: string, status: string, currentStep: int, errorMessage: ?string, startedAt: string, finishedAt: ?string, snapshot: ?string}
 */
interface AutomationRunGatewayInterface
{
    /**
     * Creates the run in status 'running', step 0.
     *
     * @return bool true if this call created the run and therefore owns the
     *              execution; false if a run for the same rule, record and
     *              trigger key already exists
     */
    public function claim(
        string $id,
        string $ruleId,
        string $ruleName,
        string $entityName,
        string $recordId,
        string $event,
        string $executionMode,
        string $triggerKey,
        ?string $snapshot = null,
    ): bool;

    public function markStep(string $id, int $step): void;

    public function markDone(string $id): void;

    /**
     * Puts a failed run back in 'running' (clearing its error) so it can be
     * resumed. Conditional on it being failed: of two callers retrying the same
     * run at once, only one gets true.
     */
    public function reopen(string $id): bool;

    /** The message is cut to what the column holds. */
    public function markFailed(string $id, int $step, string $message): void;

    /** @return Run|null */
    public function find(string $id): ?array;

    /**
     * Newest first.
     *
     * @return array<int, Run>
     */
    public function findRecent(int $limit = 50, ?string $status = null): array;
}
