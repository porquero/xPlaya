<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

use Xplaya\Core\Access\Meta\FieldFormat;
use Xplaya\Core\Access\Meta\LinkTemplate;

/**
 * Un valor no calza con el FieldFormat declarado del campo (Teléfono/
 * Correo/Link) - tirada por RowMapper::toColumns(), la primera validación de
 * FORMA que este motor aplica a un valor (todo lo anterior era permiso, no
 * forma). Extiende AccessException a propósito, no una excepción propia sin
 * relación: así fluye por el mismo catch (AccessException $e) que
 * EntityCreatePageController/EntityEditPageController ya usan para mostrar
 * cualquier otro rechazo de guardado, sin tocar esos controladores.
 *
 * B035: un `Link` no tiene un único "expected" fijo como Teléfono/Correo -
 * depende de la LinkTemplate elegida, así que el constructor la recibe
 * (null para Phone/Email, donde no aplica). Un Link sin plantilla (fila
 * sembrada antes de B035) se trata como LinkTemplate::Url, mismo criterio
 * que el resto del motor.
 *
 * @api
 */
final class InvalidFieldFormatException extends FieldValueException
{
    private readonly string $expected;

    public function __construct(string $field, FieldFormat $format, ?LinkTemplate $linkTemplate = null)
    {
        $expected = match ($format) {
            FieldFormat::Phone => 'un teléfono',
            FieldFormat::Email => 'un correo electrónico',
            FieldFormat::Location => 'una ubicación (latitud,longitud, por ejemplo -33.4489,-70.6693)',
            FieldFormat::Autonumber => 'un folio (letras, números, guion o barra)',
            FieldFormat::Link => match ($linkTemplate ?? LinkTemplate::Url) {
                LinkTemplate::Mailto => 'un correo electrónico',
                LinkTemplate::Tel, LinkTemplate::Whatsapp => 'un teléfono',
                LinkTemplate::Url => 'una URL (con http:// o https://)',
            },
        };

        $this->expected = $expected;
        parent::__construct($field, "El campo '{$field}' debe ser {$expected} válido.");
    }

    public function messageFor(string $fieldLabel): string
    {
        return "El campo '{$fieldLabel}' debe ser {$this->expected} válido.";
    }
}
