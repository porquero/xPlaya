<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Query;

/**
 * Whole days a date or date-time column must fall in: from the start of `from`
 * up to, not including, the start of `before` ('Y-m-d'; null leaves that side
 * open). A filter value that is a list of these matches any of them.
 *
 * @api
 */
final class DateRange
{
    public function __construct(
        public readonly ?string $from,
        public readonly ?string $before,
    ) {
    }
}
