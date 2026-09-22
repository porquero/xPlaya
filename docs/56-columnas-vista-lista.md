# 56 · Columnas configurables de la vista lista (B040)

Pedido de Cristian, verbatim: "En la configuración de layout, agregar la
opción de elegir qué campos se muestran en la vista lista (hoy la lista
usa un conjunto fijo, sin control desde el administrador de esquema)".

Corrección en vivo, sobre la primera versión de esta entrega (que ponía
"Columnas de la lista" como un botón más al lado de "Layout" en el
detalle de entidad), también verbatim: "Debe estar dentro de la sección
'Layout', esta agrupará todo lo relacionado a las vistas de registros de
entidades, ahora Detalle y Lista, en el futuro otros como Detalle Móvil,
Lista Móvil". Esta versión del documento ya describe el diseño final, con
"Layout" como hub.

## El problema

`Access/Meta/Layout::$listFields` ya existe y ya decide qué campos pinta
la vista lista - el problema es de dónde sale. Para una entidad de código
(`*Definition`), es un array curado a mano en el propio `toMeta()`
(`AccountDefinition`: `['name', 'industry', 'assignedUserId']`). Para una
entidad del Entity Manager, `Schema/DbEntityMetaProvider::toMeta()` arma
un conjunto fijo: TODOS los campos no deprecados de la entidad, sin
ningún control. Ninguna de las dos formas es administrable desde
`/admin/schema` - Cristian pide justamente eso.

## Diseño: mucho más simple que el layout de detalle (B019)

`xplaya_entity_layout` (B019) guarda un árbol de filas/celdas con ancho,
porque el layout de detalle/formulario es un grid real. La vista lista no
tiene nada de eso - es una tabla con columnas en un orden, punto. Modelar
esto con el mismo árbol hubiera sido sobre-ingeniería; en cambio, B040 es
una tabla nueva independiente, mucho más chica en forma:

- `xplaya_entity_list_layout` (`entity_name` PK, `columns JSON NOT NULL`,
  `created_at`/`modified_at`) - un array PLANO y ORDENADO de nombres de
  campo lógicos, nada de filas ni anchos. Independiente de
  `xplaya_entity_layout` (esa es detalle/formulario) y de
  `xplaya_entity_definition`, mismo criterio que `entity_formula`/
  `entity_layout`: alcanza por igual a una entidad de código, una
  personalizada, y una creada desde cero.
- `Access/Contract/ListLayoutGatewayInterface` (`findAll()`/`save()`) +
  `Infrastructure/Persistence/PdoListLayoutGateway` - plain PDO, mismo
  patrón exacto que `LayoutGatewayInterface`/`PdoLayoutGateway`.
- `Schema/CompositeEntityMetaProvider` gana el parámetro
  `ListLayoutGatewayInterface $listLayouts` (insertado POSICIONALMENTE
  justo después de `$layouts` - a diferencia de `FieldDefinition::
  $enumSourceEntity` en B034, acá no hace falta ponerlo al final: este
  constructor tiene pocos call sites, todos en un solo archivo de test,
  fáciles de actualizar todos a la vez) y un nuevo paso en `all()`:
  `withListColumns()` REEMPLAZA entero `$meta->layout->listFields` con las
  columnas guardadas (a diferencia de `withExtraFields()`, que solo
  agrega) - `detailFields` queda intacto, son independientes. Una entidad
  sin fila en `xplaya_entity_list_layout` ni siquiera entra al loop: se
  queda con el `listFields` que ya traía.
- `Admin/SchemaSynchronizer::setListColumns($entityName, array $columns)`:
  `$columns === []` no es un error, es "volver al conjunto por defecto"
  (borra la fila guardada). Valida que cada nombre exista en la entidad y
  que no haya repetidos - igual que `assertValidDetailLayout()`, sin
  restringir por `FieldVisibility`: el layout nunca otorga acceso
  (`Access/Meta/Layout`, docblock de la clase), así que un nombre de
  campo válido alcanza; `FieldSecurity` decide en tiempo de request si el
  actor realmente lo ve.
- `SchemaEntityLayoutListPageController` (GET+POST, un solo controlador,
  form plano + redirect) - a diferencia del par
  `SchemaEntityLayoutDetailPageController`/`SchemaEntityLayoutDetailSaveController`
  (JSON, porque ahí sí hay un estado visual rico -GridStack- que perder
  entre POSTs), acá un array plano de nombres de campo alcanza y sobra,
  mismo criterio que `SchemaFieldEnumValuesPageController`. Ruta
  `/admin/schema/entities/{entity}/layout/list`.
