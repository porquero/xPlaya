<?php

declare(strict_types=1);

namespace Xplaya\Core\Contract;

/**
 * Static metadata for one of the fixed entities (matches a row in
 * entity_type). Exists so DataAccess can generalize enforcement without
 * "if $entity === 'Account'" repeated in every method.
 *
 * In Phase 1 these are declared by hand (one per entity, in a static
 * configuration provider) - Phase 2 (dynamic Entity Manager) is precisely
 * about generating these from data instead of code, the same way EspoCRM
 * generates its own runtime entity metadata from entityDefs JSON files.
 *
 * As of docs/04, "declared by hand" means one EntityDefinition subclass
 * per entity (Domain/Entity) - this class stays the stable contract that
 * ScopeResolver/FieldSecurity/DataAccess consume; EntityDefinition::toMeta()
 * is the only bridge between the two, so those three never need to know
 * EntityDefinition exists.
 *
 * @param string $name Matches entity_type.name, e.g. 'Account'
 * @param string $table Physical table, e.g. 'account'
 * @param bool $supportsOwnScope Whether the entity has an assigned_user_id column
 * @param bool $supportsTeamScope Whether the entity participates in entity_team
 * @param array<int, string> $allowedFields Logical (camelCase) field names -
 *        also the whitelist that validates role_permission_field.field
 */
final class EntityMeta
{
    public function __construct(
        public readonly string $name,
        public readonly string $table,
        public readonly bool $supportsOwnScope,
        public readonly bool $supportsTeamScope,
        public readonly array $allowedFields,
    ) {
    }
}
