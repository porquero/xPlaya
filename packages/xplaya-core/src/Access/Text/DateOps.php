<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Text;

/**
 * Date arithmetic for formulas and rules: adding time to a date and measuring
 * the time between two. Values are the strings the database speaks
 * (`Y-m-d` or `Y-m-d H:i:s`); an empty or unreadable value gives null instead
 * of an error, so a formula over a record that does not have the date yet just
 * leaves its result empty. All calculations use the server's time zone, the
 * same one now() reports.
 *
 * @api
 */
final class DateOps
{
    public static function addMinutes(mixed $date, mixed $minutes): ?string
    {
        return self::shift($date, $minutes, 'minutes', true);
    }

    public static function addHours(mixed $date, mixed $hours): ?string
    {
        return self::shift($date, $hours, 'hours', true);
    }

    /** Adding days to a plain date keeps it a plain date; to a date with time, keeps the time. */
    public static function addDays(mixed $date, mixed $days): ?string
    {
        return self::shift($date, $days, 'days', false);
    }

    /** Whole minutes from `$from` to `$to`; negative when `$to` is earlier. */
    public static function diffMinutes(mixed $from, mixed $to): ?int
    {
        $interval = self::interval($from, $to);

        return $interval === null ? null : intdiv($interval, 60);
    }

    /** Whole days from `$from` to `$to`, by calendar day, ignoring the time of day. */
    public static function diffDays(mixed $from, mixed $to): ?int
    {
        $a = self::parse($from);
        $b = self::parse($to);
        if ($a === null || $b === null) {
            return null;
        }

        return (int) $a->setTime(0, 0)->diff($b->setTime(0, 0))->format('%r%a');
    }

    private static function shift(mixed $date, mixed $amount, string $unit, bool $alwaysWithTime): ?string
    {
        $moment = self::parse($date);
        if ($moment === null || !is_numeric($amount)) {
            return null;
        }

        $moved = $moment->modify(sprintf('%+d %s', (int) $amount, $unit));
        $hasTime = $alwaysWithTime || is_string($date) && strlen(trim($date)) > 10;

        return $moved->format($hasTime ? 'Y-m-d H:i:s' : 'Y-m-d');
    }

    private static function interval(mixed $from, mixed $to): ?int
    {
        $a = self::parse($from);
        $b = self::parse($to);

        return $a === null || $b === null ? null : $b->getTimestamp() - $a->getTimestamp();
    }

    private static function parse(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable(trim($value));
        } catch (\Exception) {
            return null;
        }
    }
}
