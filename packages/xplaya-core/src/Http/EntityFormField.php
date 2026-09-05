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
     * @param 'text'|'textarea'|'number'|'decimal'|'checkbox'|'datetime'|'select' $widget
     * @param array<int, array{value: string, label: string}> $options Only for 'select'
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly string $widget,
        public readonly mixed $value,
        public readonly array $options = [],
    ) {
    }
}
