<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * Un valor del catálogo de un campo `FieldType::Enum` administrado (B007) -
 * $value es lo que efectivamente se guarda en la columna (el mismo VARCHAR
 * de siempre, ver SchemaGateway::sqlTypeFor()), $label es lo que ve el
 * administrador/usuario final en el `<select>` y en el detalle.
 *
 * Deliberadamente SOLO para campos administrados por
 * Admin\SchemaSynchronizer (los que tienen fila en `field_definition`): un
 * `FieldType::Enum` hardcodeado en una `*Definition` de código
 * (Task.status, User.userType) construye su propio `FieldDefinition` sin
 * pasar este parámetro, así que sigue cayendo al widget de texto plano de
 * siempre (Http\EntityFormFields::build()) - este catálogo no lo toca.
 *
 * $value es inmutable una vez creado (mismo criterio que el nombre lógico
 * de un campo, regla 11): renombrarlo corrompería en silencio cualquier
 * fila que ya lo tenga guardado. Solo $label se puede corregir después
 * (Admin\SchemaSynchronizer::renameEnumValueLabel()) - por eso esta clase
 * no necesita un id propio, lo resuelve
 * Access\Contract\FieldEnumValueGatewayInterface por su cuenta.
 *
 * @api
 */
final class FieldEnumOption
{
    public function __construct(
        public readonly string $value,
        public readonly string $label,
        public readonly ?string $color = null,
    ) {
    }
}
