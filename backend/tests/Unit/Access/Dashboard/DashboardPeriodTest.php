<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Access\Dashboard;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Dashboard\DashboardPeriod;

final class DashboardPeriodTest extends TestCase
{
    public function test_each_period_is_a_pair_of_included_days(): void
    {
        $today = new \DateTimeImmutable('2026-03-15 14:30:00');

        self::assertSame([null, null], DashboardPeriod::All->range($today));
        self::assertSame(['2026-03-01', '2026-03-31'], DashboardPeriod::ThisMonth->range($today));
        self::assertSame(['2026-02-01', '2026-02-28'], DashboardPeriod::LastMonth->range($today));
        self::assertSame(['2026-02-14', '2026-03-15'], DashboardPeriod::Last30Days->range($today), '30 days counting today');
        self::assertSame(['2026-01-01', '2026-12-31'], DashboardPeriod::ThisYear->range($today));
    }

    public function test_last_month_crosses_the_year_and_leap_years(): void
    {
        self::assertSame(['2025-12-01', '2025-12-31'], DashboardPeriod::LastMonth->range(new \DateTimeImmutable('2026-01-31')));
        self::assertSame(['2024-02-01', '2024-02-29'], DashboardPeriod::LastMonth->range(new \DateTimeImmutable('2024-03-31')));
    }

    public function test_an_unknown_or_missing_choice_means_no_limit(): void
    {
        self::assertSame(DashboardPeriod::All, DashboardPeriod::fromInput(null));
        self::assertSame(DashboardPeriod::All, DashboardPeriod::fromInput('whenever'));
        self::assertSame(DashboardPeriod::ThisYear, DashboardPeriod::fromInput('thisYear'));
    }
}
