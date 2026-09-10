<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

use Xplaya\Core\Access\Meta\FieldFormat;

/**
 * Un valor no calza con el FieldFormat declarado del campo (Teléfono/
 * Correo/Web) - tirada por RowMapper::toColumns(), la primera validación de
 * FORMA que este motor aplica a un valor (todo lo anterior era permiso, no
 * forma). Extiende AccessException a propósito, no una excepción propia sin
 * relación: así fluye por el mismo catch (AccessException $e) que
 * EntityCreatePageController/EntityEditPageController ya usan para mostrar
 * cualquier otro rechazo de guardado, sin tocar esos controladores.
 */
final class InvalidFieldFormatException extends AccessException
{
    public function __construct(string $field, FieldFormat $format)
    {
        $expected = match ($format) {
            FieldFormat::Phone => 'un teléfono',
            FieldFormat::Email => 'un correo electrónico',
            FieldFormat::Url => 'una URL (con http:// o https://)',
        };

        parent::__construct("El campo '{$field}' debe ser {$expected} válido.");
    }
}
