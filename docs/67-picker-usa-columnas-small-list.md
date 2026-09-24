# 67 · El picker de registros relacionados usa las columnas de layout/small-list

## Pedido de Cristian (verbatim)

> En el modal para seleccionar registros relacionados foráneos, tanto
> para Padre como Hijo, en el resultado de registros disponibles usar
> los mismos campos que se establezcan en su entidad en "layout/small-list".

## Qué había antes

`EntityPickerSearchController` (`GET /entities/{type}/picker?q=...`) es
el único endpoint detrás de los cuatro usos de este componente
compartido (`.relation-picker-search`/`.relation-picker-results` en
`backend/assets/app.js`): el picker de selección única de un campo
`BelongsTo` (modo "Padre" - `entity/_form_fields.html.twig`), el modal
"Seleccionar registros relacionados" (modo "Hijo" - relación `HasMany`,
`entity/detail.html.twig`), y también "Cambiar equipos"/"Cambiar usuario
asignado" (ambos modo single inmediato, misma franja de auditoría). Los
cuatro devolvían y mostraban una única etiqueta por resultado
(`Layout::listFields[0]`, el mismo campo "identificador" que ya usa
`searchLabel()` para filtrar) - sin ninguna otra columna, sin importar
qué tan poco identificara ese único campo al registro.

## Qué se hizo

- `EntityPickerSearchController`: además de `label` (que sigue existiendo
  tal cual, sin tocar), cada resultado ahora trae `columns` - un array de
  valores, uno por cada campo de `EntityMeta::$smallListFields` (B041,
  lo que layout/small-list ya configura para la tabla compacta de un
  hijo en la vista de un padre). Mismo criterio y mismo fallback que
  `EntityDetailPageController::relatedSections()` ya usa para esa tabla:
  sin ninguna columna configurada (entidad sin `name`/`description` y
  sin declarar la suya propia), se cae a `listFields[0]`, para no dejar
  la fila del resultado en blanco.
- `backend/assets/app.js` (`renderResults()`): cada resultado de la
  búsqueda ahora se arma con un `<span>` por columna (`item.columns`) en
  vez de un solo texto plano (`item.label`) - la primera columna en
  negrita (`fw-medium`), el resto en gris (`text-secondary small`),
  todo dentro del mismo `<button>` clickeable de siempre (sin convertir
  esto en una tabla real: sigue siendo una lista de acciones, no una
  grilla). `item.label` sigue existiendo y sigue siendo lo ÚNICO que se
  usa DESPUÉS de confirmar una selección (el input de solo lectura del
  campo `BelongsTo`, el texto de un chip en modo multi) - eso no cambió,
  solo cambió la fila de la lista de resultados mientras se busca.
- Como los cuatro usos comparten el mismo `runSearch()`/`renderResults()`,
  un solo cambio ahí alcanza para los cuatro - no solo Padre/Hijo, sino
  también "Cambiar equipos" y "Cambiar usuario asignado" ganan las
  mismas columnas configurables, sin pedirlo explícitamente pero
  consistente con el resto del picker.

## Qué NO se tocó (fuera de alcance, a propósito)

- `label` (el campo único que queda fijado tras confirmar una selección)
  sigue siendo siempre `listFields[0]`, nunca `smallListFields[0]` -
  cambiarlo habría sido una decisión de diseño distinta, no pedida, y
  con más superficie (afecta a todo lo que ya muestra ese valor
  guardado en otras pantallas).
- Ninguna migración de base de datos - `smallListFields` ya existía
  desde B041, esto solo lo consume en un lugar más.
- Sin cambios en `DataAccess::searchLabel()` - el FILTRO de búsqueda
  (`?q=...`) sigue siendo solo contra el campo etiqueta único, nunca
  contra las columnas nuevas. Si Cristian quiere que el término también
  busque en las columnas de `smallListFields`, es un cambio aparte, no
  pedido todavía.

## Ajuste posterior: cabecera con los labels de las columnas

### Pedido de Cristian (verbatim)

> Agrega los labels de los campos como cabecera

Follow-up directo a lo de arriba: con varias columnas por resultado, sin
ningún encabezado no se distinguía qué campo era cada una.

### Qué se hizo

