<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * Un valor PRESENTE no cumple `FieldDefinition::$validationPattern` -
 * tirada por RowMapper::toColumns(), igual criterio que
 * InvalidFieldFormatException (a la que acompaña, no reemplaza: un campo
 * puede tener $format y $validationPattern a la vez, y las dos se
 * evalúan). Extiende AccessException a propósito, mismo motivo: fluye por
 * el mismo catch (AccessException $e) que EntityCreatePageController/
 * EntityEditPageController ya usan para cualquier otro rechazo de
 * guardado.
 *
 * El mensaje NO expone el patrón regex en sí - es un detalle de
 * implementación, no algo que un usuario final de un formulario vaya a
 * poder interpretar. Quien necesite saber el patrón exacto de un campo
 * puede consultarlo en /admin/schema.
 *
 * @api
 */
final class InvalidFieldPatternException extends FieldValueException
{
    public function __construct(string $field)
    {
        parent::__construct($field, "El campo '{$field}' no tiene el formato esperado.");
    }

    public function messageFor(string $fieldLabel): string
    {
        return "El campo '{$fieldLabel}' no tiene el formato esperado.";
    }
}
