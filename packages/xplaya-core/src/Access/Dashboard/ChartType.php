<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Dashboard;

/**
 * How a report is drawn. `List` is the odd one out: it shows records, not
 * numbers, so it has no measures.
 *
 * @api
 */
enum ChartType: string
{
    case Kpi = 'kpi';
    case Bar = 'bar';
    case StackedBar = 'stackedBar';
    case Line = 'line';
    case Pie = 'pie';
    case Radar = 'radar';
    case List = 'list';

    /** True when the chart is drawn from an aggregate (everything but the list). */
    public function isAggregate(): bool
    {
        return $this !== self::List;
    }
}
