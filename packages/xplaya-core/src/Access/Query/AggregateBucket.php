<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Query;

/**
 * One group of an aggregate chosen to look inside it: the records whose
 * `$field`, cut by `$granularity` when it is a date, falls in the bucket named
 * `$value` (the same key aggregate() returns for that group).
 *
 * @api
 */
final class AggregateBucket
{
    public function __construct(
        public readonly string $field,
        public readonly ?DateGranularity $granularity,
        public readonly string $value,
    ) {
    }
}
