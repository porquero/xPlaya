# 105 — Informes y gráficos en todo el sistema

Estado: **diseño, sin implementar.** Este documento fija el modelo y las fases
antes de escribir código.

## El problema

Hoy la página de inicio (`DashboardController`) solo da la bienvenida. Los
clientes piden información de calidad y fácil de interpretar **sin tener que
"ir a"** otra pantalla: ingresos por mes, ventas por automotora, un resumen del
cliente dentro de su propio detalle. En EspoCRM esto se resolvió con una sección
de informes más un dashboard, con límites conocidos (un gráfico por entidad,
leyendas truncadas, sin razones entre conteos, sin desglose por niveles).

## La idea en una frase

Un **informe** es una definición reutilizable de qué se mide y cómo se dibuja.
Una **colocación** dice en qué lugares aparece. Un **contexto** lo ata al
registro que se está mirando. Los tres son conceptos separados.

## Decisiones tomadas

| Decisión | Resolución |
|---|---|
| Quién crea y edita informes | **Solo administradores** (`ROLE_ADMIN`). Sin permiso delegable y sin informes creados por usuarios finales. |
| Quién los ve | Cualquier usuario, según la **asignación por rol** del tablero y sus propios permisos de datos. |
| Librería de gráficos | **Apache ECharts** (Apache-2.0), vía `importmap:require`, sin Node. ApexCharts descartada: su licencia exige OEM para incrustarla en un producto de terceros. |
| Desglose por niveles (drill-down) | **Solo en el tablero de inicio.** Es un atributo de la colocación, no del informe. |
| Agrupar por campos de una entidad relacionada | **Fuera de v1.** Se agrupa por campos de la propia entidad (una relación `BelongsTo` se muestra con su etiqueta). |

## Modelo

### Informe

Definición guardada como JSON validado, más columnas de identidad:

```json
{
  "entity": "Venta",
  "chart": "bar",
  "measures": [
    {"type": "sum", "field": "precioFinal", "label": "Ingreso"},
    {"type": "sum", "field": "precioCompra", "label": "Compra"}
  ],
  "groupBy": {"field": "fechaCierre", "granularity": "month"},
  "series": null,
  "filters": [{"field": "estado", "value": "cerrada"}],
  "period": {"field": "fechaCierre"},
  "context": {"field": "clienteId"},
  "levels": [
    {"field": "fechaCierre", "granularity": "year"},
    {"field": "fechaCierre", "granularity": "month"},
    {"field": "fechaCierre", "granularity": "day"}
  ],
  "limit": 12,
  "format": "currency"
}
```

- **Medidas:** `count`, `sum`, `avg` y `ratio` (razón de dos conteos con filtros
  distintos, por ejemplo cerradas sobre totales por vendedor). Varias medidas
  por informe permiten "compra vs ingreso".
- **Agrupación:** un campo propio de la entidad. Para fechas, granularidad
  `day`, `week`, `month` o `year`. Para Lista y `BelongsTo`, el valor se
  resuelve a su etiqueta.
- **Serie:** una segunda dimensión opcional (por ejemplo automotora por mes).
- **Periodo:** el campo de fecha sobre el que actúa el selector de periodo del
  tablero.
- **Contexto:** el campo de relación del informe que apunta al registro actual
  cuando está colocado en un detalle.
- **Niveles:** la lista ordenada de agrupaciones del desglose (solo se usan si
  la colocación lo permite).
- **Moneda:** una medida sobre un campo Moneda suma siempre el campo
  convertido a la moneda base de `/admin/settings`, para no mezclar monedas.
- **Tipos de gráfico v1:** contador (KPI), barras (agrupadas o apiladas),
  líneas, torta, radar y listado filtrado.

### Colocación

| Destino | Qué es |
|---|---|
| `dashboard` | Un panel dentro de un tablero (pestaña) del inicio. Permite desglose. |
| `detailCell` | Una celda `report` dentro del layout de detalle de una entidad. No requiere tabla propia: es un cuarto tipo de celda junto a campo, separador y espaciador. |
| `aboveDetail` | Franja ordenada sobre el detalle de una entidad. |
| `rightOfDetail` | Franja en la columna derecha del detalle. |
| `aboveList` | Franja ordenada sobre el listado de una entidad. |

### Tablero y panel

Un tablero es una pestaña del inicio (ejemplo real: Comercial, Financiero,
Operativo). Agrupa **paneles**, tiene orden y se **asigna a roles**.

