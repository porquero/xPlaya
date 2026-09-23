# 64 · Layout: menú desplegable + smallList/smallDetail (B041)

## Pedido de Cristian (verbatim, en vivo)

> Sigamos con el layout de las entidades:
>
> - En la administración de entidades, cambia el comportamiento del botón
>   layout por un menú que despliega las opciones (actualmente
>   layout/detail, layout/list)
> - Agrega otra configuración para layout/smallList. Esta es la que se
>   muestra en la vista de la entidad Padre
> - Agrega otra configuración para layout/smallDetail. Esta es la que se
>   muestra en la vista de la entidad Padre en el modal para crear o editar

Aclaraciones pedidas y respondidas antes de programar:

- Qué hacer con el hub de Layout una vez que existe el menú desplegable →
  **eliminarlo**, el menú lo reemplaza del todo.
- El modal "Editar" de un hijo no existía en absoluto (solo el de "Crear",
  B037) → **construirlo ahora también**, no solo dejarlo para el alta.
- Qué mostrar por defecto cuando una entidad no configuró smallList ni
  smallDetail → **"usar campos name y description"**, el mismo espíritu
  que ya regía para `EntityMeta::DEFAULT_SEARCH_FIELDS` (el cuadro de
  búsqueda) desde antes de que eso fuera configurable.

## Qué había antes

- El botón "Layout" del detalle de entidad (`entity_detail.html.twig`)
  llevaba a un HUB (`SchemaEntityLayoutHubPageController`, pantalla
  intermedia con dos tarjetas: "Detalle" y "Lista").
- "Detalle" (`SchemaEntityLayoutDetailPageController` +
  `SchemaEntityLayoutDetailSaveController`, GridStack sobre un grid de 12
  columnas) editaba `xplaya_entity_layout` - el árbol de filas/celdas que
  comparten la vista de detalle Y el formulario de alta/edición
  (`EntityMeta::$detailLayout`).
- "Lista" (`SchemaEntityLayoutListPageController`, dos `<ul>` con
  subir/bajar/agregar/quitar) editaba `xplaya_entity_list_layout` - el
  array plano de columnas de la vista lista PROPIA de la entidad
  (`Access\Meta\Layout::$listFields`).
- La tabla de registros relacionados en la vista de un padre
  (`EntityDetailPageController::relatedSections()`,
  `entity/detail.html.twig`) mostraba UNA sola columna: el primer campo de
  `listFields` del hijo (`listFields[0]`), como link a su detalle.
- El botón "Nuevo {hijo}" (B037) abría el alta del hijo en un modal
  (iframe sobre `/entities/{hijo}/new`, `_blank_layout.html.twig`), con el
  formulario COMPLETO (`$meta->detailLayout`) - no existía ningún modal
  para EDITAR un hijo ya creado, había que ir a
  `/entities/{hijo}/{id}/edit` de pantalla completa.

## Qué se hizo

### 1. Menú desplegable, hub eliminado

`entity_detail.html.twig` cambia el link "Layout" por un dropdown Tabler
(`btn-group`/`dropdown-menu`, mismo patrón que "Acción masiva" en
`entity/list.html.twig`) con cuatro opciones, cada una directo a su
pantalla - sin pantalla intermedia:

- Detalle → `xplaya_admin_schema_entity_layout_detail`
- Lista → `xplaya_admin_schema_entity_layout_list`
- Lista compacta (vista Padre) → `xplaya_admin_schema_entity_layout_small_list`
- Detalle compacto (modal crear/editar) → `xplaya_admin_schema_entity_layout_small_detail`

`SchemaEntityLayoutHubPageController` y `entity_layout_hub.html.twig` se
borraron. Los breadcrumbs, el botón "Cancelar" y el `data-back-url` de
"Detalle"/"Lista" (que apuntaban a la ruta del hub) ahora vuelven directo
a `xplaya_admin_schema_entity_detail`.

### 2. `layout/smallList` - tabla compacta en la vista del padre

Nueva tabla `xplaya_entity_small_list_layout` (misma forma que
`xplaya_entity_list_layout`: `entity_name` PK, `columns` JSON), nuevo
gateway `SmallListLayoutGatewayInterface`/`PdoSmallListLayoutGateway`,
nuevo método `SchemaSynchronizer::setSmallListColumns()` (reusa
`assertValidListColumns()` sin cambios - misma validación que "Lista"),
nueva propiedad resuelta `EntityMeta::$smallListFields` y nueva pantalla
`SchemaEntityLayoutSmallListPageController` +
`entity_layout_small_list.html.twig` (copia deliberada de "Lista": mismas
dos `<ul>`, mismo JS inline, solo cambian los textos y a qué tabla
apuntan).

