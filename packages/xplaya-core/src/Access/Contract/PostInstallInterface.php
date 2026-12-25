<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

/**
 * What needs the application already configured (help texts, compiled
 * assets). Failing here does not undo the installation.
 */
interface PostInstallInterface
{
    /**
     * @param array<string, string> $env The variables just written.
     *
     * @return list<string> Codes of the steps that have to be run by hand.
     */
    public function run(array $env): array;
}
