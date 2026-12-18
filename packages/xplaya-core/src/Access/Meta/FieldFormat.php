<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * Pista de formato de entrada/salida para un campo `FieldType::String` -
 * nunca aplica a otro tipo (validado en Admin\SchemaSynchronizer::addField()).
 * Deliberadamente NO es un FieldType nuevo: en almacenamiento sigue siendo
 * un VARCHAR igual que cualquier otro String, mismo DDL
 * (SchemaGateway::sqlTypeFor()) y mismo cast (RowMapper::cast() - default,
 * ningún caso nuevo). Lo único que cambia con esto son tres cosas fuera de
 * la capa de almacenamiento: el widget de entrada
 * (Http\EntityFormFields::build()), el renderizado en la vista de detalle
 * como link clickeable (entity/detail.html.twig), y una validación de
 * forma al guardar (RowMapper::toColumns()) que rechaza el valor si no
 * calza.
 *
 * De cara al administrador que da de alta un campo, esto ya no se ve como
 * un select aparte: `Http\Controller\SchemaAddFieldPageController` lo funde
 * con FieldType en un único selector "Tipo" (texto corto / teléfono /
 * correo / link / ...) - este enum y la ortogonalidad con FieldType no
 * cambiaron, solo la presentación.
 *
 * B035: `Url` se renombró a `Link` porque el concepto se amplió más allá
 * de "una URL cualquiera" - un campo `Link` ahora elige, además, una
 * `LinkTemplate` (mailto:/tel:/https://.../WhatsApp) que decide cómo se
 * arma el link clickeable y qué validación aplica. El valor de
 * almacenamiento del caso SIGUE siendo `'url'` a propósito: ninguna fila
 * ya escrita en `xplaya_field_definition.format` antes de este cambio
 * necesita migrarse, cero downtime - lo único que cambió es el nombre con
 * el que el código PHP se refiere a este caso. Un `Link` sin
 * `FieldDefinition::$linkTemplate` (NULL - todo campo creado antes de B035)
 * se trata como `LinkTemplate::Url`, el comportamiento que ya tenía bajo
 * el nombre "Web": ver el `?? LinkTemplate::Url` en RowMapper,
 * Http\EntityFormFields y Http\Controller\EntityDetailPageController.
 *
 * @api
 */
enum FieldFormat: string
{
    case Phone = 'phone';
    case Email = 'email';
    case Link = 'url';

    /** A place as "latitude,longitude" in decimal degrees, e.g. "-33.4489,-70.6693". */
    case Location = 'location';

    /**
     * A folio the system numbers by itself ("0002166", "OC-000097"): one
     * sequence per field, prefix plus the number padded with zeros. The
     * value is assigned when the record is created (or taken as given when
     * an import or the API brings one) and never changes afterwards. See
     * Autonumber for how the text is built.
     */
    case Autonumber = 'autonumber';
}
