# 39 — Layouts administrables de detalle/formulario: implementación

## Pedido

Backlog B019: construir lo que docs/38 dejó diseñado — que por UI se pueda
armar el formulario/vista de detalle de una entidad arrastrando campos en
filas y columnas, con separadores. Cristian pidió continuar con B019.

Antes de escribir código quedaba una decisión abierta que docs/38 no
resolvía: cómo pesar el ancho de una celda dentro de una fila. Se le
presentó la disyuntiva a Cristian (subir el tope de columnas iguales por
fila vs. un ancho variable por celda) y eligió la opción recomendada: un
grid de 12 unidades, igual que las clases `col-*` de Bootstrap/Tabler —
cada celda declara cuántas de esas 12 unidades ocupa, no celdas de ancho
fijo. Esto quedó agregado a docs/38 como su cuarta decisión, e inclinó la
elección de librería de arrastre de §5 hacia GridStack.js desde el
arranque (no probar SortableJS primero): redimensionar una celda es parte
central de la mecánica, no un extra.

## Qué se hizo

**Modelo de datos.** Tabla nueva `xplaya_entity_layout` (`database/schema.sql`
§10), independiente de `xplaya_entity_definition`, mismo criterio que
`xplaya_entity_formula`: un JSON por entidad, leído y escrito siempre
entero.

**Motor.** `Access\Contract\LayoutGatewayInterface` +
`Infrastructure\Persistence\PdoLayoutGateway`, mismo molde que
`EntityFormulaGatewayInterface`/`EntityFormulaGateway`. El árbol resuelto
vive en tres value objects nuevos de `Access\Meta`: `DetailLayout` (con
`fallbackFrom()` — el fallback trivial a partir de `Layout::$detailFields`
cuando no hay fila guardada — y `fromStoredArray()`, que reconstruye el
árbol desde el JSON ya decodificado), `DetailLayoutRow` y `DetailLayoutCell`
(campo o separador, con su ancho en doceavos). `EntityMeta` suma
`$detailLayout` como propiedad — nunca null: si nadie se lo pasa al
construirlo, el propio constructor arma el fallback trivial, así que
ninguna entidad existente se rompe el día que esto se despliegue.
`Schema\CompositeEntityMetaProvider` lo cose al final del pipeline
(`withDetailLayout()`, mismo patrón que `withFormulas()`/`withRelations()`),
después de fields/relations/fórmulas — es la única transformación que no
necesita reconstruir nada para una entidad sin fila guardada, porque el
fallback que ya trae `EntityMeta` en ese punto ya es el definitivo.

**Guardado y validación.** `Admin\SchemaSynchronizer::setDetailLayout()`
valida la forma completa antes de persistir nada — ancho de cada celda
entre 1 y 12, suma por fila ≤ 12, nombre de campo conocido en esa entidad,
sin campos repetidos — y solo entonces llama a
`LayoutGatewayInterface::save()` e invalida la caché de metadata (mismo bug
fix documentado en `setEntityFormulas()`). Un `$rows` vacío no es un error:
es la forma de volver al layout por defecto, borrando la fila guardada.

**Render.** `entity/detail.html.twig` y `entity/_form_fields.html.twig`
dejaron de recorrer `meta.layout.detailFields` (lista plana) y ahora
recorren `meta.detailLayout.rows` — fila por fila, celda por celda, con
`col-{{ cell.width }}` de Bootstrap/Tabler. Un separador es una celda más,
de ancho completo (`<hr>`). El chequeo de seguridad sigue siendo el mismo
de siempre: una celda cuyo campo no está en `row`/`fieldsByName` (porque
`DataAccess::find()`/`EntityFormFields::build()` ya lo dejaron afuera para
este actor) simplemente no se pinta — el layout nunca decide qué se
oculta, eso lo sigue resolviendo `FieldSecurity` como siempre.
`Http\EntityFormFields::build()` también pasó a iterar el árbol en vez de
la lista plana, para que un campo agregado al layout después de migrarlo
aparezca en el formulario y no solo en el detalle.

