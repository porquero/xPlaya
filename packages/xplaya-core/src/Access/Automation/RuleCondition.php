<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

/** One parsed condition of a rule. See ConditionOperator for what each operator needs. */
final class RuleCondition
{
    public function __construct(
        public readonly ConditionOperator $operator,
        public readonly ?string $field = null,
        public readonly mixed $value = null,
        public readonly ?string $expression = null,
    ) {
    }
}
