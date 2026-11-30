<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Automation;

/**
 * One parsed action of a rule. Which properties apply depends on the type:
 *
 *   createRecord   - entity, assignments, alias
 *   updateRecord   - relation (optional), assignments, skipIfMissing
 *   adjustField    - relation (optional), field, by, skipIfMissing
 *   forEachRelated - relation, actions, skipIfMissing
 *   reject         - message
 *
 * The parser guarantees that shape; the runner trusts it.
 */
final class RuleAction
{
    /**
     * @param array<int, Assignment> $assignments
     * @param array<int, RuleAction> $actions Nested actions of a forEachRelated.
     */
    public function __construct(
        public readonly ActionType $type,
        public readonly ?string $entity = null,
        public readonly ?string $relation = null,
        public readonly array $assignments = [],
        public readonly ?string $field = null,
        public readonly ?string $by = null,
        public readonly ?string $alias = null,
        public readonly bool $skipIfMissing = false,
        public readonly array $actions = [],
        public readonly ?string $message = null,
    ) {
    }
}
