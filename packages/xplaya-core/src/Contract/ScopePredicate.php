<?php

declare(strict_types=1);

namespace Xplaya\Core\Contract;

/**
 * Result of ScopeResolverInterface::resolve(). Represents a predicate, not
 * an access-level label - see docs/00 on why "keep the highest access level"
 * is an incorrect implementation of the union-of-roles aggregation, and why
 * this has to be a union of conditions instead.
 */
final class ScopePredicate
{
    /**
     * @param array<int, string> $contributingRoleIds Role ids of the actor
     *        whose individual access level contributes to the result. Direct
     *        input to FieldSecurityInterface - the full, unfiltered list of
     *        the actor's roles must never be passed there (see docs/00).
     */
    private function __construct(
        public readonly bool $fullAccess,
        public readonly bool $noAccess,
        public readonly ?QueryFragment $where,
        public readonly array $contributingRoleIds,
    ) {
    }

    public static function full(array $contributingRoleIds): self
    {
        return new self(true, false, null, $contributingRoleIds);
    }

    public static function denied(): self
    {
        return new self(false, true, null, []);
    }

    public static function conditional(QueryFragment $where, array $contributingRoleIds): self
    {
        return new self(false, false, $where, $contributingRoleIds);
    }
}
