<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * The one convention a dedicated junction table's two columns follow,
 * everywhere this engine writes or reads one: the entity name in
 * snake_case, plus `_id` - e.g. 'Account' -> 'account_id'. Extracted out of
 * Access\DataAccess (where it lived as a private method, junctionColumnFor(),
 * used only by the READ path via relateViaJunction()) so
 * Admin\SchemaSynchronizer's new createManyToManyRelation() (the WRITE/
 * declaration side, B004) can derive the exact same column names when it
 * runs the junction table's own CREATE TABLE - the two sides can never drift
 * apart into naming a junction table's columns differently, because they
 * both call this one function instead of each keeping their own copy of the
 * regex.
 *
 * Deliberately not configurable per relation (no admin-chosen column name,
 * unlike BelongsTo/HasMany's $fkColumn) - a dedicated ManyToMany's two
 * columns are always exactly this, on purpose, the same way
 * SchemaGateway::createEntityTable()'s system columns are always exactly
 * their fixed shape.
 */
final class JunctionNaming
{
    public static function columnFor(string $entityName): string
    {
        return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $entityName) ?? $entityName) . '_id';
    }
}
