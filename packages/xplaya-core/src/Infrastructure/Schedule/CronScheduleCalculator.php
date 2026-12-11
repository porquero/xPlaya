<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Schedule;

use Cron\CronExpression;
use Xplaya\Core\Access\Contract\ScheduleCalculatorInterface;

/** dragonmantank/cron-expression behind the schedule contract. */
final class CronScheduleCalculator implements ScheduleCalculatorInterface
{
    public function isValid(string $expression): bool
    {
        return count(preg_split('/\s+/', trim($expression)) ?: []) === 5 && CronExpression::isValidExpression($expression);
    }

    public function nextRunAfter(string $expression, \DateTimeImmutable $from, string $timeZone): \DateTimeImmutable
    {
        $next = (new CronExpression($expression))->getNextRunDate($from->setTimezone(new \DateTimeZone($timeZone)), 0, false, $timeZone);

        return \DateTimeImmutable::createFromInterface($next);
    }
}