**Editor administrable.** Pantalla nueva `/admin/schema/entities/{entity}/layout`
(`SchemaEntityLayoutPageController`, GET) con su link junto a "Fórmulas" en
`entity_detail.html.twig`, y un endpoint de guardado JSON aparte
(`SchemaEntityLayoutSaveController`, POST — mismo espíritu que
`MenuAdminReorderController`: perder el estado del editor visual en cada
guardado no tendría sentido). El editor usa **GridStack.js** sobre una
grilla de 12 columnas — que mapea 1 a 1 con el modelo: cada celda es un
widget con posición `(x, y)` y ancho `w`, `y` es directamente el índice de
fila. Una columna aparte lista los campos de la entidad que todavía no
están en el árbol ("Campos disponibles"), arrastrables hacia la grilla vía
`GridStack.setupDragIn()`; un botón agrega un separador de ancho completo;
"Guardar" relee el estado real de GridStack (nunca el JSON inicial) y lo
manda al endpoint.

## Qué falta para probarlo

Nada de esto se ejecutó de verdad todavía — se armó y se verificó
sintaxis/balance de tags, no un `phpunit`/`deptrac` real ni un navegador.
Antes de dar esto por probado hace falta:

1. **Instalar GridStack.js** — no se pudo hacer desde acá, mismo motivo de
   siempre (sin salida a npm/jsDelivr desde este entorno): correr desde
   `backend/`:
   ```
   php bin/console importmap:require gridstack
   php bin/console importmap:require gridstack/dist/gridstack.min.css
   ```
2. **Aplicar la tabla nueva** en la base ya viva: el `CREATE TABLE
   xplaya_entity_layout` que quedó agregado al final de `database/schema.sql`
   (§10) — no hay un mecanismo de migraciones incremental en este proyecto
   todavía (`database/migraciones/` sigue vacía), así que es ese `CREATE
   TABLE` corrido a mano contra la base real.
3. **`phpunit`/`deptrac` reales.** Se actualizó
   `CompositeEntityMetaProviderTest` (el constructor de
   `CompositeEntityMetaProvider` ahora pide un `LayoutGatewayInterface` más),
   pero no se escribió ningún test nuevo para `DetailLayout`,
   `PdoLayoutGateway`, `SchemaSynchronizer::setDetailLayout()` ni los dos
   controladores nuevos — queda pendiente.
4. **Probar el editor en el navegador.** El drag-and-drop, el
   redimensionado de celdas y el guardado nunca se ejecutaron de verdad —
   es la parte con más superficie nueva (GridStack, un componente que este
   proyecto no había usado todavía) y la más probable de necesitar un
   ajuste "tras probarlo Cristian en vivo", mismo patrón que ya pasó con el
   picker de relaciones.

## Correcciones tras probarlo Cristian en vivo

Cuatro ajustes reales, encontrados recién al probar el editor en el
navegador — ninguno cambia una decisión de docs/38, todos son bugs o
huecos que la implementación original no había cubierto:

1. **`ConnectionIsolationPass`**: `PdoLayoutGateway` es un servicio nuevo
   que recibe `xplaya.pdo` directo, mismo molde que `PdoLabelGateway`/
   `PdoMenuGateway`/`EntityFormulaGateway` — pero quedó afuera de
   `ConnectionIsolationPass::ALLOWED`, así que el contenedor se negaba a
   compilar apenas arrancaba el kernel (`importmap:require`, que también
   compila). Sumada la entrada, misma justificación de "ciclo de
   bootstrapping" que `EntityFormulaGateway`/`RelationGateway`:
   `CompositeEntityMetaProvider` necesita este gateway para armar
   `EntityMeta::$detailLayout`, y `EntityMeta` es de lo que depende
   `DataAccess` — no puede pasar por `DataAccess` tampoco.

2. **GridStack ya no inyecta HTML por defecto.** Desde GridStack 9, el
   `content` de un widget se trata como texto plano (protección XSS de la
   librería) salvo que se habilite `GridStack.renderCB` a mano — sin eso,
   el HTML propio de cada celda (`widgetContentHtml()`) se veía crudo en
   pantalla en vez de renderizado. Se agregó el callback en `app.js`,
   confiando en él porque ese HTML es siempre propio, nunca dato sin
   confiar.

