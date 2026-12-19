<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

/**
 * One input to render on an entity's create/edit form.
 *
 * Pure view model - no ACL decision lives here. It exists so Twig only
 * ever iterates a flat list of "field, widget, value" and never has to
 * switch on FieldType itself.
 */
final class EntityFormField
{
    /**
     * @param 'text'|'textarea'|'number'|'decimal'|'checkbox'|'datetime'|'date'|'month'|'time'|'select'|'relation'|'tel'|'email'|'url' $widget
     * @param array<int, array{value: string, label: string}> $options Only for 'select'
     * @param ?string $relationTarget 'relation' only: the entity type the picker modal searches
     * @param ?string $relationLabel 'relation' only: display text for $value, pre-resolved by the
     *        controller via DataAccess::find() - EntityFormFields itself does no I/O (see its own
     *        docblock), so this arrives already looked up. Null when $value is empty, or when this
     *        actor cannot read the target record - the raw id is shown as a fallback in that case.
     * @param bool $editable Whether this actor may WRITE this field right now
     *        (DataAccess::editableFieldNames()/creatableFieldNames()). false renders as a
     *        non-submitting read-only display instead of an input - unlike the read/write split
     *        above, this one IS enforced here rather than left optimistic, because leaving it
     *        optimistic would reintroduce exactly this bug: an editable-looking input for a field the
     *        actor cannot edit gets submitted whether or not its value changed, and update() then
     *        refuses the WHOLE save.
     * @param bool $locked 'relation' only (B037): true when this create form was opened from a
     *        parent record's related-records panel ("Nuevo {hijo}") to associate the new record
     *        with that parent automatically - renders the SAME plain display as $editable === false
     *        (label + resolved text, no picker), but UNLIKE $editable === false it keeps a hidden
     *        input carrying $value, so it still travels in the POST. Different from $editable: this
     *        field genuinely IS one this actor may set (editable stays true) - locked only hides the
     *        picker UI for this one request, it is not a permission decision. Always false outside
     *        that one flow.
     * @param bool $required FieldDefinition::$required - the label gets a visible "*" so the user
     *        knows the field must be filled in. Static rule only; a conditional requirement
     *        (field dependency) is marked by the browser script instead.
     * @param ?string $helpText (B044) FieldDefinition::$helpText, verbatim - null/empty means no
     *        icon is rendered. Applies to every widget, not just text-like ones.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly string $widget,
        public readonly mixed $value,
        public readonly array $options = [],
        public readonly ?string $relationTarget = null,
        public readonly ?string $relationLabel = null,
        public readonly bool $editable = true,
        public readonly bool $locked = false,
        public readonly ?string $helpText = null,
        public readonly bool $required = false,
        /** Solo un monto: el campo selector de su moneda (pegado al monto cuando currencyShown es true). */
        public readonly ?string $currencyField = null,
        public readonly bool $currencyShown = false,
    ) {
    }
}
