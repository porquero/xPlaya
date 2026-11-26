<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * Cómo un campo `FieldFormat::Link` construye su link clickeable (B035,
 * pedido verbatim de Cristian: "renombrar a Link, con plantillas
 * seleccionables: mailto:, tel:, https://DOMINIO, WhatsApp
 * (https://wa.me/DOMINIO)").
 *
 * Eje ortogonal a FieldFormat, igual que FieldFormat lo es de FieldType:
 * solo tiene sentido cuando `FieldDefinition::$format === FieldFormat::Link`
 * (validado en Admin\SchemaSynchronizer::addField()), y NULL en cualquier
 * otro caso - incluida cualquier fila `Link` creada antes de B035, que se
 * trata como `Url` en todos los consumidores (ver el docblock de
 * FieldFormat).
 *
 * Los cuatro lugares que le prestan atención, mismo criterio que
 * FieldFormat: la validación al guardar (Access\RowMapper::assertFormat()),
 * el widget del formulario (Http\EntityFormFields::build()), el render de
 * detalle (Http\Controller\EntityDetailPageController::fieldFormats() +
 * entity/detail.html.twig), y el selector "Plantilla" de
 * Http\Controller\SchemaAddFieldPageController.
 *
 * Punto de extensión pensado a propósito (pedido de Cristian: "el manejo
 * de campos debe ser escalable"): agregar una plantilla nueva - por
 * ejemplo, `Video = 'video'` para que un Link:video se vea en el detalle
 * como reproductor <video> en vez de un <a> - es, en teoría, un caso más
 * acá y una rama más en cada uno de esos cuatro lugares. No implementado
 * todavía porque nadie lo pidió todavía.
 *
 * @api
 */
enum LinkTemplate: string
{
    case Mailto = 'mailto';
    case Tel = 'tel';
    case Url = 'url';
    case Whatsapp = 'whatsapp';
}