`EntityDetailPageController::relatedSections()` ahora arma `columns`
(desde `$targetMeta->smallListFields`) y `rows[].cells` (un valor por
columna) en vez de un solo `{id, label}` - `entity/detail.html.twig`
renderiza un `<thead>` con esas columnas y una fila por cada celda, la
primera siempre como link al detalle del hijo. Sin ninguna columna
configurable (entidad sin "name" ni "description" y sin declarar la suya
propia) se cae al viejo `listFields[0]` como antes, para no dejar la
sección en blanco.

### 3. `layout/smallDetail` - formulario compacto del modal crear/editar

Nueva tabla `xplaya_entity_small_detail_layout` (misma forma que
`xplaya_entity_layout`: `entity_name` PK, `layout` JSON), nuevo gateway
`SmallDetailLayoutGatewayInterface`/`PdoSmallDetailLayoutGateway`, nuevo
método `SchemaSynchronizer::setSmallDetailLayout()` (reusa
`assertValidDetailLayout()` sin cambios), nueva propiedad resuelta
`EntityMeta::$smallDetailLayout` (mismo tipo `DetailLayout` que
`$detailLayout`) y nueva pantalla
`SchemaEntityLayoutSmallDetailPageController` +
`SchemaEntityLayoutSmallDetailSaveController` +
`entity_layout_small_detail.html.twig` - copia deliberada de "Detalle":
MISMO GridStack, mismo JS de `app.js` sin ningún cambio (`data-save-url`/
`data-back-url` ya eran genéricos), solo cambia de dónde lee el árbol
inicial y a qué endpoint guarda.

A diferencia de "Detalle" (donde un árbol vacío guardado se aplica tal
cual, dejando el formulario sin ningún campo - comportamiento heredado,
sin ningún flujo que lo dispare hoy), acá `CompositeEntityMetaProvider`
SÍ descarta un árbol vacío guardado (mismo `!== []` que ya usa "Lista"),
porque no existe ningún "resetear a vacío a propósito" para esta
pantalla - un árbol vacío guardado solo puede significar "todavía no se
guardó nada explícito".

### 4. El default automático: "name" y "description"