Un panel no es "un informe": es un contenedor con un **tipo** y su
configuración. Hoy el único tipo implementado es `report`, pero el modelo está
pensado para que convivan otros en el mismo escritorio sin rehacer nada:

| Tipo de panel | Estado | Qué muestra |
|---|---|---|
| `report` | v1 de este documento | Un informe (KPI, gráfico o listado filtrado) |
| `quickActions` | futuro (escritorio operativo) | Botones de acción rápida: "Agregar cliente", etc. |
| `list` | futuro | Una lista corta de registros (por ejemplo mis tareas de hoy) |
| otros | futuro | Búsquedas guardadas, avisos, accesos directos |

Cada tipo aporta su render y su validación; el tablero solo sabe de orden,
ancho y a qué roles se muestra. Ver "Extensibilidad" más abajo.

El usuario ve
la unión de los tableros de todos sus roles; un administrador ve todos. El
tablero lleva el **selector de periodo** (este mes, mes anterior, últimos 30
días, este año).

### Tablas nuevas

Sin llaves foráneas, borrado lógico y nombre físico vía `TableNaming`.
Migración: `database/migraciones/105-informes-y-graficos.sql`, y
`database/schema.sql` con la forma final.

| Tabla | Contenido |
|---|---|
| `report` | id, nombre, entidad, definición JSON |
| `dashboard` | id, nombre, orden |
| `dashboard_role` | tablero y rol que lo ve |
| `dashboard_panel` | tablero, `kind` (`report` hoy), `config` JSON propio del tipo (para `report`: el id del informe y `drill_down`), posición y ancho (de 12) |
| `report_placement` | colocaciones de un informe **fuera** del tablero: destino `aboveDetail`, `rightOfDetail` o `aboveList`, entidad y posición |

La colocación en un tablero vive en `dashboard_panel`, no en
`report_placement`, justamente para que el mismo contenedor sirva a otros tipos
de panel. La celda `report` del layout de detalle sigue sin tabla propia.

## Cómo se obtienen los datos

### `DataAccess::aggregate()`

Todo cálculo pasa por `DataAccess` (regla 1). `aggregate()` aplica el mismo
predicado de alcance y la misma lectura de campos que `list()`:

- Solo se puede agrupar, filtrar o medir por campos que el actor puede **leer**.
  De lo contrario, el resultado filtraría datos enmascarados.
- Un rol con alcance `own` solo cuenta sus registros, y la unión de varios roles
  sigue la regla 3.
- Tope de grupos por consulta, con "Otros" para el resto.
- El SQL vive solo en `Infrastructure/Persistence/`
  (`EntityGatewayInterface::aggregateRows()`, `DbalEntityGateway`).
- Tipos nuevos en `Access/Query/`: `AggregateCriteria`, `AggregateResult`.

### Endpoint del widget

`GET /reports/{id}/data` devuelve JSON. Parámetros: periodo, ruta de desglose y,
si el informe está en un detalle, la entidad y el id del registro.

- **El contexto lo resuelve el servidor desde la ruta de la colocación**, nunca
  desde un filtro libre del navegador, y confirma con `find()` que el actor puede
  leer ese registro.
- **El desglose manda solo la lista de valores elegidos** (por ejemplo
  `["2026", "03"]`). El servidor los traduce a los filtros que el informe
  definió para cada nivel. Nadie puede inyectar un filtro arbitrario.
- El informe solo se sirve si hay una colocación a la que el actor tiene acceso.
- Cada widget pide sus datos por separado, de forma asíncrona. Una consulta
  lenta o que falla solo afecta su tarjeta, que muestra "Sin datos" o un aviso.

## Interfaz

- **Administración:** `/admin/reports` (lista, alta y edición con vista previa en
  vivo del gráfico) y `/admin/dashboards` (pestañas, paneles, roles). El
  formulario es guiado por tipo de gráfico, no un editor libre.
- **Widget:** una tarjeta única reutilizable (`_report_widget.html.twig`) con un
  solo script que lee atributos `data-*`. ECharts se carga con `import()`
  dinámico solo en las páginas que tienen un informe.
- **Formato:** moneda base con abreviatura de miles y millones; leyendas
  envueltas o abreviadas con el texto completo en el tooltip; ejes de fecha con
  todos los periodos o rotados; tema claro y oscuro integrados.
