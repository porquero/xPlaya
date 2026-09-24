# 66 · Entidad editable por defecto: listado manda directo a Editar (B039)

## Pedido de Cristian (verbatim, reportado en vivo)

> Agregar la opción de hacer los registros de una entidad editables por
> defecto (desde el listado ir directo a REGISTRO/edit en vez de al
> detalle), como por ejemplo la entidad Label.

## Qué había antes

El listado de cualquier entidad (`entity/list.html.twig`) siempre manda al
detalle de solo lectura (`xplaya_entity_detail`) al hacer click en la
primera columna de una fila - el ícono de lápiz aparte, gateado por
`canEditAny`, es la única forma de llegar directo a `xplaya_entity_edit`.
Para una entidad como `Label` (una fila es una traducción: `labelKey` +
`value`) el detalle de solo lectura no muestra nada que el formulario de
edición no muestre ya - es un click extra sin ningún beneficio.

## Qué se hizo

El mecanismo tiene dos mitades, código y Entity Manager, unificadas en
`EntityMeta::$editableByDefault` (bool, default `false`) - el único campo
que `EntityListPageController` y `entity/list.html.twig` necesitan leer:

- **Entidades de código** (`Schema\Definition\*Definition`):
  `EntityDefinition::editableByDefault(): bool` es un método
  overrideable, `false` por defecto. `LabelDefinition` lo overridea a
  `true` - el ejemplo de referencia que pidió Cristian.
  `EntityDefinition::toMeta()` pasa el valor al construir `EntityMeta`.
- **Entidades del Entity Manager** (con fila en
  `xplaya_entity_definition`): columna nueva `edit_by_default` (mismo
  patrón que `is_customizable`), con:
  - `SchemaGatewayInterface::setEntityEditableByDefault()` /
    `SchemaGateway` - el único writer de la columna.
  - `SchemaSynchronizer::setEditableByDefault()` / `isEditableByDefault()`
    - análogos a `setCustomizable()`/`isCustomizable()`, con una
    diferencia importante: `setEditableByDefault()` SÍ llama a
    `$this->entities->invalidate()`. `is_customizable` nunca viajó a
    `EntityMeta` (solo gatea `addField()` leyendo la fila fresca en cada
    llamada), pero `edit_by_default` sí - `EntityListPageController` lo
    necesita fresco en cada render de la vista lista.
  - `DbEntityMetaProvider::toMeta()` lee la columna con `?? false`
    defensivo (para no romper `CompositeEntityMetaProviderTest::fakeGateway()`).
  - `createEntity()` gana el parámetro opcional `editableByDefault`
    (default `false`), tanto en el comando de consola
    (`--editable-by-default`) como en el formulario web (checkbox
    destildado por defecto en `entity_new.html.twig`).
- **Decisión de diseño clave - el toggle de administración solo se
  ofrece para una entidad `managed && !isCodeDefined`**, no para
  `managed` a secas (que también cubre una entidad de código
  personalizada vía `enableCustomization()`, ej. `Account`/`Contact`
  después de la migración 5c). Para una entidad de código,
  `CompositeEntityMetaProvider::all()` **descarta** el `EntityMeta`
  sintetizado a partir de la fila de `entity_definition` (solo
  fusiona campos extra vía `withExtraFields()`) - así que tocar
  `edit_by_default` en esa fila no tendría NINGÚN efecto sobre el
  `EntityMeta` real que el listado usa. Mostrar el botón ahí sería
  ofrecer un toggle que no hace nada visible. Mismo criterio, al
  carácter, que `deletable` ya usa en
  `SchemaEntityDetailPageController` (`managed && !isCodeDefined()`).
  El badge de solo lectura ("editable por defecto"), en cambio, se
  muestra para CUALQUIER entidad - `meta.editableByDefault` siempre
  refleja el valor real, código o Entity Manager.
- **El cambio de comportamiento real**, `entity/list.html.twig`: el link
  de la primera columna ahora es
  `(editableByDefault and canEditAny) ? 'xplaya_entity_edit' : 'xplaya_entity_detail'`
  - ambas rutas toman los mismos parámetros `{type, id}`. Sin
  `canEditAny` no cambia nada: un actor de solo lectura sigue yendo al
  detalle, la única pantalla que le sirve para esa fila.
- Nueva ruta `POST /admin/schema/entities/{entity}/editable-by-default/toggle`
  (`SchemaToggleEditableByDefaultController`), mirroring exacto de
  `SchemaToggleCustomizableController` (mismo CSRF token propio, misma
  forma de redirect).
- **Ajuste pedido tras probarlo**: el botón "Cancelar" de
  `entity/edit.html.twig` (el caso normal, no el embebido en modal de
  B041, que ya tenía su propio comportamiento) volvía siempre al detalle
  de solo lectura - un callejón sin salida para una entidad
  `editableByDefault`, cuyo listado ya nunca pasa por esa pantalla. Ahora,
  cuando `editableByDefault` es `true`, el botón dice "Volver" y apunta a
  `xplaya_entity_list` en vez de "Cancelar" a `xplaya_entity_detail` -
  `EntityEditPageController` pasa `editableByDefault` a la plantilla en
  sus tres puntos de render (sin cambios, error de validación, GET
  inicial).

## Qué NO se tocó (fuera de alcance, a propósito)

- El ícono de lápiz ("Editar") en la lista sigue existiendo igual,
  gateado solo por `canEditAny` - `editableByDefault` solo cambia adónde
  manda el link de la primera columna, nunca agrega ni saca el botón de
  edición explícito.