3. **Gravedad de GridStack (`float`).** Con `float: false` (el valor
   inicial), GridStack empuja cada celda hacia arriba para ocupar
   cualquier hueco horizontal libre en la fila de encima — un campo nunca
   podía quedar solo en su propia fila mientras hubiera lugar arriba
   (reportado en vivo: angostar un campo y soltar otro debajo lo pegaba
   junto al primero). `float: true` apaga esa gravedad: cada celda se
   queda exactamente donde se soltó o redimensionó.

4. **La posición horizontal de una celda se perdía al guardar.** El árbol
   solo guardaba una LISTA de celdas por fila, nunca su `x` — así que un
   campo dejado a la derecha de una fila (con nada a su izquierda)
   volvía a aparecer pegado a la izquierda en el detalle/formulario: el
   render simplemente pinta las celdas en orden, `col-{{ cell.width }}`
   una detrás de la otra, sin ningún hueco entre medio. Se agregó un
   tercer tipo de celda, **`DetailLayoutCell::spacer()`** — sin nombre ni
   contenido visual (ni siquiera la línea del separador), puro ancho —
   que `app.js` inserta automáticamente al guardar por cada hueco entre
   celdas reales de una fila (o antes de la primera, si no arranca en la
   columna 0). `SchemaSynchronizer::assertValidDetailLayout()` lo acepta
   igual que a un separador (sin nombre que validar); las dos plantillas
   de render lo pintan como un `<div class="col-N"></div>` vacío; el
   editor (`SchemaEntityLayoutPageController::placedItems()`) nunca lo
   manda como widget — no hay nada que arrastrar ni que quitar de un
   hueco — pero su ancho sigue sumando para que la próxima celda
   reconstruya el `x` correcto al reabrir el editor.

De paso, pedido explícito de Cristian tras la primera prueba en vivo: una
regla numerada (1 a 12) arriba de la grilla del editor, como referencia
visual fija contra el ancho variable de las celdas — puro Twig/CSS
(`entity_layout.html.twig`, `app.css`), sin ninguna lógica nueva.

5. **`acceptWidgets: true` rechazaba en silencio cualquier campo arrastrado
   desde "Campos disponibles".** Reportado en vivo ya con GridStack
   instalado y `sortablejs` andando bien en el menú (docs/28) — así que no
   era un problema de paquete, era GridStack mismo rechazando el drop.
   Causa: `acceptWidgets: true` no es una lista blanca abierta, es un atajo
   de la propia librería para "aceptar cualquier elemento externo que
   matchee el selector `.grid-stack-item`" — la clase que GridStack le
   agrega recién a las celdas que YA están adentro de una grilla, nunca a
   las filas de "Campos disponibles" (`.layout-available-field`, simples
   `list-group-item`). El chequeo interno de aceptación de GridStack
   (`s.matches(o)`, con `o = ".grid-stack-item"` cuando el valor es `true`)
   nunca daba `true` para esas filas, así que el drop se descartaba sin
   ningún error en consola — parecía "no pasa nada" al soltar. Se cambió
   `acceptWidgets: true` por `acceptWidgets: '.layout-available-field'` en
   `app.js` — el MISMO selector que ya recibe `GridStack.setupDragIn()` un
   poco más abajo, que es como tiene que ser: la grilla acepta exactamente
   lo que la lista de disponibles ofrece arrastrar. No afecta reordenar o
   redimensionar una celda que ya está adentro de la grilla — GridStack
   acepta ese caso por una rama completamente distinta (compara si el
   widget ya pertenece a esta misma instancia de grid), antes de siquiera
   mirar `acceptWidgets`.

## Qué queda fuera, a propósito

Sin cambios respecto a lo ya decidido en docs/38 §6: grupos de campos con
título, tabs, y widget según tipo de dato quedan para una etapa posterior.
