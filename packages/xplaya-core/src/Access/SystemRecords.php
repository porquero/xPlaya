<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

/**
 * The records the automation engine stands on: the "Sistema" user and its
 * role. They are seeded with the database and nothing may change or delete
 * them - not from the generic screens, not from the API, not from the
 * permission screens - because the automations run as them, and a Sistema
 * that lost its permissions or was handed to a person would silently change
 * what every rule is able to do.
 */
final class SystemRecords
{
    public const USER_ID = 'user-system';
    public const ROLE_ID = 'role-system';

    private function __construct()
    {
    }

    public static function isProtected(string $entityType, string $id): bool
    {
        return ($entityType === 'User' && $id === self::USER_ID)
            || ($entityType === 'Role' && $id === self::ROLE_ID);
    }
}