- **Desglose:** ruta de migas dentro de la tarjeta, botón "Volver" y clic en una
  barra, un área o una porción para bajar. El último nivel muestra, en el propio
  widget, los registros que componen esa barra.
- **Móvil:** tarjetas apiladas en una columna y gráficos que se redimensionan
  con su tarjeta.

## Extensibilidad: un escritorio con más que gráficos

Está previsto un escritorio operativo (iniciativa aparte, doc propio) donde
convivan botones de acción rápida, listados y reportes en el mismo inicio, para
no tener que ir a Menú > Entidad > Agregar > Guardar. Para no reconstruir nada
cuando llegue, esta ronda deja fijas tres piezas genéricas:

1. **`PanelKind`:** una interfaz en `Access/` con tres operaciones: validar la
   configuración al guardarla, resolver los datos o la acción de un panel para un
   actor, y declarar la plantilla que lo dibuja. `report` es la primera
   implementación; un tipo nuevo se agrega registrando otra, sin tocar el
   tablero ni la administración.
2. **Endpoint de panel:** el endpoint de datos se nombra por panel
   (`/panels/{id}/data`), no por informe. El de informes es el caso `report`.
3. **Administración de tableros:** la pantalla `/admin/dashboards` ya gestiona
   paneles de cualquier tipo; solo el formulario de configuración depende del
   tipo.

Qué reutilizaría un panel `quickActions` cuando se construya: el formulario de
alta en modal que ya usa "Nuevo {hijo}", y los chequeos que ocultan "Nuevo" a un
rol sin permiso de crear. Esos permisos no cambian: el panel solo decide qué
botones se ofrecen, nunca qué se puede hacer.

## Ya implementado: filtro "uno de varios valores"

Para que un listado pueda mostrar, por ejemplo, las OT en varios estados a la
vez, `QueryCriteria::$filters` acepta una lista de valores como `IN`. Un escalar
sigue siendo igualdad, y una lista vacía no coincide con nada. La regla de campos
ilegibles no cambia: filtrar por un campo que el actor no puede leer se rechaza
igual. Cubierto en `DataAccessTest`.

## Fase 1 implementada: `DataAccess::aggregate()`

- **API:** `DataAccessInterface::aggregate(entityType, AggregateCriteria, actor)`
  devuelve un `AggregateResult` con filas (`AggregateRow`: grupo, serie, valores
  por alias, marca "Otros") y totales.
- **Medidas** (`AggregateMeasure`): `count`, `sum`, `avg` (sobre un campo numérico
  legible) y `ratio` (filtros del numerador sobre filtros del denominador; sin
  denominador, el total). Cada medida acepta sus propios `filters`, así que
  "compra vs ingreso" o "cerradas / totales" son varias medidas en una consulta.
  Un conteo o suma sobre nada da 0; un promedio o razón sobre nada da `null`
  ("sin datos"), nunca 0 ni error.
- **Agrupación y serie:** cualquier campo legible. Un campo de fecha exige
  granularidad (`DateGranularity`: día, semana ISO, mes, año) y un campo que no
  es fecha la rechaza. Un registro sin valor cae en el grupo `''`, no desaparece.
- **Periodo:** `periodField` + `periodFrom`/`periodTo`, ambos días incluidos.
- **Tope:** un eje que no es fecha conserva sus `maxGroups` mayores y junta el
  resto en una fila "Otros" (recalculada en SQL, así que `avg` y `ratio` de
  "Otros" son exactos, no sumas de promedios). Un eje de fecha conserva todos sus
  periodos, en orden cronológico.
- **Totales:** siempre sobre todo lo que el actor ve, sin importar el tope.
- **Seguridad:** misma regla que `list()`. Medir, agrupar, filtrar o poner de
  serie un campo que el actor no puede leer lanza `FieldNotAllowedException`;
  el alcance (`own`, `team`, unión de roles) recorta lo que se cuenta. El SQL
  vive solo en `DbalEntityGateway::aggregateRows()`.
- **Pruebas:** 11 nuevas en `DataAccessTest` (grupos y totales, alcance, campo
  ilegible en cada posición, suma y promedio, razón con denominador vacío, filtro
  propio de la medida, mes con serie en orden, periodo inclusivo, "Otros" y
  criterios mal formados).

## Fase 2 implementada: informes, tableros y paneles

