<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

use Xplaya\Core\Access\Contract\AutomationEngineInterface;
use Xplaya\Core\Access\Contract\AutomationRuleGatewayInterface;
use Xplaya\Core\Access\Contract\AutomationRunGatewayInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\SystemActorProviderInterface;
use Xplaya\Core\Access\Exception\AutomationRuleException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\UserContext;

/**
 * Runs the automation rules a save triggers.
 *
 * For each active rule of the changed entity that matches the kind of change
 * and the mode: parse it, check its conditions, claim the run, execute the
 * actions in order, log the outcome. The claim is a row keyed by (rule, record,
 * trigger key): whoever inserts it owns the execution, so the same trigger can
 * never run a rule twice.
 *
 * How a failure ends depends on the mode. Atomic: the exception escapes, and
 * the transaction the caller opened rolls back with the claim and everything
 * the rule had written - the rule's failure IS the save's failure. Eventual:
 * the save is already confirmed, so the failure is logged on the run and the
 * engine goes on to the next rule.
 *
 * The engine does not open transactions. Whoever calls it decides where it
 * runs; that is the point of having two modes.
 */
final class AutomationEngine implements AutomationEngineInterface
{
    /** True while the engine is executing: anything it writes must not start it again. */
    private bool $running = false;

    public function __construct(
        private readonly AutomationRuleGatewayInterface $rules,
        private readonly AutomationRunGatewayInterface $runs,
        private readonly EntityMetaProviderInterface $entities,
        private readonly SystemActorProviderInterface $systemActor,
        private readonly IdGeneratorInterface $ids,
        private readonly AutomationRuleParser $parser,
        private readonly ConditionEvaluator $conditions,
        private readonly ActionRunner $actions,
    ) {
    }

    public function handles(string $entityName, ChangeKind $kind, AutomationMode $mode): bool
    {
        return !$this->running && $this->candidates($entityName, $kind, $mode) !== [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function candidates(string $entityName, ChangeKind $kind, AutomationMode $mode): array
    {
        return array_values(array_filter(
            $this->rules->findActive($entityName, $kind->ruleEvents()),
            static fn (array $rule): bool => $rule['executionMode'] === $mode->value,
        ));
    }

    public function run(RecordChange $change, AutomationMode $mode): array
    {
        if ($this->running) {
            return [];
        }

        $candidates = $this->candidates($change->entityName, $change->kind, $mode);

        if ($candidates === []) {
            return [];
        }

        $meta = $this->entities->get($change->entityName);
        $actor = $this->systemActor->actor();

        $this->running = true;
        try {
            $results = [];
            foreach ($candidates as $row) {
                $results[] = $this->runRule($row, $meta, $change, $mode, $actor);
            }

            return $results;
        } finally {
            $this->running = false;
        }
    }

    /**
     * @param array<string, mixed> $row A rule as the rule gateway returns it.
     */
    private function runRule(array $row, EntityMeta $meta, RecordChange $change, AutomationMode $mode, UserContext $actor): RuleResult
    {
        $ruleId = (string) $row['id'];
        $ruleName = (string) $row['name'];
        $runId = null;
        $step = 0;

        try {
            $rule = $this->parser->parseRule($row);

            if (!$this->conditions->matches($rule->conditions, $meta, $change)) {
                return RuleResult::skipped($ruleId, $ruleName, RuleResult::REASON_CONDITIONS);
            }

            $runId = $this->ids->generate();
            if (!$this->runs->claim($runId, $ruleId, $ruleName, $change->entityName, $change->recordId, $rule->event, $mode->value, $change->triggerKey)) {
                return RuleResult::skipped($ruleId, $ruleName, RuleResult::REASON_CLAIMED);
            }

            $context = new ExecutionContext($actor, $change);
            $scope = new Scope($change->entityName, $change->recordId, $change->current());

            foreach ($rule->actions as $index => $action) {
                $step = $index + 1;
                $this->actions->run($action, $scope, $context);
                $this->runs->markStep($runId, $step);
            }

            $this->runs->markDone($runId);

            return RuleResult::done($ruleId, $ruleName, count($rule->actions));
        } catch (\Throwable $e) {
            if ($mode === AutomationMode::Atomic) {
                throw new AutomationRuleException($ruleId, $ruleName, $step, $e->getMessage(), $e);
            }

            $this->logFailure($runId, $row, $change, $mode, $step, $e);

            return RuleResult::failed($ruleId, $ruleName, $step, $e->getMessage());
        }
    }

    /**
     * Leaves a trace of an eventual failure, even one that happened before the
     * run was claimed (a broken definition): without it the failure would be
     * invisible. Logging must never be what takes the engine down, so a failure
     * to log is swallowed.
     *
     * @param array<string, mixed> $row
     */
    private function logFailure(?string $runId, array $row, RecordChange $change, AutomationMode $mode, int $step, \Throwable $error): void
    {
        try {
            if ($runId === null) {
                $runId = $this->ids->generate();
                if (!$this->runs->claim($runId, (string) $row['id'], (string) $row['name'], $change->entityName, $change->recordId, (string) ($row['event'] ?? ''), $mode->value, $change->triggerKey)) {
                    return;
                }
            }

            $this->runs->markFailed($runId, $step, $error->getMessage());
        } catch (\Throwable) {
            // See above.
        }
    }
}
