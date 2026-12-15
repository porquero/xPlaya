<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Query;

/**
 * One number an aggregate computes per group.
 *
 * `filters` narrows which records the measure looks at (for a ratio, the
 * numerator); it never widens the aggregate's own filters. Filter values
 * follow QueryCriteria::$filters: a scalar is equality, a list is "one of".
 *
 * @api
 */
final class AggregateMeasure
{
    /**
     * @param string $alias Key of this measure in every result row.
     * @param ?string $field Logical numeric field; required for sum and avg, ignored otherwise.
     * @param array<string, mixed> $filters
     * @param array<string, mixed> $denominatorFilters Ratio only.
     * @param ?string $fromField Logical date-time field where the interval starts; avgMinutes only (`field` is where it ends).
     */
    public function __construct(
        public readonly string $alias,
        public readonly MeasureFunction $function,
        public readonly ?string $field = null,
        public readonly array $filters = [],
        public readonly array $denominatorFilters = [],
        public readonly ?string $fromField = null,
    ) {
    }
}