- **Modelo** (`Access/Dashboard/`): `Report` (nombre, entidad y una
  `ReportDefinition` guardada como JSON: gráfico, medidas, agrupación y serie con
  granularidad, filtros, campo de período, límite y formato), `Dashboard`
  (nombre, orden y roles que lo ven; sin roles lo ven solo los administradores) y
  `DashboardPanel` (tablero, tipo, `config`, orden y ancho 1 a 12).
- **Paneles extensibles:** `PanelKind` (tipo, etiqueta, validación de su
  `config`, resolución para un actor y plantilla) y `PanelKindRegistry`, que
  reúne los servicios con la etiqueta `xplaya.panel_kind` (autoconfigurada).
  Hoy existe `ReportPanelKind` (`reportId`, `drillDown`); un panel futuro (acciones
  rápidas, listas del escritorio operativo) es una clase nueva, sin tocar el resto.
- **Ejecución:** `ReportRunner` corre la definición con el actor que mira, así que
  cada persona ve solo lo que sus permisos le dejan leer. El listado usa `list()`
  y no aplica período.
- **Administración** (solo `ROLE_ADMIN`): rutas `/admin/reports` y
  `/admin/dashboards`. Un informe nuevo
  empieza eligiendo la entidad; el formulario se adapta al tipo de gráfico y
  descarta en silencio lo que ese gráfico no usa. Los problemas se muestran todos
  juntos y el formulario conserva lo escrito. "Vista previa" ejecuta la definición
  sin guardarla, en otra pestaña.
- **Vista previa en esta fase:** una tabla de datos. El dibujo con ECharts llega
  en la fase 3 sobre los mismos datos (`dashboard/_panel_report.html.twig`).
- **Esquema:** migración `database/migraciones/105-informes-y-graficos.sql` y
  `database/schema.sql` (informes, tableros, roles de tablero, paneles).
- **Pruebas:** `ReportingConfigTest` (14, con base) y `ReportFormParserTest` (5,
  PHP puro). Sin cambios de comportamiento en el resto del motor.

## Fase 3 implementada: widget y endpoint de datos

