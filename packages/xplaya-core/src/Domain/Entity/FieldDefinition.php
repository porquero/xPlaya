<?php

declare(strict_types=1);

namespace Xplaya\Core\Domain\Entity;

/**
 * One field of an entity, and the ONE place the camelCase (logical) /
 * snake_case (physical column) split lives - matching EspoCRM, where the
 * ORM/API/metadata speak camelCase (`creditLimit`) and the database column
 * stays snake_case (`credit_limit`). See docs/04.
 *
 * $logicalName is what role_permission_field.field, i18n dictionary keys,
 * QueryCriteria filters/orderBy keys, and DataAccess's create()/update()
 * payloads all use from now on. $column is a persistence-layer detail -
 * only Infrastructure/Persistence and this class itself should ever read
 * it. Nothing else in `core/` should hardcode a snake_case name again.
 */
final class FieldDefinition
{
    public function __construct(
        public readonly string $logicalName,
        public readonly string $column,
        public readonly FieldType $type,
        public readonly FieldVisibility $visibility = FieldVisibility::Standard,
        public readonly bool $nullable = true,
    ) {
    }
}
