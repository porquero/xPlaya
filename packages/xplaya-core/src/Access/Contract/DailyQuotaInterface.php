<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/** A counter per name and day. */
interface DailyQuotaInterface
{
    /** Uses one unit of today's allowance; false when the limit is already reached. */
    public function take(string $name, int $limit): bool;
}
