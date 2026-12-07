<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Dashboard;

/** A report, dashboard or panel that cannot be saved; lists every problem found at once. */
final class InvalidReportingConfigException extends \InvalidArgumentException
{
    /** @param list<string> $issues */
    public function __construct(public readonly array $issues)
    {
        parent::__construct(implode(' ', $issues));
    }
}
