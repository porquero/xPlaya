<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Dashboard;

/**
 * The period a person picks on a dashboard. It becomes the pair of days (both
 * included) that every report with a period field is limited to.
 *
 * @api
 */
enum DashboardPeriod: string
{
    case All = 'all';
    case ThisMonth = 'thisMonth';
    case LastMonth = 'lastMonth';
    case Last30Days = 'last30';
    case ThisYear = 'thisYear';

    public function label(): string
    {
        return match ($this) {
            self::All => 'Sin límite',
            self::ThisMonth => 'Este mes',
            self::LastMonth => 'Mes anterior',
            self::Last30Days => 'Últimos 30 días',
            self::ThisYear => 'Este año',
        };
    }

    /** What the person picked, or "no limit" when it is missing or unknown. */
    public static function fromInput(mixed $value): self
    {
        return is_string($value) ? (self::tryFrom($value) ?? self::All) : self::All;
    }

    /**
     * @return array{0: ?string, 1: ?string} First and last day as 'Y-m-d'; both null for no limit.
     */
    public function range(\DateTimeImmutable $today): array
    {
        $day = $today->setTime(0, 0);

        return match ($this) {
            self::All => [null, null],
            self::ThisMonth => [$day->modify('first day of this month')->format('Y-m-d'), $day->modify('last day of this month')->format('Y-m-d')],
            self::LastMonth => [$day->modify('first day of last month')->format('Y-m-d'), $day->modify('last day of last month')->format('Y-m-d')],
            self::Last30Days => [$day->modify('-29 days')->format('Y-m-d'), $day->format('Y-m-d')],
            self::ThisYear => [$day->setDate((int) $day->format('Y'), 1, 1)->format('Y-m-d'), $day->setDate((int) $day->format('Y'), 12, 31)->format('Y-m-d')],
        };
    }
}
