<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * An automation rule failed while running. Names the rule and the step that
 * failed, because this message is what the person who saved the record sees
 * (atomic rules) and what the administrator reads in the run log.
 *
 * "Step" is the 1-based position of the top-level action that failed; 0 means
 * it failed before running any (a malformed definition, a broken condition).
 */
final class AutomationRuleException extends AccessException
{
    public function __construct(
        public readonly string $ruleId,
        public readonly string $ruleName,
        public readonly int $step,
        string $reason,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            $step > 0
                ? sprintf('La regla automática "%s" falló en el paso %d: %s', $ruleName, $step, $reason)
                : sprintf('La regla automática "%s" falló antes de ejecutarse: %s', $ruleName, $reason),
            0,
            $previous,
        );
    }
}