- Pantalla nueva (`entity_layout_list.html.twig`): dos listas ("Columnas
  de la lista" / "Campos disponibles") con botones subir/bajar/quitar/
  agregar - vainilla JS, sin ninguna librería de drag&drop (ni Sortable ni
  GridStack), porque mover una fila entre dos `<ul>` con botones alcanza y
  es más simple/accesible que arrastrar. Un botón "Restablecer al valor
  por defecto" (submit sin ninguna columna) revierte al conjunto fijo de
  siempre.
- "Layout" pasa de ser una sola pantalla a ser un HUB
  (`SchemaEntityLayoutHubPageController` nuevo, misma ruta de siempre -
  `/admin/schema/entities/{entity}/layout`, el botón "Layout" del detalle
  de entidad no cambió) que lista, como cards, las vistas administrables
  de la entidad: hoy "Detalle" (el editor de B019, renombrado -
  `SchemaEntityLayoutPageController`/`SchemaEntityLayoutSaveController`
  pasan a `SchemaEntityLayoutDetailPageController`/
  `SchemaEntityLayoutDetailSaveController`, ruta `.../layout/detail`,
  plantilla `entity_layout_detail.html.twig`) y "Lista" (esta pantalla).
  Sumar una vista nueva el día de mañana (Detalle Móvil, Lista Móvil) es
  agregar un ítem a la constante `SECTIONS` del hub, nunca una pantalla ni
  un botón nuevo en el detalle de entidad. "Cancelar" de Detalle y el
  redirect al guardar Lista vuelven al hub, no directo al detalle de
  entidad - el breadcrumb de las dos ahora es `Entidad / Layout / Detalle`
  y `Entidad / Layout / Lista`.

## Atención: `listFields[0]` se reusa como "campo etiqueta" en otros lados

Antes de B040, reordenar `listFields` era imposible porque no era
administrable - ahora que sí lo es, vale la pena dejar anotado un efecto
colateral: varias partes del motor usan `listFields[0]` como "el campo que
se muestra para representar un registro", no solo como la primera columna
de la lista:

- `CompositeEntityMetaProvider::relationLabels()` (la etiqueta de un
  `BelongsTo`, B004).
- `EntityCreatePageController`/`EntityEditPageController::
  enumSourceOptions()` y `EntityDetailPageController::
  enumSourceLabels()` (la etiqueta de una opción de "Lista con entidad
  fuente", B034).
- El buscador de `EntityPickerSearchController`.

Reordenar las columnas de la lista de una entidad que participa como
fuente de alguna de esas cosas (una relación, un campo Lista con entidad
fuente) cambia también, como efecto colateral, cuál es esa etiqueta -
mover otro campo al primer lugar de "Columnas de la lista" hace que ESE
campo pase a representar el registro en los otros lados, no solo en su
propia vista lista. No es un bug: es la misma convención que ya regía
antes de B040 (el primer campo del layout es la etiqueta), simplemente
ahora un administrador puede tocarla sin querer. Elegir a mano un "campo
etiqueta" INDEPENDIENTE del orden de columnas de la lista queda fuera de
esta primera versión (ver más abajo).

## Migración de datos

Una tabla nueva, `xplaya_entity_list_layout`, sin ninguna fila al crearse
- toda entidad existente sigue viendo exactamente el `listFields` que ya
tenía hasta que un administrador guarde algo distinto acá. El SQL exacto
está en `database/migraciones/56-columnas-vista-lista.sql` (regla 15);
`database/schema.sql` ya refleja la forma final para una instalación
nueva.

## Deliberadamente fuera de esta primera versión

- Elegir un "campo etiqueta" independiente del orden de columnas de la
  lista (ver la sección de arriba) - hoy sigue siendo siempre
  `listFields[0]`, igual que antes de B040.
- Anchos de columna, alineación, o formato por columna - es un array de
  nombres, nada más, igual que la lista fija que reemplaza.
- Columnas calculadas o que no sean un campo real de la entidad.
- Configurar la vista lista por rol (hoy es una sola configuración por
  entidad, visible igual para cualquier actor con acceso a la entidad -
  lo que cada quien realmente ve sigue filtrado por `FieldSecurity`,
  campo por campo, como siempre).

## Falta para probarlo

- Aplicar `database/migraciones/56-columnas-vista-lista.sql` en tu base
  real.
- `phpunit`/`deptrac` reales.
- En el navegador: entrar al detalle de una entidad, abrir "Layout" (el
  hub), entrar a "Lista", mover campos entre las dos columnas y reordenar
  con las flechas, guardar, y confirmar que vuelve al hub y que
  `/admin/schema/entities/{entity}` (o la vista lista real de esa entidad)
  refleja el nuevo orden; que "Restablecer al valor por defecto" vuelve
  exactamente al conjunto que había antes de B040; y que "Detalle" en el
  hub sigue abriendo el editor de grid de siempre (B019) sin ningún
  cambio de comportamiento.