- **ECharts 6.1.0** instalado con `importmap:require echarts` (Apache-2.0; la
  cabecera de licencia no viaja en el archivo minificado, así que el aviso queda
  aquí: Apache ECharts, https://echarts.apache.org, licencia Apache-2.0). Se carga
  con `import()` solo en páginas que tienen alguna tarjeta de informe.
- **Endpoint:** `GET /panels/{id}/data` (`PanelDataController`), un panel por
  petición, con `from`/`to` opcionales (`Y-m-d`, fecha real o se ignoran). Un panel
  solo existe para quien ve su tablero (administrador o rol asignado, regla en
  `Dashboard::isVisibleTo()`); para cualquier otro es un 404. Un error de permisos
  al leer los datos responde 403 con un aviso, sin afectar a las demás tarjetas.
- **Datos legibles:** `ReportResultPresenter` agrega `groupLabel`/`seriesLabel`
  (texto de un valor de lista o del registro relacionado, con los permisos de quien
  mira) y, en un listado, `columnLabels` y celdas ya resueltas. Lo que no se puede
  resolver queda como estaba guardado.
- **Widget:** `_report_widget.html.twig` (tarjeta, con datos en línea o por URL) y
  `backend/assets/report_widget.js`, que dibuja contador y listado como HTML y el
  resto con ECharts: barras, barras apiladas, líneas, torta y radar, con leyenda
  desplazable, etiquetas truncadas con el texto completo en el tooltip, cifras
  abreviadas ("1,2 M", "3,4 mil") y tema claro/oscuro (se redibuja al cambiar).
  `_report_table.html.twig` es el mismo resultado en cifras.
- **Vista previa:** ahora dibuja el gráfico y deja "Ver las cifras" debajo.
- **Pruebas:** 3 nuevas en `ReportingConfigTest` (etiqueta del registro
  relacionado, etiquetas de columnas, quién ve un tablero). El dibujo se verificó
  en el navegador con datos de ejemplo de cada tipo, en tema claro y oscuro; el
  endpoint y la vista previa reales con la base local no se probaron en el
  navegador.

## Fase 4 implementada: tablero de inicio

- **Pestañas:** `DashboardController` ofrece un tab por tablero visible
  (`Dashboard::isVisibleTo()`: administrador, o rol asignado; la unión de los roles
  de la persona), el primero por defecto o el de `?tablero=`. Solo se dibujan los
  paneles de la pestaña abierta, cada uno con su propia petición de datos. Con
  ningún tablero visible, la página conserva los accesos directos de antes.
- **Período:** `DashboardPeriod` (sin límite, este mes, mes anterior, últimos 30
  días, este año) se elige en un selector y viaja como `?periodo=`. El controlador
  lo convierte en `from`/`to` y los agrega a la URL de datos de cada panel; los
  informes con campo de período lo aplican y el resto lo ignora (un listado no
  tiene rango de fechas). Por defecto no hay límite. Un valor desconocido se trata
  como sin límite.
- **Paneles:** el ancho (de 12) del panel se aplica en pantallas grandes; en
  pantallas chicas se apilan. La tarjeta toma su título del informe cuando la
  respuesta llega.
- **Pruebas:** `DashboardPeriodTest` (puro) y 3 pruebas nuevas en
  `ReportingConfigTest`: tabs según rol, período en cada panel, y accesos
  directos sin tablero.
- **Sin hacer:** recordar la pestaña o el período de cada persona entre visitas.

## Fase 4b implementada: distribución del tablero con ancho y alto

El orden por flechas y el ancho suelto de cada panel se reemplazan por la misma
grilla de 12 columnas del layout de detalle de entidades (GridStack): en la
pantalla de edición del tablero, «Distribución» deja arrastrar cada panel y
cambiar su ancho (1–12 columnas) y su alto (1–12 filas de 80 px), y se guarda
con un botón propio (`POST /admin/dashboards/{id}/layout`, JSON).

- `xplaya_dashboard_panel` gana `height`, `grid_x` y `grid_y`
  (`database/migraciones/105-tablero-posicion-y-alto-de-paneles.sql`). Un panel
  sin posición (`NULL`) se acomoda solo, de izquierda a derecha según su orden
  y después de los ya ubicados (`Access/Dashboard/DashboardLayout`): los
  tableros que ya existían se ven igual hasta que se guarde su distribución.
- `sort_order` sigue existiendo y se recalcula al guardar (arriba hacia abajo,
  izquierda a derecha); `DashboardAdministrator::saveLayout()` rechaza todo el
  lote si una celda no cabe en la grilla o no es del tablero.
- El inicio pinta una grilla CSS (`.dashboard-grid`, `.dashboard-cell`); en
  pantallas angostas los paneles se apilan y conservan su alto. El gráfico llena
  el alto de su panel.
- Los botones de acción y paneles de otros tipos (cuadros de acceso directo)
  entran como nuevos `PanelKind` y heredan esta misma distribución.

## Fase 5 implementada: informes dentro de un registro y sobre un listado

Un informe se muestra donde se mira un registro. Sin cambios de esquema: la tabla
`xplaya_report_placement` ya existía desde la fase 2.

- **Contexto derivado:** el informe no guarda ningún campo de contexto. Se deduce
  de la relación: `ReportAdministrator::contextFieldFor(informe, entidad)` devuelve
  la llave (`{relación}Id`) de la única relación `BelongsTo` del informe hacia esa
  entidad (nada si no hay o es ambigua), y `contextEntities()` lista las entidades
  donde el informe puede mostrarse dentro de un registro. Al correr con un registro
  (`ReportRunner::run(..., $contextField, $contextId)`) se agrega el filtro
  `contextField = id` a las medidas y a los listados; sin registro (tablero) cuenta
  todo. Un `contextField` viejo guardado en el JSON se ignora.
- **Franjas:** `ReportPlacement` con tres lugares: `aboveDetail` (sobre el detalle),
  `rightOfDetail` (columna derecha, sobre la actividad) y `aboveList`. Los dos del
  detalle exigen que el informe se relacione de forma única con la entidad; sobre
  un listado se acepta cualquier informe. En «Dónde se muestra» una sola lista
  ofrece solo los lugares válidos. La misma colocación no se repite.
  `Http/ReportStrips` arma las tarjetas y `entity/_report_strip.html.twig` las pinta
  como bloques de tamaño fijo 4x2 (a lo ancho de la columna si va a la derecha).
- **Celda `report` del layout de detalle:** un cuarto tipo de celda
  (`DetailLayoutCell::report()`, su `name` es el id del informe). El editor de
  layout de detalle lista los «informes disponibles» (los que se relacionan con esa entidad y
  todavía no puestos) junto a los campos; se arrastran o se agregan con «+» y se
  pueden quitar. Solo el detalle la pinta: los formularios la ignoran.
- **Datos:** dos endpoints nuevos. `GET /report-placements/{id}/data?recordId=`
  sirve una franja y `GET /entities/{type}/{id}/report-cells/{reportId}/data`
  sirve una celda. En los dos el servidor confirma que existe la colocación (o la
  celda en el layout), lee el registro con los permisos de quien mira (`find()`)
  y es él quien ata el informe: el navegador nunca manda un filtro propio.
- **Pruebas:** `ReportingConfigTest` (6 nuevas, con base).

Quedan fuera: la franja sobre un listado que respete la
búsqueda activa; Setup IA tampoco conoce todavía la celda `report` (su
validador la rechaza como tipo desconocido).

## Fase 6 implementada: desglose por niveles

Sin cambios de esquema: los niveles viajan dentro del JSON del informe.

- **Niveles:** `ReportDefinition::$levels` (hasta 3 `ReportLevel`: campo y, si es
  fecha, granularidad), que se recorren después de «Agrupar por». Se configuran en
  la tarjeta «Dimensiones» del formulario del informe; `ReportAdministrator`
  rechaza niveles sin agrupación, un campo repetido, una fecha sin granularidad o
  más de tres.
- **Camino:** `ReportDefinition::atPath(path)` devuelve el informe un nivel más
  abajo y los grupos ya elegidos como `AggregateBucket`, que
  `DataAccess::aggregate()` aplica como igualdad sobre el mismo corte (mes, año…)
  que se mostró, así que un grupo de fecha baja sin necesitar rangos.
- **Servidor:** `GET /panels/{id}/data?path[]=…` manda solo los valores elegidos;
  el servidor los traduce a filtros del informe y nadie inyecta un filtro propio.
  Solo se atiende si el panel tiene marcado «Permitir ver el detalle»; sin eso el
  camino se ignora. Un camino más largo que los niveles responde 400.
- **Widget:** un clic en una barra, un punto o una porción baja un nivel, con miga
  «Todos › Retail › 2026», enlaces para volver a cualquier paso y botón «Volver».
  «Otros» no baja. En el último nivel el clic no hace nada.
- **Último nivel:** muestra el agregado; los registros que lo componen son la
  fase 7.
- **Animación:** al cambiar de nivel el widget reutiliza el gráfico ya dibujado y
  cada punto lleva el grupo al que pertenece y el que abre
  (`groupId`/`childGroupId`), de modo que ECharts divide una barra o una porción
  en las de abajo y las junta al volver (1 segundo, curva `cubicInOut`). Es fija,
  sin pantalla de configuración. El radar no se anima.
- **Pruebas:** `ReportingConfigTest` (3 nuevas).

## Fases

Cada fase se prueba y se confirma antes de la siguiente.

| Fase | Entrega | Verificación |
|---|---|---|
| 1 | Motor: `aggregate()`, medidas (incluida `ratio`), granularidad de fecha, serie, totales, tope con "Otros" | Pruebas de integración: la ACL recorta, un campo ilegible se rechaza, `own` cuenta solo lo propio |
| 2 | Modelo de informes, tableros y paneles con `PanelKind`, migración 105, administración con vista previa | El administrador crea un informe |
| 3 | Widget y endpoint de datos con ECharts | Un informe se dibuja en una página de prueba |
| 4 | Tablero de inicio con pestañas, periodo y asignación por rol | El inicio muestra los gráficos del perfil |
| 5 | Celda `report` en el layout de detalle y franjas sobre detalle y listado, con contexto de registro | Un detalle de cliente muestra sus propios ingresos |
| 6 | Desglose por niveles en el tablero (**hecha**) | Clic en una barra baja de nivel; volver sube |
| 7 | Registros detrás del último grupo del desglose (**hecha**) | Elegir el último grupo lista sus registros, que suman el número del grupo |

## Fase 7 implementada: registros detrás de un grupo

Sin cambios de esquema. Al elegir el último grupo del desglose el panel muestra
los registros que componen ese número, en vez de quedarse en el agregado. Un
informe con una sola agrupación (sin niveles) también baja a sus registros al
hacer clic en un grupo: la casilla «Permitir ver el detalle» del panel decide si
se puede.

- **Motor:** `DataAccess::listBehind()` lista las filas que contó un agregado: los
  mismos filtros, periodo y grupos elegidos (`AggregateBucket`), con los permisos
  de quien mira (ACL por fila y enmascarado de campos). El cálculo del corte vive
  en la capa de datos (`DbalEntityGateway::applyWithin()`, que ahora comparten
  `aggregateRows()`, `fetchRows()` y `countRows()`), así que un grupo de fecha
  («2026-03») baja sin necesitar rangos en el filtro del listado: el listado
  genérico no cambió.
- **Camino:** `ReportDefinition::bucketsFor()`. Un camino tan largo como el
  desglose (`depth()`) devuelve registros; uno más largo sigue respondiendo 400.
- **Respuesta:** misma forma que un informe de tipo lista (`chart: list`,
  columnas del listado de la entidad, etiquetas legibles), más `records: true`,
  `level` y `levels`. Muestra hasta 50 filas y «Mostrando N de total».
- **Widget:** las migas «Todos › Retail › 2026 › Cliente» incluyen el último
  grupo y «Volver» regresa al gráfico; al salir del gráfico se libera y al volver
  se dibuja de nuevo.
- **Pruebas:** `ReportingConfigTest` (2 nuevas).

Quedan fuera: paginar los registros, abrirlos en el listado completo y
elegir otras columnas que las del listado de la entidad.

## Setup IA: informes, tableros y colocaciones

Tres operaciones nuevas del plan, para que un requerimiento pueda pedir también
sus informes (contrato en `docs/setup-ia-contrato-del-plan.md`, validación V19,
sección 5h del prompt):

- `defineReport`: crea un informe con `ReportAdministrator::create()`. Se
  comprueba con las mismas reglas que al guardarlo a mano
  (`definitionIssuesFor()`), pero contra el esquema que el plan va creando, así
  que puede informar sobre una entidad y unos campos que el mismo plan crea.
  `createdAt` y `modifiedAt` siempre se pueden usar.
- `defineDashboard`: crea el tablero y un panel por informe (por su nombre),
  con ancho, alto y `drillDown`. Los roles se dan por nombre; todo se resuelve
  antes de crear, así que un nombre que no existe no deja un tablero a medias.
- `placeReport`: coloca un informe sobre el detalle, a la derecha del detalle o
  sobre el listado de una entidad.

Los informes los define siempre el administrador o el plan; no hay informes de
usuarios finales. Queda fuera de Setup IA que el validador conozca la celda
`report` del layout de detalle.

## Pendiente: candidatas a fases siguientes

1. **La franja sobre un listado respeta la búsqueda activa.**
2. **Agrupar por campos de una entidad relacionada** (requiere joins).
3. **Paginar los registros detrás de un grupo.**

## Fuera de alcance de esta ronda

- Agrupar por campos de una entidad relacionada (requiere joins).
- Informes creados por usuarios finales: descartado, los informes los define siempre un administrador.
- La celda `report` del layout de detalle en Setup IA (las operaciones de informes, tableros y colocaciones sí están).
- Un informe sobre el listado que respete la búsqueda activa.
- Abrir el listado completo con el filtro del desglose aplicado (el lenguaje de
  filtros del listado admite igualdad y "uno de varios valores", pero no
  cortes de fecha).
- Caché de resultados por consulta, hasta que exista un tablero lento que lo
  justifique.
- Panel "Asistente IA", que es una función distinta.
- Menú "…" por tarjeta más allá de "actualizar".

## Riesgos

- **Rendimiento:** muchas consultas por pantalla. Mitigación: carga asíncrona por
  widget, tope de grupos y límite de periodos.
- **Complejidad del constructor:** exige conocer el esquema. Mitigación: solo
  administradores, formulario guiado y plantillas por tipo de gráfico.
- **Mezcla de monedas:** sumar importes sin convertir da cifras sin sentido.
  Mitigación: toda medida sobre un campo Moneda usa el valor convertido.
- **Licencia:** conservar el aviso de licencia de ECharts junto al archivo
  instalado y verificar el texto de la versión que se fije.

## Columnas elegibles en el listado

Un informe de tipo listado puede fijar sus columnas (`ReportDefinition::$columns`, hasta 8, en el orden elegido); si no se eligen, usa las del listado de la entidad. La primera columna enlaza al registro (a Editar si la entidad es «editable por defecto» y el actor puede editar, si no al detalle), igual que el listado de la entidad. Sin cambio de esquema: la definición ya es JSON.
