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
 * como link `tel:`/`mailto:`/`https:` (entity/detail.html.twig), y una
 * validación de forma al guardar (RowMapper::toColumns()) que rechaza el
 * valor si no calza.
 *
 * De cara al administrador que da de alta un campo, esto ya no se ve como
 * un select aparte: `Http\Controller\SchemaAddFieldPageController` lo funde
 * con FieldType en un único selector "Tipo" (texto corto / teléfono /
 * correo / web / ...) - este enum y la ortogonalidad con FieldType no
 * cambiaron, solo la presentación.
 */
enum FieldFormat: string
{
    case Phone = 'phone';
    case Email = 'email';
    case Url = 'url';
}
