# 134 — Grilla editable de registros hijos

El panel inferior de registros hijos (por ejemplo, las líneas de una
cotización) puede mostrarse como **grilla editable** en vez de tabla de solo
lectura: cada celda es un campo, se agregan y se quitan filas ahí mismo y un
solo «Guardar cambios» aplica todo. Es opcional y se decide **por relación
padre-hijo**; por defecto sigue siendo la tabla de siempre.

## Decisiones

- **Dónde se activa:** `/admin/schema/entities/{Entidad}/layout/relations`
  («Botones de relaciones»), columna «Grilla editable». Solo para relaciones de
  uno a muchos por clave foránea (una relación de tabla puente o de un solo
  registro no tiene filas propias que editar; `setRelationButtonLayout()` lo
  rechaza). Se guarda en `xplaya_relation_button_layout.grid_edit`
  (`RelationDefinition::$gridEdit`).
- **Qué columnas:** las de la lista compacta del hijo (layout/small-list). Que
  una columna se pueda editar **no se vuelve a configurar**: lo decide el
  propio campo y los permisos de quien mira (campo de solo lectura, folio,
  campo calculado, permiso de edición por campo, registro bloqueado). Lo que no
  se puede editar se muestra como texto. La clave hacia el padre nunca se edita.
- **Mismos widgets que el formulario:** se arma con `EntityFormFields`, así que
  una lista con entidad fuente, una fecha o un decimal se comportan igual.
  Quedan como texto los tipos que no caben en una celda (matriz, archivo,
  ubicación, fecha y hora). El selector de un campo de relación abre el mismo
  buscador en modal, compartido por todas las filas de la grilla.
- **Menos clics:** Enter baja a la misma columna de la fila siguiente
  (Mayús+Enter sube), Tab pasa de celda en celda, y «Agregar fila» deja el
  cursor en la primera celda.
- **Validación en el navegador primero:** obligatorios, enteros y decimales se
  revisan antes de enviar nada. Lo que el servidor rechaza igual se informa por
  fila.
- **Guardado:** `EntityRelatedGridSaveController`
  (`POST /entities/{type}/{id}/relations/{relationName}/grid`). Recibe las
  filas cambiadas, las nuevas y las marcadas para borrar, y las procesa **una
  por una** con el mismo `DataAccess::update()/create()/delete()` de siempre y
  los permisos de quien guarda. Lo que falla se devuelve por fila y no frena a
  las demás; lo que se guardó sale de la grilla. Si todo sale bien la página se
  recarga (los totales y las reglas ya corrieron). Solo se envían las filas
  tocadas y el servidor vuelve a comparar contra el registro actual
  (`RelatedGridPayload::onlyChanges()`).
- **Bloqueos:** una relación bloqueada por una dependencia del padre no muestra
  la grilla (queda la tabla de solo lectura) y el guardado la rechaza. Un hijo
  bloqueado no ofrece quitar su fila.

## Modo de edición

La grilla sigue la misma regla que el formulario: en el **detalle** del padre el
panel se ve como tabla de solo lectura y un único botón «Editar grilla» (que
reemplaza a «Nuevo» y «Seleccionar registros relacionados») abre la grilla;
«Cancelar» descarta lo editado. En la **edición** del padre la grilla ya viene
abierta. El selector de relación de una celda abre el modal con el propio
`data-bs-toggle` del botón, sin llamar a la API de Bootstrap desde JavaScript.

## Deuda técnica

- **Reglas en lote:** cada fila guardada dispara sus reglas por separado (por
  ejemplo, el total del padre se recalcula una vez por línea). Agruparlas por
  lote o diferirlas queda para después; procesar una a una es el comportamiento
  correcto, solo más lento con muchas filas.
- **Concurrencia:** si dos personas editan la misma grilla, gana el último
  guardado. Igual que el formulario de un registro.
- **Filas nuevas con valor por defecto calculado:** se precargan los valores por
  defecto simples del hijo; las expresiones calculadas se completan al guardar.

## Dónde está

`Access/Meta/RelationDefinition.php` (`$gridEdit`), `Access/Contract/RelationButtonLayoutGatewayInterface.php`,
`Infrastructure/Persistence/PdoRelationButtonLayoutGateway.php`,
`Schema/CompositeEntityMetaProvider.php::withRelationButtonOverrides()`,
`Admin/SchemaSynchronizer.php::setRelationButtonLayout()`,
`Http/RelatedBlocks.php` (`gridFor()`), `Http/RelatedGridPayload.php`,
`Http/Controller/EntityRelatedGridSaveController.php`,
`Http/Controller/SchemaEntityLayoutRelationsPageController.php`,
`Resources/views/entity/{_related_blocks,_related_grid}.html.twig`,
`Resources/views/admin/schema/entity_layout_relations.html.twig`,
`backend/assets/app.js` (grilla editable),
`database/migraciones/134-grilla-editable-de-registros-hijos.sql`.