- `EntityPickerSearchController`: la respuesta JSON ahora también trae
  `columnLabels` - las etiquetas de esas mismas `columns` (mismo orden),
  resueltas UNA vez por respuesta con `Labels::field($type, $campo)` -
  la misma convención que ya usa `EntityFormFields` para las etiquetas
  del formulario, y que Twig usa vía `label(entidad ~ '.' ~ campo)`. No
  por fila - sería resolver la misma etiqueta N veces sin necesidad.
- `backend/assets/app.js`: una fila fija `.relation-picker-header`, creada
  una sola vez por instancia del picker (no en los cuatro `.html.twig` -
  un solo lugar para las cuatro), insertada como hermano ANTES de
  `.relation-picker-results`. Vive afuera a propósito:
  `renderResults()`/`runSearch()` hacen `resultsEl.innerHTML = ''` en
  cada búsqueda (para el loader "Buscando…", "Sin resultados.", el
  error), así que una cabecera adentro de ese contenedor parpadearía o
  desaparecería con cada tecla. Se puebla/oculta desde el `.then()`/
  `.catch()` de `runSearch()` (una sola función nueva, `renderHeader()`),
  con el mismo criterio de fallback que ya tiene `item.columns`: sin
  `columnLabels` (respuesta vieja en caché, o entidad sin ninguna
  columna configurable), se esconde en vez de dejar una fila vacía.
- Como los cuatro usos comparten el mismo componente, la cabecera
  aparece en los cuatro sin tocar ningún `.html.twig` - mismo alcance
  que el cambio anterior de esta misma docs/67.

### Qué NO se tocó

- Ancho de columna fijo / alineación tipo tabla real: tanto la cabecera
  como cada fila siguen usando `d-flex gap-3` sin anchos declarados -
  si el contenido de una columna varía mucho de longitud entre filas,
  la cabecera y los valores no quedan perfectamente alineados en
  columnas verticales. No pedido; una grilla con anchos fijos es un
  cambio de layout aparte.
- El filtro de búsqueda (`?q=...`): sigue sin buscar en las columnas
  nuevas, igual que se dejó anotado más arriba en esta misma docs/67.

## Ajuste posterior #2: alineación real en grilla (Cristian mandó capturas)

### Pedido de Cristian (verbatim)

> Oye pero que se vea ordenado, es decir, como grilla. La cabecera se ve
> agrupada arriba y los datos abajo. Recuerda siempre la experiencia UX

Con capturas: la cabecera (`NOMBRE CUOTAS MONTO A SOLICITAR VALOR
CUOTA`) se veía toda junta arriba, y cada fila de datos (`30 12
20000000.00 —`) toda junta abajo, sin que cada valor cayera bajo su
etiqueta - el `d-flex`/`gap-3` de las dos secciones anteriores no
garantizaba columnas de igual ancho entre sí (cabecera y filas), solo
separaba elementos consecutivos dentro de una misma fila.

### Qué se hizo

- Tanto `.relation-picker-header` como cada fila de resultado
  (`renderResults()`) pasan de `d-flex` a **CSS grid**:
  `display: grid; grid-template-columns: repeat(N, minmax(0, 1fr))`,
  con N = la cantidad de columnas de esa búsqueda (`columnLabels.length`/
  `cells.length` - siempre el mismo N para las dos, porque salen del
  mismo `$columns` en `EntityPickerSearchController`). Columnas iguales
  entre sí y compartidas entre cabecera y filas = alineación real,
  columna por columna, no solo una fila prolija por separado.
  `gridTemplateColumnsFor(count)` es la única función que arma ese
  string, para que cabecera y filas nunca puedan quedar con un N
  distinto por error.
- Cada celda (cabecera y dato) suma `overflow: hidden; text-overflow:
  ellipsis; white-space: nowrap` más un `title` con el texto completo -
  para que un valor largo en una columna angosta no rompa la grilla ni
  empuje a las demás, y siga siendo legible al pasar el mouse.

### Qué NO se tocó

- Columnas de igual ancho (`1fr` cada una) - no ancho proporcional al
  contenido ni a la etiqueta. Es la lectura más simple de "grilla" y la
  que menos presupone; si Cristian quiere una columna más ancha que
  otras (ej. "Nombre" más ancho que "Cuotas"), es un ajuste aparte.

## Qué falta para probarlo

- Confirmar en el navegador: abrir el picker de un campo `BelongsTo`
  (modo "Padre") y el modal "Seleccionar registros relacionados" (modo
  "Hijo") de una entidad con `layout/small-list` configurado con más de
  una columna, y ver que cada resultado de la búsqueda muestra esas
  columnas, no solo un nombre.