- Ninguna entidad existente cambia de comportamiento: la columna nueva
  nace en `0`/`false` para todo lo que ya existe (`DEFAULT 0` en el
  `ALTER TABLE`), y ninguna `*Definition` de código la activa salvo
  `LabelDefinition`.
- El detalle de solo lectura (`xplaya_entity_detail`) sigue existiendo
  sin cambios - `editableByDefault` no lo reemplaza ni lo esconde, solo
  deja de ser el destino por defecto del click para las entidades que
  optan por esto.
- El redirect que sigue a un GUARDADO exitoso (no al cancelar) sigue
  yendo siempre a `xplaya_entity_detail`, incluso para una entidad
  `editableByDefault` - Cristian pidió el cambio solo para "Cancelar";
  si también quiere que guardar mande al listado en vez de al detalle
  para estas entidades, es un cambio aparte, no pedido todavía.

## Bug real encontrado al probar en vivo: `editableByDefault` se perdía en cualquier `with*()`

Cristian probó `Label` (que ya es `editableByDefault = true` en código,
sin ningún flag de base de datos de por medio) y el listado seguía
mandando al detalle. Primero se investigó y descartó la caché entre-
requests de B042 (ver docs/65) como causa - la causa real era otra,
propia de este bug.

`CompositeEntityMetaProvider` tiene siete métodos privados `with*()`
(`withExtraFields`, `withRelations`, `withFormulas`, `withDetailLayout`,
`withListColumns`, `withSmallListColumns`, `withSmallDetailLayout`) que
reconstruyen un `EntityMeta` ENTERO desde cero para aplicar una
transformación (fusionar campos extra, agregar una relación, fijar una
fórmula, etc.) - cada uno con su propia llamada a `new EntityMeta(...)`,
copiando manualmente cada propiedad del `$meta` original. Al agregar
`EntityMeta::$editableByDefault` como parámetro nuevo del constructor
(con default `false`), ninguno de los siete lo copiaba - así que
CUALQUIER entidad que pasara por CUALQUIERA de esas siete
transformaciones (algo casi inevitable: `Label` en la práctica de
Cristian ya tenía un layout de detalle guardado, así que pasaba por
`withDetailLayout()`) perdía silenciosamente su `editableByDefault`,
volviendo a `false` sin ningún error ni aviso.

Corregido agregando `editableByDefault: $meta->editableByDefault,` a las
siete llamadas a `new EntityMeta(...)` dentro de esos métodos - cada una
ahora preserva el valor del `$meta` que recibe, en vez de dejarlo caer al
default del constructor.

Auditando el resto del motor por el mismo patrón (`grep` de
`new EntityMeta(` fuera de `CompositeEntityMetaProvider`) aparecieron dos
sitios más con el mismo defecto latente, aunque ninguno se había
manifestado todavía: `EntityEditPageController::withDetailLayoutOverride()`
y `EntityCreatePageController::withDetailLayoutOverride()` (B041, usado
solo cuando se edita/crea un hijo desde el modal embebido de un padre)
reconstruían su propio `EntityMeta` con el mismo estilo manual y el mismo
descuido. Corregidos los tres de una sola vez, mismo día, en vez de
esperar a que el próximo se manifieste como otro reporte en vivo.

## Tests nuevos

`backend/tests/Unit/Schema/CompositeEntityMetaProviderTest.php` (PHP
puro, sin contenedor ni base de datos - a diferencia de los de
`SchemaSynchronizerTest`, **este sí se puede correr standalone** con
`vendor/bin/phpunit --filter CompositeEntityMetaProviderTest`, sin
levantar MariaDB):

- `test_a_code_defined_entitys_editable_by_default_survives_every_wither_transformation`
  - hace pasar a `Label` por las SIETE transformaciones a la vez (extra
    fields, fórmula, relación, layout de detalle, columnas de lista,
    columnas compactas, detalle compacto) en una sola instancia de
    `CompositeEntityMetaProvider`, y confirma que `editableByDefault`
    sigue en `true` al final - agregar una octava transformación en el
    futuro sin actualizarla revienta este test, no un reporte en vivo.

`backend/tests/Integration/SchemaSynchronizerTest.php` (requieren MariaDB
real - no se pudieron correr desde este lado del puente, solo `php -l`):

- `test_creating_an_entity_defaults_to_not_editable_by_default`
- `test_creating_an_entity_can_opt_into_editable_by_default`
- `test_toggling_editable_by_default_is_reflected_immediately_in_entity_meta`
  (confirma que, a diferencia de `is_customizable`, el toggle invalida el
  catálogo y `$this->entities->get()` ve el cambio sin un request nuevo).
- `test_is_editable_by_default_is_null_for_a_pure_code_defined_entity`

## Qué falta para probarlo

- Cristian debe correr `vendor/bin/phpunit` y arrancar la app real - no
  hay forma de correr PHPUnit ni el kernel de Symfony desde este lado del
  puente (PHP no está disponible en el shell del dispositivo).
- Correr la migración `database/migraciones/66-entidad-editable-por-defecto.sql`
  contra cualquier base ya existente (regla 15 - `ALTER TABLE ADD COLUMN`,
  no idempotente).
- Confirmar en la UI real: el badge "editable por defecto" en
  `/admin/schema/entities/Label`, que el botón de toggle NO aparece ahí
  (Label es de código) pero SÍ aparece para una entidad creada con
  `createEntity()`, y que el listado de `Label` manda directo a Editar.
- Confirmar que el checkbox nuevo en "Crear entidad" funciona de punta a
  punta (creación con la opción tildada).
