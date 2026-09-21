# docs/35 — Links personalizados en el menú

## Pedido

Cristian pidió agregar la opción de un link personalizado al menú de
navegación administrable (docs/28, docs/34): un item que apunte a
cualquier URL —interna o externa— sin corresponder a ninguna entidad ni
ruta de Symfony existente.

## Qué se construyó

**Un cuarto `kind` en `xplaya_menu_item`: `'link'`.** El `ENUM` de la
columna `kind` pasa de `('group', 'entity', 'route')` a `('group',
'entity', 'route', 'link')`, y se agrega la columna `url VARCHAR(500)
NULL` — la única que le importa a este kind, mismo espíritu que
`entity_type` le importa solo a `'entity'` y `route_name` a `'route'`.
Como este catálogo todavía no tiene datos en producción, el cambio se
hizo directo en `database/schema.sql` (mismo criterio que docs/27/28
cuando agregaron `xplaya_label`/`xplaya_menu_item` por primera vez), sin
necesitar un `ALTER TABLE` en `database/migraciones/` (carpeta que sigue
vacía).

**`MenuGatewayInterface`/`PdoMenuGateway`** — método nuevo
`createLink($labelDefault, $icon, $requiresAdmin, $url)`, mismo molde que
`createGroup()` (docs/34): al final del nivel superior, visible,
`labelKey` generado como `'MenuLink.' + id` (un link tampoco tiene una
convención de la que heredar etiqueta, igual que un grupo). `allRows()`
ahora trae `url` en el `SELECT` y en cada fila mapeada. `updateItem()`
suma un quinto parámetro opcional `?string $url = null`: cuando no es
null, se agrega a la sentencia `UPDATE`; cuando es null, la columna `url`
de esa fila queda sin tocar — así una llamada para editar un `'entity'`/
`'route'`/`'group'` nunca pisa nada ahí.

**`Admin\MenuAdministrator`** — `createLink()` valida etiqueta/ícono no
vacíos (igual que `createGroup()`) más una URL no vacía que empiece con
`"/"` (interna) o `"http(s)://"` (externa) — rechaza cualquier otra cosa,
incluido un `javascript:` colado en el campo de texto. `updateItem()`
ahora sí puede tocar identidad para un caso puntual: a diferencia de
`kind`/`parentId`/`entityType`/`routeName`/`labelKey` (siempre
congelados, regla 11), la URL de un `'link'` es editable después de
creado — no apunta a código real, es dato que un admin puede necesitar
corregir. Para cualquier otro `kind`, un `$url` que llegue igual se
descarta silenciosamente (el formulario de edición no lo muestra fuera
de `'link'`, así que en la práctica nunca llega, pero el método no
confía en eso).

**`Http\MenuBuilder`** — `hrefFor()` pasó de un ternario a un `match`:
para `'link'`, el href es `$row['url']` tal cual, sin pasar por el
Router. `isActive()` nunca marca un `'link'` como activo — puede apuntar
a cualquier URL externa, y aun una interna no tiene ninguna ruta de
Symfony asociada contra la cual comparar `_route`.

**`_app_layout.html.twig`** — un `'link'` cuya URL empieza con `http`
abre en pestaña nueva (`target="_blank" rel="noopener"`); uno interno
(empieza con `/`) navega igual que cualquier otro item.

**Pantalla `/admin/menu`** — nueva tarjeta "Nuevo link personalizado" al
lado de "Nuevo grupo" (mismas dos tarjetas ahora en fila, `col-md-6` cada
una), con etiqueta/ícono/URL/`requires_admin`. `POST /admin/menu/links`
(`MenuAdminCreateLinkController`) sigue el mismo patrón post/redirect/get
que `MenuAdminCreateGroupController`. La columna que mostraba
`entityType`/`routeName` de cada fila ahora también muestra la URL
cuando el `kind` es `'link'`. `MenuAdminEditItemController`/
`item_edit.html.twig` agregan el campo URL, visible solo para `'link'`
(el resto de los kinds no lo ve, igual que nunca vieron `entityType`/
`routeName` como `<input>`). Mover un link entre grupos y borrarlo usan
exactamente los mismos controles que ya existían para `'entity'`/
`'route'` (docs/34) — el selector "mover a grupo" y el botón Borrar no
necesitaron ningún cambio, ya trabajaban por `item.kind != 'group'`.

