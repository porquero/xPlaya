<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/** Reads cron expressions (five fields) and says when they fire next. */
interface ScheduleCalculatorInterface
{
    public function isValid(string $expression): bool;

    /** The first moment after $from the expression fires, as seen in $timeZone. */
    public function nextRunAfter(string $expression, \DateTimeImmutable $from, string $timeZone): \DateTimeImmutable;
}
