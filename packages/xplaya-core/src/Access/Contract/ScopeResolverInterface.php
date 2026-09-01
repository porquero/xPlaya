<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\Permission\Action;
use Xplaya\Core\Access\Query\ScopePredicate;
use Xplaya\Core\Access\UserContext;

interface ScopeResolverInterface
{
    public function resolve(UserContext $actor, string $entityType, Action $action): ScopePredicate;

    /**
     * @param array<string, mixed> $row
     * @return array<int, string>
     */
    public function rolesWithAccessToRow(UserContext $actor, string $entityType, Action $action, array $row): array;
}
