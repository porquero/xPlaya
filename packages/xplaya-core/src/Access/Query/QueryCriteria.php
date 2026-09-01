<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Query;

/**
 * Filters/order/pagination requested by the caller for list() or
 * relate(). Always combined with AND alongside the ACL predicate - the
 * caller can never use this to widen its own access; see docs/03.
 */
final class QueryCriteria
{
    /**
     * @param array<string, mixed> $filters Column => value (simple equality, Phase 1)
     * @param array<string, string> $orderBy Column => 'asc'|'desc'
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly array $orderBy = [],
        public readonly int $limit = 50,
        public readonly int $offset = 0,
    ) {
    }
}
