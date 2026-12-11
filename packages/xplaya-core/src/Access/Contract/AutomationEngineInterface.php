<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Automation\AutomationMode;
use Xplaya\Core\Access\Automation\ChangeKind;
use Xplaya\Core\Access\Automation\RecordChange;
use Xplaya\Core\Access\Automation\RuleResult;

/**
 * Runs the automation rules a save triggers. DataAccess calls it after every
 * create, update and delete: for the atomic rules from inside the transaction
 * of the save, for the eventual ones right after it is confirmed.
 */
interface AutomationEngineInterface
{
    /**
     * Whether any active rule would be considered for this kind of change in
     * this mode. A cheap check so a save with no rules does not pay for
     * loading the record before and after it.
     */
    public function handles(string $entityName, ChangeKind $kind, AutomationMode $mode): bool;

    /**
     * Runs the active rules of the changed entity that match this kind of
     * change and run in $mode, as the system actor.
     *
     * Atomic mode lets the first failure escape as an AutomationRuleException,
     * so the caller's transaction rolls back and the save fails with it.
     * Eventual mode never throws for a rule's failure: it logs it and goes on
     * to the next rule, and the result says what happened.
     *
     * A write the engine itself makes starts the rules of the record it touches
     * (the entity's formula has already run by then). The same rule never runs
     * again on a record it is already running for, and the chain is capped at a
     * few levels so two rules can never feed each other forever.
     *
     * @return array<int, RuleResult> One per rule that was considered, in execution order.
     * @throws \Xplaya\Core\Access\Exception\AutomationRuleException In atomic mode, when a rule fails.
     */
    public function run(RecordChange $change, AutomationMode $mode): array;

    /**
     * Resumes an eventual run that failed, from the step that failed, with the
     * same before and after it first saw. The steps that already finished are
     * not run again. Conditions are not evaluated again: they held when the
     * run started.
     *
     * The rule is read as it is now: if an administrator changed its actions
     * since, the steps are counted on the new list.
     *
     * @throws \InvalidArgumentException When the run does not exist, is not a failed eventual run, has no stored
     *         snapshot (it was recorded before snapshots existed), its rule no longer exists, or someone else is already
     *         retrying it.
     */
    public function retry(string $runId): RuleResult;

    /**
     * Runs one scheduled rule against one record, as the system actor and in
     * its own transaction. The change must be of kind Scheduled.
     */
    public function runScheduled(string $ruleId, RecordChange $change): RuleResult;
}
