<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Query;

/**
 * How a date field is bucketed when it is used to group an aggregate.
 *
 * @api
 */
enum DateGranularity: string
{
    case Day = 'day';
    case Week = 'week';
    case Month = 'month';
    case Year = 'year';

    /**
     * DATE_FORMAT() pattern producing a sortable bucket key: '2026-03-14',
     * '2026-W11' (ISO week, Monday first), '2026-03', '2026'.
     */
    public function sqlFormat(): string
    {
        return match ($this) {
            self::Day => '%Y-%m-%d',
            self::Week => '%x-W%v',
            self::Month => '%Y-%m',
            self::Year => '%Y',
        };
    }
}