**Tests** — 6 casos nuevos en `MenuAdministrationTest` (25 en total):
crear link (URL externa de punta a punta, URL interna, rechazo de URL
vacía, rechazo de una URL que no es ni interna ni absoluta) y editar
(cambiar la URL de un link ya creado, y confirmar que pasar una URL al
editar un item que NO es link se ignora sin tocar la columna).

## Decisiones que tomé sin consultar (avisando acá)

- **La URL de un link es editable después de creado**, a diferencia de
  todo lo demás que docs/34 congela (kind, entityType/routeName,
  labelKey). Lo decidí así porque una URL personalizada no es identidad
  del sistema — no hay ningún código que dependa de que sea "siempre la
  misma", como sí pasa con `entityType` (una entidad real) o
  `routeName` (una ruta real de Symfony). Es más parecida a
  `label_default`/`icon`: dato que un admin puede necesitar corregir
  (typo, cambio de destino) sin tener que borrar el item y crear uno
  nuevo.
- **Validación de formato mínima, no verificación de que la URL
  responda.** `normalizeUrl()` solo exige que empiece con `"/"` o con
  `"http(s)://"` — no resuelve la URL, no comprueba que exista, no
  bloquea dominios. Ir más allá (whitelist de dominios, verificar que un
  path interno corresponda a una ruta real) quedó fuera de alcance: el
  pedido fue "agregar la opción", no un validador de URLs.
- **Un link externo abre en pestaña nueva; uno interno no.** Es la
  única pieza de comportamiento que agregué sin que se pidiera
  explícitamente, buscando que un click en un link personalizado externo
  no saque a la persona de la app sin querer. Si `target="_blank"`
  resulta no ser lo esperado, es un cambio de una línea en
  `_app_layout.html.twig`.
- **`'link'` se agregó al `ENUM` editando `schema.sql` directamente**, sin
  pasar por `database/migraciones/` (que sigue vacía) ni por
  `SchemaSynchronizer` — mismo criterio que docs/27/28 usaron para crear
  las tablas `xplaya_label`/`xplaya_menu_item` la primera vez: este
  catálogo vive fuera del alcance del Entity Manager (no es una entidad
  de negocio), y como el proyecto todavía no tiene datos reales en
  producción, no hace falta una migración con `ALTER TABLE`.

## Qué falta

Nada pendiente específico de esta ronda — un link personalizado cubre
crear, editar (etiqueta/ícono/`requires_admin`/URL), mover entre grupos y
borrar, igual que el resto de los kinds desde docs/34.

## Fix (B020): un link interno ahora puede quedar activo

`MenuBuilder::isActive()` nunca marcaba un `'link'` como activo, sin
importar la URL — quedó documentado arriba como decisión consciente
("puede apuntar a cualquier URL externa, y aun una interna no tiene
ninguna ruta de Symfony asociada contra la cual comparar `_route`"). En
la práctica esto rompía algo que no se había previsto: `anyActive()`
(el grupo se despliega si algún hijo está activo) tampoco encontraba
nunca un hijo activo ahí, así que el grupo que contiene un link
personalizado se queda siempre colapsado al navegar a su URL — a
diferencia de cualquier otro ítem del mismo grupo (`Task`/`Account`/una
ruta administrada sí despliegan su grupo).

La razón original seguía siendo válida para un link EXTERNO — no hay
ninguna request de esta app contra la cual comparar una URL a otro
dominio. Pero para uno INTERNO (empieza con `/`) sí hay algo contra qué
comparar: el path de la request actual. No hace falta una ruta de
Symfony asociada — a diferencia de `'route'`, que compara `_route` (el
nombre de la ruta que matcheó) contra `activeRoutePrefix`/`routeName`,
un link interno se compara por PATH: `parse_url($row['url'],
PHP_URL_PATH)` contra `$request->getPathInfo()`, ambos sin barra final.

Es comparación EXACTA, no por prefijo — un link es una URL suelta, sin
la noción de "sub-rutas" que sí tiene una ruta real con nombre. Si algún
día hace falta que un link también quede activo en una URL por debajo de
la suya, `MenuBuilder::isActiveLink()` es el lugar para agregar esa
variante — a propósito no se hizo por default, para no marcar activo de
más algo que el admin no pidió.

Nada de esto toca `MenuAdministrator`, `PdoMenuGateway` ni la tabla
`xplaya_menu_item` — es lógica de lectura, contenida en
`Http\MenuBuilder`. Tests nuevos en `MenuBuilderTest`: un link interno
activo cuando su URL coincide con el path actual, uno externo que nunca
lo está, y un grupo que se expande cuando el link interno que contiene
está activo.
