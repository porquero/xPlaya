<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

use Xplaya\Core\Access\Contract\ExpressionEvaluatorInterface;
use Xplaya\Core\Access\Meta\EntityMeta;

/**
 * Decides whether a change satisfies every condition of a rule.
 *
 * "Now" is the record as it is after the save (or as it was, for a deletion);
 * "before" is the record as it was before. For a creation there is no before,
 * so every field was empty: a field that arrives with a value has "changed".
 * For a deletion now and before are the same record, so nothing has changed
 * and "was" reads the value the record had when it was deleted.
 */
final class ConditionEvaluator
{
    public function __construct(private readonly ExpressionEvaluatorInterface $expressions)
    {
    }

    /** @param array<int, RuleCondition> $conditions */
    public function matches(array $conditions, EntityMeta $meta, RecordChange $change, ?\Closure $lookup = null): bool
    {
        foreach ($conditions as $condition) {
            if (!$this->holds($condition, $meta, $change, $lookup)) {
                return false;
            }
        }

        return true;
    }

    private function holds(RuleCondition $condition, EntityMeta $meta, RecordChange $change, ?\Closure $lookup): bool
    {
        $current = $change->current();
        $previous = $change->previous();

        if ($condition->operator === ConditionOperator::Formula) {
            return (bool) $this->expressions->evaluateExpression(
                (string) $condition->expression,
                $meta,
                $current,
                ['previous' => $previous, 'target' => $current, 'created' => []] + ($lookup !== null ? ['lookup' => $lookup] : []),
            );
        }

        $field = (string) $condition->field;
        $now = $current[$field] ?? null;
        $before = $previous[$field] ?? null;

        return match ($condition->operator) {
            ConditionOperator::Equals => ValueComparator::equals($now, $condition->value),
            ConditionOperator::NotEquals => !ValueComparator::equals($now, $condition->value),
            ConditionOperator::Empty => ValueComparator::isEmpty($now),
            ConditionOperator::NotEmpty => !ValueComparator::isEmpty($now),
            ConditionOperator::Changed => !ValueComparator::equals($before, $now),
            ConditionOperator::NotChanged => ValueComparator::equals($before, $now),
            ConditionOperator::Was => ValueComparator::equals($before, $condition->value),
            ConditionOperator::WasNot => !ValueComparator::equals($before, $condition->value),
            ConditionOperator::Formula => false, // handled above
        };
    }
}
