# 69 · Texto de ayuda ("?") opcional para campos de entidades — B044

## Pedido de Cristian (verbatim, reportado en vivo)

> Siguiendo con los campos, agrega la opción para añadir opcionalmente
> texto de ayuda en el campo, en el cual si el administrador completa el
> campo "texto de ayuda" en la configuración del campo de la entidad,
> aparece en el frontend en el campo un ícono (tipo "?") en donde el
> usuario podría hacer click para poder ver el texto en ese contexto

## Qué había antes

Ningún campo tenía forma de llevar una explicación propia más allá de su
etiqueta. `FieldDefinition` ya tenía dos ejes de metadata cosmética
agregados en B035 (`$linkTemplate`, `$validationPattern`), pero ninguno
sirve para esto: son restricciones de formato/validación, no un texto
libre para el usuario final, y además solo aplican a campos de texto
corto/largo — el pedido de Cristian es genérico, para cualquier tipo de
campo.

## Qué se hizo

`FieldDefinition::$helpText` (`?string`, al final del constructor, mismo
motivo posicional que `$linkTemplate`/`$validationPattern`: todo
`*Definition` de código y `DbEntityMetaProvider` llaman a este constructor
posicionalmente): texto libre, sin ninguna restricción de contenido más
allá de un largo máximo de 500 caracteres, validado por
`Admin\SchemaSynchronizer::addField()`/`editField()` antes de guardarlo.

Columna nueva `help_text VARCHAR(500) NULL` en `xplaya_field_definition`
(`database/migraciones/69-texto-de-ayuda-para-campos.sql`, `database/schema.sql`
actualizado para una instalación nueva).

**Sin ninguna restricción de `FieldType`** — a diferencia de
`$validationPattern` (solo String/Text) y `$linkTemplate` (solo Link), el
texto de ayuda tiene sentido en cualquier campo: un `Bool`, un `DateTime`,
un `Enum`, no solo texto. `Admin\SchemaSynchronizer::addField()` no le
aplica ningún `if ($type !== ...)` — el único chequeo es el largo máximo.

**Editable después de creado el campo** — a diferencia de
`$linkTemplate` (regla 11, congelado para siempre; el patrón de validación ya se puede editar, ver docs/68),
el texto de ayuda es metadata puramente cosmética, sin ninguna implicancia
de esquema/datos que justifique congelarla: `field_edit.html.twig`
("Editar campo") lo ofrece como un campo más, y
`Admin\SchemaSynchronizer::editField()` lo persiste vía
`SchemaGatewayInterface::updateFieldDefinition()`, igual que
"Dato personal"/"Valor por defecto". El formulario de edición siempre
manda el texto completo (nunca un patch parcial) — dejarlo vacío borra el
texto de ayuda existente, mismo criterio que ya rige para
`$isPersonalData`/`$required` en ese mismo formulario.

**Formulario de alta** (`field_new.html.twig`) y **de edición**
(`field_edit.html.twig`): un `<textarea>` "Texto de ayuda (opcional)",
siempre visible (no depende de "Tipo", a diferencia de
"Plantilla"/"Patrón de validación").

**Render en el formulario de un registro**
(`Http\EntityFormFields::build()`/`EntityFormField::$helpText`,
`entity/_form_fields.html.twig`): cuando el campo tiene texto de ayuda
cargado, aparece un ícono "?" (`ti-help-circle`) al lado de la etiqueta —
en los CINCO lugares donde esta plantilla pinta una etiqueta (input
genérico, checkbox, select de solo lectura, picker de relación, y su
variante bloqueada de B037), vía una macro Twig reusada
(`_self.help_icon(field)`) en vez de repetir el mismo bloque cinco veces.
Al hacer click se abre un popover de Bootstrap (`data-bs-toggle="popover"`,
`trigger="click"`) con el texto — Bootstrap NO auto-inicializa Popover a
partir del `data-bs-toggle` solo (a diferencia de dropdown/modal/tab, que
sí tienen su propia `data-api`), así que la instanciación
(`new bootstrap.Popover(el)`) y el cierre al hacer click afuera viven en
`app.js`.

**Alcance deliberado**: solo el formulario de alta/edición de un registro
— el pedido de Cristian es "mientras el usuario completa el campo", no la
vista de detalle de un registro ya guardado. `entity/detail.html.twig` no
se tocó.

## Qué NO se tocó

- **Sin restricción de `FieldType`** — es la novedad de este cambio
  respecto a `$linkTemplate`/`$validationPattern`, no algo que falte.
- **`Access\RowMapper` no se tocó** — el texto de ayuda no participa de
  ninguna validación de guardado, es puramente informativo para el
  usuario. Ningún test nuevo lo necesita.
- **Sin i18n propio** — el texto se guarda tal cual se escribe, en el
  mismo locale único que el resto del motor hoy (no pasa por el mecanismo
  de `xplaya_label`, a propósito: a diferencia de una etiqueta, esto es
  prosa libre de largo variable, no una clave corta).
- **Sin ícono en la vista de detalle** de un registro ya guardado — ver
  "Alcance deliberado" arriba.

## Tests nuevos

`backend/tests/Integration/SchemaSynchronizerTest.php` (requieren MariaDB
real — no se pudieron correr desde este lado del puente, solo `php -l`):

- `test_a_help_text_applies_to_any_field_type_not_only_string_or_text`
- `test_a_help_text_persists_and_round_trips`
- `test_a_field_without_help_text_stays_null`
- `test_a_help_text_longer_than_500_characters_is_rejected`
- `test_editing_a_field_updates_its_help_text`
- `test_editing_a_field_without_passing_help_text_clears_it`
- `test_edit_field_help_text_longer_than_500_characters_is_rejected`

## Qué falta para probarlo

- Correr la migración `database/migraciones/69-texto-de-ayuda-para-campos.sql`
  contra cualquier base ya existente (regla 15 — `ALTER TABLE ADD COLUMN`,
  no idempotente).
- Correr la suite completa de `SchemaSynchronizerTest` (necesita MariaDB) —
  no hay forma de correr PHPUnit ni arrancar el kernel de Symfony desde
  este lado del puente al dispositivo.
- Confirmar en el navegador: crear o editar un campo de CUALQUIER tipo con
  "Texto de ayuda" cargado, y verificar que en el formulario de alta/edición
  de un registro aparece el ícono "?" al lado de la etiqueta, que al hacer
  click muestra el texto en un popover, y que un click en cualquier otro
  lado de la página lo cierra.
