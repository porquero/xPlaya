<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Install\InstallInput;

/** Leaves the instance configured (.env.local). */
interface InstallConfigWriterInterface
{
    /** @return array<string, string> The variables written. */
    public function write(InstallInput $input, string $serverVersion): array;
}