`EntityMeta::DEFAULT_SMALL_FIELDS = ['name', 'description']` (pedido de
Cristian, verbatim) es el mismo mecanismo que ya usaba
`DEFAULT_SEARCH_FIELDS` para el cuadro de búsqueda: una entidad sin fila
guardada en ninguna de las dos tablas nuevas, y sin declarar
`smallListFields`/`smallDetailFields` en su propia `*Definition` de
código, ve automáticamente los campos "name"/"description" que
efectivamente tenga - filtrados en silencio contra sus campos reales
(`EntityMeta`'s constructor, no en el punto de consumo), nunca un error
si le faltan los dos. `Access\Meta\Layout` gana dos parámetros opcionales
nuevos (`smallListFields`/`smallDetailFields`, ambos `null` por
default) para que una `*Definition` declare explícitamente los suyos
cuando el default automático no alcance - ninguna de las seis entidades
de código existentes lo hace todavía, todas caen en el default.

### 5. El modal de editar un hijo, construido desde cero

No existía ningún mecanismo para editar un hijo en modal (solo crearlo,
B037). Se construyó espejando ese mismo mecanismo:

- `EntityEditPageController` gana un `parentContext()` privado -
  MISMA validación que `EntityCreatePageController::parentContext()`
  (los tres parámetros de query `parentType`/`parentId`/`parentRelation`,
  la relación HasMany-sin-junction con FK recíproca, el actor con Read
  sobre el padre) MÁS una verificación extra que el alta no necesita:
  como el hijo YA existe acá, se confirma que
  `$currentRow[$fkField] === $parentId` antes de aceptar el contexto -
  sin esto, una URL con un `parentId` ajeno dejaría "locked" un campo que
  en realidad ya apunta a otro padre.
- Embebido, el formulario usa `$meta->smallDetailLayout` en vez de
  `$meta->detailLayout` - tanto para decidir qué campos renderiza
  `EntityFormFields::build()` como para `layoutRows` en la plantilla.
  Ambos controladores (`EntityCreatePageController`/
  `EntityEditPageController`) ganaron un `withDetailLayoutOverride()`
  privado (copia entre los dos, mismo criterio de duplicación que ya
  rige para `assignableUsers()`/`relationLabels()`/`enumSourceOptions()`)
  que arma una `EntityMeta` nueva con el árbol reemplazado - `EntityMeta`
  es inmutable, así que "cambiar" un campo siempre es construir una
  instancia nueva.
- El campo FK bloqueado (`lockedFields`) nunca depende de que el
  formulario compacto lo incluya - en la edición, se fuerza siempre
  `$submitted[$fkField] = $parentContext['id']` justo antes de
  `onlyActualChanges()`, así que ni un POST armado a mano puede
  reasignar el hijo a otro padre (mismo espíritu que ya tenía el alta).
  A diferencia del alta (donde omitir el campo dejaría la fila sin FK,
  porque `create()` no tiene ningún valor previo de dónde partir), en la
  edición un campo ausente del layout compacto se resuelve solo:
  `onlyActualChanges()` ya trata lo no enviado como "sin cambios", y el
  valor existente (correcto) queda intacto.
- `entity/edit.html.twig` gana la misma conciencia de `parentContext` que
  `entity/new.html.twig` ya tenía: extiende `_blank_layout.html.twig`
  cuando está embebido, la acción del form arrastra los tres parámetros
  de query, "Cancelar" recarga `window.top` en vez de ir al detalle.
  `_embedded_edit_success.html.twig` (copia de
  `_embedded_create_success.html.twig`) redirige `window.top` al detalle
  del padre cuando el guardado embebido sale bien.
- `entity/detail.html.twig` agrega un botón "Editar" (ícono lápiz) POR
  FILA de la tabla compacta - a diferencia del modal de crear (uno por
  SECCIÓN), acá cada hijo es un registro distinto, así que cada uno tiene
  su propio modal/iframe (`edit-child-modal-{sección}-{id}`). El iframe
  reusa la MISMA clase `.create-child-frame` que ya tenía el JS genérico
  de `app.js` (carga diferida en `shown.bs.modal`, reset a `about:blank`
  en `hidden.bs.modal`) - cero cambios de JS.

## Migración de datos - acción manual requerida en tu base real

Dos tablas nuevas, nada que migrar de datos existentes. El SQL exacto
vive en `database/migraciones/64-layout-small-list-y-small-detail.sql`
(regla 15) - `database/schema.sql` ya refleja la forma final para una
instalación nueva.

## Qué NO se tocó (fuera de alcance)

- `xplaya_entity_layout`/`xplaya_entity_list_layout` (Detalle/Lista de
  pantalla completa) y su comportamiento de "árbol vacío guardado" -
  intacto, ver el punto 3 de arriba sobre por qué smallDetail eligió un
  criterio distinto para el suyo propio.
- El mecanismo de crear un hijo en modal (B037) - sin cambios de
  comportamiento fuera de leer `smallDetailLayout` en vez de
  `detailLayout` cuando hay `parentContext`.
- Relaciones ManyToMany - el botón "Editar" (igual que "Nuevo {hijo}")
  sigue existiendo solo para el caso FK (HasMany sin junction).

## Tests nuevos

`backend/tests/Integration/SchemaSynchronizerTest.php` (sección B041,
espejo deliberado de los tests B040 de "Lista" ya existentes):
`test_set_small_list_columns_rejects_an_unknown_field`,
`test_set_small_list_columns_rejects_a_duplicate_field`,
`test_set_small_list_columns_is_reflected_in_entity_meta_and_clearing_it_restores_the_default`,
`test_set_small_detail_layout_rejects_an_unknown_field`,
`test_set_small_detail_layout_rejects_a_row_over_twelve_columns_wide`,
`test_set_small_detail_layout_is_reflected_in_entity_meta_and_clearing_it_restores_the_default`.

`backend/tests/Unit/Schema/CompositeEntityMetaProviderTest.php` ganó
`fakeSmallListLayouts()`/`fakeSmallDetailLayouts()` (mismo patrón que las
fakes ya existentes) para que los 6 `new CompositeEntityMetaProvider(...)`
manuales del archivo sigan compilando con los dos parámetros nuevos del
constructor.

## Qué falta para probarlo

- Aplicar el `CREATE TABLE` de arriba en tu base real.
- `phpunit`/`deptrac` reales (no corren en este entorno).
- Confirmar en el navegador: el botón "Layout" de `/admin/schema/entities/{Entidad}`
  abre un menú con cuatro opciones (no ya un link directo al hub, que dejó
  de existir); "Lista compacta" y "Detalle compacto" tienen sus propias
  pantallas de edición; la tabla de registros relacionados de un padre
  muestra las columnas configuradas (o "name"/"description" por defecto);
  "Nuevo {hijo}" sigue funcionando con el formulario compacto; el botón
  "Editar" nuevo abre un modal de edición del hijo con el mismo formulario
  compacto, y guardarlo cierra el modal y refresca el detalle del padre.
