<?php

declare(strict_types=1);

namespace Xplaya\Core\Access;

/**
 * Entities the engine writes by itself and nobody may create, change or delete
 * through DataAccess: not a role, not a platform administrator, not an
 * automation. They can still be read, listed and aggregated, which is what lets
 * a report use them.
 */
final class ReadOnlyEntities
{
    private const NAMES = ['RecordActivity'];

    private function __construct()
    {
    }

    public static function contains(string $entityType): bool
    {
        return in_array($entityType, self::NAMES, true);
    }
}
