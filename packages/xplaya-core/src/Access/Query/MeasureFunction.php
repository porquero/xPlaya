<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Query;

/**
 * @api
 */
enum MeasureFunction: string
{
    case Count = 'count';
    case Sum = 'sum';
    case Avg = 'avg';
    /** Average minutes between two date-time fields: `fromField` (start) and `field` (end). */
    case AvgMinutes = 'avgMinutes';
    /** Records matching `filters` over records matching `denominatorFilters` (all of them when empty). */
    case Ratio = 'ratio';
}
