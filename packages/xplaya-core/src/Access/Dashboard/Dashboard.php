<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Dashboard;

use Xplaya\Core\Access\UserContext;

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

    /** Administrators see every dashboard; anyone else, the ones assigned to one of their roles. */
    public function isVisibleTo(UserContext $actor): bool
    {
        return $actor->isPlatformAdmin || array_intersect($this->roleIds, $actor->roleIds) !== [];
    }
}