- Confirmar que una entidad SIN `layout/small-list` configurado sigue
  mostrando algo razonable (el fallback a `listFields[0]`).
- No requiere `phpunit` ni migración - es un cambio de presentación
  puro sobre datos que ya existían.

## Ajuste posterior #3: ancho de columna configurable en layout/list y layout/small-list

### Pedido de Cristian (verbatim)

> Sigue sin funcionar, no hay relación entre la cabecera y el dato.
> Resuelve esto definiendo un ancho específico por campo en la
> configuración en layout/list y layout/small-list. Esporcrm resolvió
> esto permitiendo establecer un ancho en % o px a las columnas.

Con capturas de nuevo: ni con columnas iguales (`d-flex`/`gap-3`) ni ya
con CSS grid (`repeat(N, minmax(0, 1fr))`, el ajuste anterior) la
cabecera y los datos del picker quedaban alineados entre sí. Cristian
identificó la causa real y propuso la solución, citando EspoCRM como
precedente: sin un ancho EXPLÍCITO por columna, el navegador reparte el
espacio sobrante de cada `1fr` de forma independiente para la cabecera y
para cada fila (el contenido de cada una pesa distinto), así que columnas
"iguales" en teoría terminan con anchos reales ligeramente distintos en
la práctica.

### Qué se hizo

- **`Access\Meta\Layout`**: dos propiedades nuevas, `$listColumnWidths` y
  `$smallListColumnWidths` (ambas `array<string, string>`, default `[]`,
  nombre lógico de campo → ancho CSS literal como `"120px"` o `"20%"`).
  Deliberadamente en `Layout`, NO en `EntityMeta` — de las 7 funciones
  `with*()` de `CompositeEntityMetaProvider` (la misma clase que ya tuvo
  el bug real de `$editableByDefault` sin threadear por las 7), solo 3
  reconstruyen un `Layout` nuevo (`withExtraFields()`,
  `withListColumns()`, `withSmallListColumns()`) — las otras 4 pasan
  `$meta->layout` intacto, así que los anchos sobreviven sin tocarlas,
  reduciendo el riesgo de repetir ese mismo bug.
- **Almacenamiento sin migración**: `xplaya_entity_list_layout.columns` y
  `xplaya_entity_small_list_layout.columns` ya eran JSON — cada elemento
  ahora puede ser un `string` (fila vieja, sin tocar) O
  `{"field": "...", "width": "..."|null}` (fila nueva, con ancho
  opcional). Los dos gateways (`PdoListLayoutGateway`/
  `PdoSmallListLayoutGateway`) no necesitaron ningún cambio de lógica —
  ya decodifican/codifican JSON tal cual — solo el docblock de sus
  interfaces documenta la forma tolerante. La tolerancia real vive en
  `CompositeEntityMetaProvider::splitColumnsAndWidths()`, que separa
  cada columna guardada en su nombre de campo (siempre) y su ancho (si lo
  tiene) — una fila vieja (puro string) y una nueva conviven en el mismo
  array sin ninguna migración de datos.
- **`SchemaSynchronizer::setListColumns()`/`setSmallListColumns()`**:
  tercer parámetro opcional `$widths` (`array<string, ?string>`, default
  `[]`, por nombre de campo). Validado con
  `assertValidColumnWidths()` — cada clave debe estar en `$columns`
  (si no, `LogicException`), y cada valor debe matchear
  `/^\d+(?:\.\d+)?(?:px|%)$/` o ser `null`/cadena vacía (ancho ausente,
  no un error). `columnsWithWidths()` arma el array final
  `{field, width}` que se guarda.
- **Dos pantallas de administración** (`/admin/schema/entities/{Entidad}/
  layout/list` y `.../layout/small-list`): un `<input>` de texto chico
  (placeholder `"auto"`, `title` con el formato esperado) junto a cada
  campo ya elegido, con `name="widths[{{ campo }}]"` — al no ir dentro
  del array ordenado `columns[]`, no necesita ningún JS para reordenarse
  cuando una fila sube/baja, a diferencia de `columns[]` que sí se
  reconstruye al enviar. Un campo recién pasado de "Campos disponibles"
  nunca trae un ancho precargado (nunca tuvo uno guardado). Los dos
  controladores (`SchemaEntityLayoutListPageController`/
  `SchemaEntityLayoutSmallListPageController`) ganan un
  `parseWidths(Request)` idéntico (trim, cadena vacía → `null`) y pasan
  `widths` a la plantilla en el `GET` y en el `POST` que vuelve a
  mostrar un error de validación.
