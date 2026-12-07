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
    /** Records matching `filters` over records matching `denominatorFilters` (all of them when empty). */
    case Ratio = 'ratio';
}
