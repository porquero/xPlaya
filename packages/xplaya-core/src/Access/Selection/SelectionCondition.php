<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Selection;

/** One comparison of a selection rule: a field, an operator and its values (always strings). */
final class SelectionCondition
{
    /** @param list<string> $values */
    public function __construct(
        public readonly string $field,
        public readonly SelectionOperator $operator,
        public readonly array $values = [],
    ) {
    }
}
