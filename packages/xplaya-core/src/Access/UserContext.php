<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

use Xplaya\Core\Access\Permission\UserType;

/**
 * @api
 */
final class UserContext
{
    /**
     * @param array<int, string> $roleIds
     * @param array<int, string> $teamIds
     */
    public function __construct(
        public readonly string $userId,
        public readonly array $roleIds,
        public readonly array $teamIds,
        public readonly UserType $userType,
    ) {
    }

    public function isServiceCredential(): bool
    {
        return $this->userType === UserType::Service;
    }
}
