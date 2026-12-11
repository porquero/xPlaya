<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/** The time zone the instance works in (the one chosen in the settings screen). */
interface TimeZoneProviderInterface
{
    /** A PHP time zone identifier, never empty. */
    public function timeZone(): string;
}