- **Los tres consumidores** de columnas configurables ahora también
  reciben y aplican el ancho, con el mismo criterio en los tres — una
  columna SIN ancho guardado no lleva ningún `style`, y reparte el
  espacio sobrante proporcionalmente, exactamente el comportamiento de
  siempre:
  - `EntityListPageController`/`entity/list.html.twig` (la vista lista
    propia de la entidad) — `<th style="width: ...">` por columna.
  - `EntityDetailPageController::relatedSections()`/`entity/detail.html.twig`
    (la tabla compacta de un hijo en la vista de un padre) —
    `section.columnWidths`, mismo criterio.
  - `EntityPickerSearchController` (el objetivo real de este ajuste) —
    `columnWidths` en la respuesta JSON, mismo orden que
    `columns`/`columnLabels`, `null` para la columna sin ancho guardado.
- **`backend/assets/app.js`**: `gridTemplateColumnsFor(widths, count)`
  reescrita — en vez de `repeat(N, minmax(0, 1fr))` (columnas
  forzosamente iguales), arma un string mezclando el ancho explícito de
  cada columna con `'minmax(0, 1fr)'` para las que no tienen. Como
  `renderHeader()` y `renderResults()` reciben el mismo `columnWidths`
  (viene una sola vez por respuesta de `runSearch()`, igual que
  `columnLabels`), la cabecera y cada fila arman el MISMO
  `grid-template-columns` — con al menos una columna con ancho
  explícito, ese ancho queda idéntico entre cabecera y datos por
  construcción, ya no depende de que el navegador reparta el espacio
  igual en los dos lugares.

### Qué NO se tocó (fuera de alcance, a propósito)

- Ningún `ALTER TABLE` ni `database/migraciones/NN.sql` (Regla 15) — el
  almacenamiento seguía siendo JSON, así que cambiar la forma de cada
  elemento no es un cambio de esquema.
- El ancho de columna del FORMULARIO de detalle (`Access\Meta\
  DetailLayout`, las 12 unidades de grilla de Bootstrap) es un mecanismo
  completamente distinto, ya existente desde antes — no se tocó.
- Sin unidades nuevas más allá de `px`/`%` (`rem`, `fr` sueltos, etc.) —
  exactamente lo que Cristian pidió citando EspoCRM.
- El filtro de búsqueda del picker (`?q=...`) sigue sin buscar en las
  columnas configuradas, misma nota ya dejada en secciones anteriores de
  esta docs/67.

### Qué falta para probarlo

- Correr `vendor/bin/phpunit --filter CompositeEntityMetaProviderTest`
  (PHP puro, sin MariaDB) — nuevos tests:
  `test_list_layout_columns_with_explicit_widths_populate_column_widths`,
  `test_list_layout_columns_tolerate_mixed_string_and_width_record_shapes`,
  `test_extra_fields_do_not_drop_an_already_configured_list_column_width`.
- Correr `phpunit` real (con MariaDB) sobre `SchemaSynchronizerTest` —
  nuevos tests: `test_set_list_columns_with_widths_is_reflected_in_layout`,
  `test_set_list_columns_treats_a_missing_or_blank_width_as_no_explicit_width`,
  `test_set_list_columns_rejects_an_invalid_width_format`,
  `test_set_list_columns_rejects_a_width_for_a_field_not_in_columns`,
  `test_set_list_columns_without_widths_keeps_the_default_empty_map`,
  `test_set_small_list_columns_with_widths_is_reflected_in_layout`,
  `test_set_small_list_columns_rejects_an_invalid_width_format`.
- Confirmar en el navegador: en `/admin/schema/entities/{Entidad}/
  layout/list` (o `.../layout/small-list`), poner un ancho tipo `120px`
  o `20%` a una o más columnas, guardar, y ver que la vista lista (o el
  picker, o la tabla compacta de registros relacionados) queda con la
  cabecera y los datos alineados columna por columna.
- Confirmar que dejar el campo de ancho vacío sigue repartiendo el
  espacio proporcionalmente, sin romper nada de lo que ya funcionaba.
