<?php

declare(strict_types=1);

namespace Xplaya\Core\Domain\Entity;

use Xplaya\Core\Access\Exception\UnknownEntityException;

/**
 * Phase 1's entity catalog: the 6 fixed EntityDefinition subclasses,
 * hand-registered here. This is the exact spot EntityMeta's own docblock
 * already flagged: Phase 2's dynamic Entity Manager is precisely about
 * building this map from stored metadata (entity_type plus new metadata
 * tables) instead of from a hardcoded list - nothing outside this class
 * needs to change when that happens, because everything else only ever
 * asks EntityRegistry::get(), never instantiates a Definition directly.
 */
final class EntityRegistry
{
    /** @var array<string, EntityDefinition>|null */
    private static ?array $definitions = null;

    public static function get(string $entityType): EntityDefinition
    {
        return self::all()[$entityType] ?? throw new UnknownEntityException($entityType);
    }

    public static function has(string $entityType): bool
    {
        return isset(self::all()[$entityType]);
    }

    /** @return array<string, EntityDefinition> */
    public static function all(): array
    {
        return self::$definitions ??= [
            'User' => new UserDefinition(),
            'Team' => new TeamDefinition(),
            'Role' => new RoleDefinition(),
            'Account' => new AccountDefinition(),
            'Contact' => new ContactDefinition(),
            'Task' => new TaskDefinition(),
        ];
    }
}
