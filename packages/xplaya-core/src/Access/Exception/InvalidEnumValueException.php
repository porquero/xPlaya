<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

use Xplaya\Core\Access\Meta\FieldEnumOption;

/**
 * Un valor no está en el catálogo activo del campo Enum (B007) - tirada por
 * RowMapper::toColumns(), la misma validación de FORMA que
 * InvalidFieldFormatException (todo lo anterior en el motor era de
 * permiso, no de forma). Extiende AccessException por el mismo motivo: fluye
 * por el mismo catch (AccessException $e) que EntityCreatePageController/
 * EntityEditPageController ya usan para mostrar cualquier otro rechazo de
 * guardado, sin tocar esos controladores.
 *
 * @api
 */
final class InvalidEnumValueException extends FieldValueException
{
    private readonly string $value;
    private readonly string $allowedLabels;

    /** @param array<int, FieldEnumOption> $allowed */
    public function __construct(string $field, string $value, array $allowed)
    {
        $this->value = $value;
        $this->allowedLabels = implode(', ', array_map(static fn (FieldEnumOption $o): string => $o->label, $allowed));

        parent::__construct($field, $this->build($field));
    }

    public function messageFor(string $fieldLabel): string
    {
        return $this->build($fieldLabel);
    }

    private function build(string $name): string
    {
        return sprintf("El valor '%s' no es válido para el campo '%s'. Valores permitidos: %s.", $this->value, $name, $this->allowedLabels);
    }
}
