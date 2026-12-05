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
     * Stand-in "role" the scope resolver reports for a platform administrator,
     * so every caller that works with the roles that reach a row keeps working
     * unchanged. It never exists in the role tables.
     */
    public const PLATFORM_ADMIN_ROLE = '__platform_admin__';

    /**
     * @param array<int, string> $roleIds
     * @param array<int, string> $teamIds
     */
    public function __construct(
        public readonly string $userId,
        public readonly array $roleIds,
        public readonly array $teamIds,
        public readonly UserType $userType,
        /**
         * The platform administrator (User.isAdmin) reaches every entity,
         * action and global permission without holding any role. It is the one
         * identity the engine trusts above the role tables; a service
         * credential is never one.
         */
        public readonly bool $isPlatformAdmin = false,
    ) {
    }

    public function isServiceCredential(): bool
    {
        return $this->userType === UserType::Service;
    }
}
