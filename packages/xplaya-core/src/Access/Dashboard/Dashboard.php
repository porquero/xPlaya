<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Dashboard;

/**
 * A tab of the home screen. The roles that see it are stored with it; a
 * dashboard with no role is seen only by administrators.
 *
 * @api
 */
final class Dashboard
{
    /** @param list<string> $roleIds */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly int $sortOrder,
        public readonly array $roleIds = [],
    ) {
    }
}
