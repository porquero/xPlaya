<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Dashboard;

use Xplaya\Core\Access\Query\DateGranularity;

/**
 * One step down in a report's breakdown: the field the groups of that step are
 * made of, cut by a granularity when it is a date.
 *
 * @api
 */
final class ReportLevel
{
    public function __construct(
        public readonly string $field,
        public readonly ?DateGranularity $granularity = null,
    ) {
    }
}
