<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

/**
 * Granularidad de un campo `FieldType::Date` (B045, pedido de Cristian:
 * "en desarrollos anteriores he tenido que implementar diferentes tipos
 * de formatos para fecha... fecha, solo mes y año"). Eje ortogonal a
 * `FieldType`, mismo patrón que `LinkTemplate` es de `FieldFormat`: solo
 * tiene sentido cuando `FieldDefinition::$type === FieldType::Date`
 * (validado en Admin\SchemaSynchronizer::addField()), null en cualquier
 * otro tipo.
 *
 * A diferencia de Fecha/Hora/Fecha y hora (que SÍ son `FieldType`
 * distintos, porque cada uno necesita una columna SQL distinta - DATE/
 * TIME/DATETIME, ver el docblock de FieldType), Full y MonthYear
 * comparten la MISMA columna DATE: la fila sigue guardando un día
 * real (siempre "01" para MonthYear, ver Admin\SchemaSynchronizer::
 * addField()), y lo único que cambia es qué tan preciso es el WIDGET que
 * lo carga (`<input type="date">` vs `<input type="month">`,
 * Http\EntityFormFields::build()) y qué tan preciso es el TEXTO que lo
 * muestra (Access\Meta\DateDisplayFormat::renderMonthYear() en vez de
 * render(), en listado/detalle) - es, en ese sentido, más parecido a
 * `FieldFormat` (una pista sobre el mismo storage) que a un `FieldType`
 * nuevo.
 *
 * NULL en un campo `Date` es el único caso legítimo DESPUÉS de creado -
 * nunca en uno nuevo (Admin\SchemaSynchronizer::addField() siempre guarda
 * un valor explícito, por defecto Full si el administrador no eligió
 * nada) - y se trata como Full en todos los consumidores, mismo criterio
 * que un Link sin plantilla se trata como LinkTemplate::Url.
 *
 * Congelada para siempre tras crear el campo, igual que `$linkTemplate`/
 * `$validationPattern` (regla 11 de facto, aunque la regla en sí solo
 * habla de nombre lógico y `FieldType`): cambiarla después dejaría
 * registros viejos "Fecha completa" mostrándose con precisión "Solo mes y
 * año" (o viceversa, un día siempre "01" que de golpe se muestra como si
 * fuera un día real) sin que ningún dato haya cambiado - por eso
 * `field_edit.html.twig` ni siquiera la ofrece, mismo criterio que ese
 * formulario ya aplica a `$linkTemplate`/`$validationPattern`.
 *
 * @api
 */
enum DatePrecision: string
{
    case Full = 'full';
    case MonthYear = 'month';
}
