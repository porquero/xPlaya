<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * Un campo "Requerido" (regla de NEGOCIO, separada de nullable/NOT NULL en
 * la base) llegó vacío o ausente y no tiene un valor de
 * respaldo (requiredDefault) configurado - tirada por
 * RowMapper::toColumns(), mismo lugar donde ya viven las validaciones de
 * FieldFormat/Enum. Extiende AccessException a propósito, igual que
 * InvalidFieldFormatException/InvalidEnumValueException: así fluye por el
 * mismo catch (AccessException $e) que EntityCreatePageController/
 * EntityEditPageController ya usan para mostrar cualquier rechazo de
 * guardado, sin tocar esos controladores; y en la API externa,
 * ApiExceptionListener la mapea a 422 igual que a esas otras dos.
 *
 * @api
 */
final class RequiredFieldMissingException extends AccessException
{
    public function __construct(public readonly string $entityType, public readonly string $field)
    {
        parent::__construct("El campo {$field} es requerido.");
    }

    /**
     * Mismo mensaje en HTML con la etiqueta visible del campo en negrita,
     * en vez de su nombre lógico (la resuelve quien tiene acceso a las
     * etiquetas). La etiqueta se escapa aquí.
     */
    public static function htmlMessageFor(string $fieldLabel): string
    {
        return 'El campo <strong>' . htmlspecialchars($fieldLabel, ENT_QUOTES, 'UTF-8') . '</strong> es requerido.';
    }
}
