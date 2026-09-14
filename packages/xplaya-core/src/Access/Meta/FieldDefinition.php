<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

use Xplaya\Core\Access\Query\QueryCriteria;

/**
 * One field of an entity, and the ONE place the camelCase (logical) /
 * snake_case (physical column) split lives - matching EspoCRM, where the
 * ORM/API/metadata speak camelCase (`creditLimit`) and the database column
 * stays snake_case (`credit_limit`).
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
        /**
         * Whether this field holds personal data about an identifiable
         * person, in the data-protection sense.
         *
         * This is a SEPARATE axis from permissions and the two must not be
         * conflated: it does not make a field harder to read, and a field
         * being readable says nothing about whether it is personal. It
         * exists so the system can answer "what personal data do we hold
         * about this person" and "erase it", governed by its own role
         * permission - exactly how EspoCRM separates Data Privacy from
         * CRUD and field-level access.
         */
        public readonly bool $isPersonalData = false,
        /**
         * Solo tiene sentido cuando $type === FieldType::String - null en
         * cualquier otro caso, forzado por
         * Admin\SchemaSynchronizer::addField(). Ver FieldFormat para qué
         * cambia (widget, render de detalle, validación al guardar) y qué
         * no (almacenamiento: sigue siendo el mismo VARCHAR de siempre).
         */
        public readonly ?FieldFormat $format = null,
        /**
         * Solo tiene sentido cuando $type === FieldType::Enum, y solo para
         * un campo ADMINISTRADO (con fila en `field_definition`) - vacío
         * para cualquier otro tipo, y también vacío para un `Enum`
         * hardcodeado en código (Task.status, User.userType) o para uno
         * administrado sin ningún valor cargado todavía en su catálogo. Un
         * `Enum` con esta lista vacía se comporta como texto libre
         * (Http\EntityFormFields::build() cae al widget genérico) - ver
         * FieldEnumOption.
         *
         * @var array<int, FieldEnumOption>
         */
        public readonly array $enumOptions = [],
    ) {
    }
}
