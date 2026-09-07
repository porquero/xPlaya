<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

/**
 * One input to render on an entity's create/edit form (docs/14).
 *
 * Pure view model - no ACL decision lives here. It exists so Twig only
 * ever iterates a flat list of "field, widget, value" and never has to
 * switch on FieldType itself.
 */
final class EntityFormField
{
    /**
     * @param 'text'|'textarea'|'number'|'decimal'|'checkbox'|'datetime'|'select'|'relation' $widget
     * @param array<int, array{value: string, label: string}> $options Only for 'select'
     * @param ?string $relationTarget 'relation' only: the entity type the picker modal searches (docs/21)
     * @param ?string $relationLabel 'relation' only: display text for $value, pre-resolved by the
     *        controller via DataAccess::find() - EntityFormFields itself does no I/O (see its own
     *        docblock), so this arrives already looked up. Null when $value is empty, or when this
     *        actor cannot read the target record - the raw id is shown as a fallback in that case.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly string $widget,
        public readonly mixed $value,
        public readonly array $options = [],
        public readonly ?string $relationTarget = null,
        public readonly ?string $relationLabel = null,
    ) {
    }
}
