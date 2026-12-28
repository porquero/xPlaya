<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Dashboard;

use Xplaya\Core\Access\Query\DateRange;

/**
 * What a report's condition on a date field may say: a moment relative to today
 * (today(), beforeToday()...) or a written date. It always means whole days: a
 * time written next to a date is ignored.
 *
 * @api
 */
final class DateConditions
{
    public const TOKENS = ['today()', 'yesterday()', 'tomorrow()', 'thisWeek()', 'thisMonth()', 'thisYear()', 'beforeToday()', 'afterToday()'];

    /** The days a condition stands for, or null when it is not one. */
    public static function parse(string $text, \DateTimeImmutable $today): ?DateRange
    {
        $day = $today->setTime(0, 0);
        $token = mb_strtolower(trim($text));
        $between = static fn (\DateTimeImmutable $from, string $length): DateRange => new DateRange($from->format('Y-m-d'), $from->modify($length)->format('Y-m-d'));

        return match ($token) {
            'today()' => $between($day, '+1 day'),
            'yesterday()' => $between($day->modify('-1 day'), '+1 day'),
            'tomorrow()' => $between($day->modify('+1 day'), '+1 day'),
            'thisweek()' => $between($day->modify('-' . ((int) $day->format('N') - 1) . ' days'), '+7 days'),
            'thismonth()' => $between($day->modify('first day of this month'), '+1 month'),
            'thisyear()' => $between($day->setDate((int) $day->format('Y'), 1, 1), '+1 year'),
            'beforetoday()' => new DateRange(null, $day->format('Y-m-d')),
            'aftertoday()' => new DateRange($day->modify('+1 day')->format('Y-m-d'), null),
            default => self::written($token, $between),
        };
    }

    /** @param \Closure(\DateTimeImmutable, string): DateRange $between */
    private static function written(string $text, \Closure $between): ?DateRange
    {
        $time = '(?:[ t]\d{1,2}:\d{2}(?::\d{2})?)?';
        if (preg_match('#^(\d{1,2})([-/])(\d{1,2})\2(\d{4})' . $time . '$#D', $text, $m) === 1) {
            [$day, $month, $year] = [(int) $m[1], (int) $m[3], (int) $m[4]];
        } elseif (preg_match('#^(\d{4})-(\d{2})-(\d{2})' . $time . '$#D', $text, $m) === 1) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }

        return checkdate($month, $day, $year) ? $between(new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day)), '+1 day') : null;
    }
}
