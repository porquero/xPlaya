<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

use Xplaya\Core\Access\Contract\AutomationEngineInterface;
use Xplaya\Core\Access\Contract\AutomationRuleGatewayInterface;
use Xplaya\Core\Access\Contract\AutomationRunGatewayInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\IdGeneratorInterface;
use Xplaya\Core\Access\Contract\SystemActorProviderInterface;
use Xplaya\Core\Access\Contract\TransactionRunnerInterface;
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
    /**
     * How many rules may be nested: a rule's own writes start the rules of the
     * records they touch, and those start others. Going deeper than this is an
     * error (a failure of the rule, never a silent stop).
     */
    public const MAX_DEPTH = 5;

    /** @var array<string, true> "ruleId|recordId" of every rule running right now, to refuse a loop. */
    private array $active = [];

    public function __construct(
        private readonly AutomationRuleGatewayInterface $rules,
        private readonly AutomationRunGatewayInterface $runs,
        private readonly EntityMetaProviderInterface $entities,
        private readonly SystemActorProviderInterface $systemActor,
        private readonly IdGeneratorInterface $ids,
        private readonly AutomationRuleParser $parser,
        private readonly ConditionEvaluator $conditions,
        private readonly ActionRunner $actions,
        private readonly TransactionRunnerInterface $transactions,
        private readonly ?RecordLookup $lookup = null,
        private readonly ?ActiveRule $activeRule = null,
    ) {
    }

    public function handles(string $entityName, ChangeKind $kind, AutomationMode $mode): bool
    {
        return $this->candidates($entityName, $kind, $mode) !== [];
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
        $candidates = $this->candidates($change->entityName, $change->kind, $mode);

        if ($candidates === []) {
            return [];
        }

        $meta = $this->entities->get($change->entityName);
        $actor = $this->systemActor->actor();

        $results = [];
        foreach ($candidates as $row) {
            $results[] = $this->runRule($row, $meta, $change, $mode, $actor);
        }

        return $results;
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

        $activeKey = $ruleId . '|' . $change->recordId;
        if (isset($this->active[$activeKey])) {
            return RuleResult::skipped($ruleId, $ruleName, RuleResult::REASON_CYCLE);
        }

        try {
            if (count($this->active) >= self::MAX_DEPTH) {
                throw new \LogicException(sprintf('Las reglas se encadenaron más de %d niveles; revisa que no se disparen entre sí sin fin.', self::MAX_DEPTH));
            }

            $rule = $this->parser->parseRule($row);

            if (!$this->conditions->matches($rule->conditions, $meta, $change, $this->lookup?->forActor($actor))) {
                return RuleResult::skipped($ruleId, $ruleName, RuleResult::REASON_CONDITIONS);
            }

            $runId = $this->ids->generate();
            if (!$this->runs->claim($runId, $ruleId, $ruleName, $change->entityName, $change->recordId, $rule->event, $mode->value, $change->triggerKey, $change->toSnapshot())) {
                return RuleResult::skipped($ruleId, $ruleName, RuleResult::REASON_CLAIMED);
            }

            $this->active[$activeKey] = true;

            return $this->execute($rule, $runId, $change, $mode, $actor, 0, $step);
        } catch (\Throwable $e) {
            if ($mode === AutomationMode::Atomic) {
                // A failure that already names its own rule came from a rule
                // started by one of this rule's writes: it keeps its own rule
                // and message, instead of being blamed on this one.
                if ($e instanceof AutomationRuleException) {
                    throw $e;
                }

                throw new AutomationRuleException($ruleId, $ruleName, $step, $e->getMessage(), $e);
            }

            $message = $this->describe($e);
            $this->logFailure($runId, $row, $change, $mode, $step, $message);

            return RuleResult::failed($ruleId, $ruleName, $step, $message);
        } finally {
            unset($this->active[$activeKey]);
        }
    }

    /**
     * Runs the actions of a claimed run, from index $from. $step is updated as
     * it goes, so a caller that catches a failure knows which step it was.
     *
     * In eventual mode each action is its own transaction: a step that fails
     * leaves nothing behind, so resuming from it later cannot apply half of it
     * twice. In atomic mode the whole save is already one transaction.
     */
    private function execute(AutomationRule $rule, string $runId, RecordChange $change, AutomationMode $mode, UserContext $actor, int $from, int &$step): RuleResult
    {
        $context = new ExecutionContext($actor, $change, $this->lookup?->forActor($actor));
        $context->ruleId = $rule->id;
        $scope = new Scope($change->entityName, $change->recordId, $change->current());

        foreach ($rule->actions as $index => $action) {
            if ($index < $from) {
                continue;
            }

            $step = $index + 1;
            $context->step = $step;
            $perform = fn () => $this->activeRule !== null
                ? $this->activeRule->during($rule->id, fn () => $this->actions->run($action, $scope, $context))
                : $this->actions->run($action, $scope, $context);
            if ($mode === AutomationMode::Eventual) {
                $this->transactions->transactional($perform);
            } else {
                $perform();
            }
            $this->runs->markStep($runId, $step);
        }

        $this->runs->markDone($runId);

        return RuleResult::done($rule->id, $rule->name, count($rule->actions));
    }

    public function runScheduled(string $ruleId, RecordChange $change): RuleResult
    {
        $row = $this->rules->find($ruleId)
            ?? throw new \InvalidArgumentException('La regla no existe.');

        return $this->runRule($row, $this->entities->get($change->entityName), $change, AutomationMode::Eventual, $this->systemActor->actor());
    }

    public function retry(string $runId): RuleResult
    {
        $run = $this->runs->find($runId)
            ?? throw new \InvalidArgumentException('La ejecución no existe.');

        if ($run['status'] !== 'failed' || $run['executionMode'] !== AutomationMode::Eventual->value) {
            throw new \InvalidArgumentException('Solo se puede reintentar una ejecución eventual que falló.');
        }
        if ($run['snapshot'] === null) {
            throw new \InvalidArgumentException('Esta ejecución se registró antes de guardar el cambio que la disparó, y no se puede reintentar.');
        }

        $row = $this->rules->find($run['ruleId'])
            ?? throw new \InvalidArgumentException('La regla de esta ejecución ya no existe.');

        if (!$this->runs->reopen($runId)) {
            throw new \InvalidArgumentException('Otra persona ya está reintentando esta ejecución.');
        }

        // The step that failed is the one to run again; the ones before it are done.
        $from = max(0, $run['currentStep'] - 1);
        $step = $run['currentStep'];
        $change = RecordChange::fromSnapshot($run['snapshot'], $run['entityName'], $run['recordId'], $run['triggerKey']);

        $activeKey = (string) $row['id'] . '|' . $run['recordId'];
        $this->active[$activeKey] = true;
        try {
            $rule = $this->parser->parseRule($row);

            return $this->execute($rule, $runId, $change, AutomationMode::Eventual, $this->systemActor->actor(), $from, $step);
        } catch (\Throwable $e) {
            $message = $this->describe($e);
            $this->runs->markFailed($runId, $step, $message);

            return RuleResult::failed((string) $row['id'], (string) $row['name'], $step, $message);
        } finally {
            unset($this->active[$activeKey]);
        }
    }

    /**
     * What the run log says about a failure. A refusal on purpose by ANOTHER
     * rule (one this rule's writes started) carries only its message, so the
     * log names the rule that refused; otherwise the message would read as if
     * this rule had said it.
     */
    private function describe(\Throwable $error): string
    {
        if ($error instanceof AutomationRuleException && $error->getPrevious() instanceof RuleRejectedException) {
            return sprintf('La regla "%s" rechazó el guardado: %s', $error->ruleName, $error->getMessage());
        }

        return $error->getMessage();
    }

    /**
     * Leaves a trace of an eventual failure, even one that happened before the
     * run was claimed (a broken definition): without it the failure would be
     * invisible. Logging must never be what takes the engine down, so a failure
     * to log is swallowed.
     *
     * @param array<string, mixed> $row
     */
    private function logFailure(?string $runId, array $row, RecordChange $change, AutomationMode $mode, int $step, string $message): void
    {
        try {
            if ($runId === null) {
                $runId = $this->ids->generate();
                if (!$this->runs->claim($runId, (string) $row['id'], (string) $row['name'], $change->entityName, $change->recordId, (string) ($row['event'] ?? ''), $mode->value, $change->triggerKey, $change->toSnapshot())) {
                    return;
                }
            }

            $this->runs->markFailed($runId, $step, $message);
        } catch (\Throwable) {
            // See above.
        }
    }
}
