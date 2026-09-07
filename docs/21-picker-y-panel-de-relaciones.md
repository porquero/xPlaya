# 21 — Picker y panel de registros relacionados

Pedido de Cristian: "implementa el widget para seleccionar y ver
registros asociados en las entidades" — un campo de selección que levanta
un modal para elegir el registro único, y para el caso de muchos
registros, una tabla inferior con un botón para seleccionar registros
relacionados y que muestre todos los asociados. Es exactamente lo que
docs/20 §5 dejó pendiente a propósito ("Picker/panel de registros
relacionados en el CRUD").

## 0. Alcance de esta ronda

Solo dos formas de relación, las mismas que administra el Entity Manager
de docs/20:

- **`BelongsTo`** (el lado con la columna FK, p. ej. `Contact.accountId`):
  campo de selección único, modal de búsqueda, un solo resultado posible.
- **`HasMany` sin tabla de junction** (el lado inverso — lo único que
  produce `SchemaSynchronizer::createRelation()`, docs/20 §4): tabla de
  registros ya relacionados + botón para seleccionar más + "Quitar" por
  fila.

**`ManyToMany` queda fuera de esta ronda** (relaciones con tabla de
junction real, como `Account.contacts` vía `account_contact`): agregar o
quitar ahí implica insertar/borrar filas en la tabla puente, no editar un
campo del registro destino — un mecanismo distinto al que este capítulo
construye, y hoy no existe un escritor de junction genérico (solo
`replaceTeams()`, específico de `entity_team`). Ver §5.

## 1. Por qué alcanza con buscar por un solo campo

Cada entidad ya tiene una noción de "cómo se muestra en una lista":
`Layout::$listFields[0]` — la misma columna que
`EntityListPageController` usa como principal en `/entities/{type}`. Este
capítulo reutiliza exactamente ese campo como "etiqueta" para picker y
panel, sin agregar ningún concepto nuevo a `Layout`/`EntityMeta`: buscar
un `Contact` para vincularlo a una `Account` busca por el mismo campo que
ya se ve como columna principal en la lista de `Contact`.

Esto define un buscador angosto a propósito, separado de cualquier
lenguaje de filtro genérico — `ListEntitiesController` ya documenta que
un filtro genérico por querystring es "un diseño no trivial en sí mismo,
no algo para improvisar en línea" (docs/12 §6). Este capítulo no toca esa
decisión ni la expande: agrega un único método de búsqueda, por un único
campo, exclusivamente para el picker.

## 2. `DataAccess::searchLabel()` / `EntityGatewayInterface::searchRows()`

```php
public function searchLabel(string $entityType, string $term, UserContext $actor, int $limit = 20): ResultCollection
```

Resuelve el campo etiqueta (`listFields[0]`), confirma que sea legible
por este actor (`FieldSecurity::readableFields()`) y por este actor
exista como campo real, y hace un `LIKE '%término%'` sobre su columna
física vía `EntityGatewayInterface::searchRows()` (Doctrine DBAL,
parametrizado — nunca concatenado). Si no hay campo etiqueta legible, o
el término viene vacío (el modal recién se abrió), se degrada a listar
sin filtrar en vez de fallar: un picker vacío es peor que uno sin
buscador.

`searchRows()` escapa `%`, `_` y `\` del término del usuario con
`addcslashes()` antes de envolverlo en `%...%`, para que esos caracteres
no se interpreten como comodines de SQL — el escape por defecto de
MySQL/MariaDB para `LIKE` es la barra invertida, así que no hace falta
una cláusula `ESCAPE` explícita.

## 3. `DataAccess::relate()` ahora resuelve `HasMany` sin junction

`relate()` (docs/03) ya sabía resolver `ManyToMany`/`HasMany` vía tabla
de junction y `PolymorphicChildren` vía columnas de padre — pero un
`HasMany` con `viaTable === null` (exactamente lo que produce
`createRelation()`, docs/20 §4) lanzaba directamente
`InvalidArgumentException`, porque nada lo llamaba todavía (docs/20 §5,
último punto).

`relateViaForeignKey()` lo resuelve como un filtro simple: busca en
`$targetMeta->relations` la `BelongsTo` que apunta de vuelta a la entidad
origen (`fkColumnFor()`) y filtra la tabla del destino por esa columna —
la imagen espejo de cómo `related()` (docs/19) ya lee un `BelongsTo`
como una simple lectura de columna. Es seguro asumir que existe como
mucho una — docs/20 rechaza una segunda relación entre el mismo par de
entidades, en cualquier dirección (`existsBetween()`), así que a lo sumo
una `BelongsTo` en `$targetMeta` puede apuntar a la entidad origen.

## 4. Los cuatro controladores nuevos

- **`EntityPickerSearchController`** — `GET /entities/{type}/picker?q=...`
  (prioridad 10, igual que `/entities/{type}/new`, para no perder contra
  `EntityDetailPageController`'s `{id}`). Envoltorio fino sobre
  `searchLabel()`: devuelve `{data: [{id, label}], total}`. Sin acceso de
  lectura a `{type}`, devuelve una lista vacía en vez de un error — el
  modal que lo llama ya sabe qué entidad está buscando.
- **`EntityRelationAttachController`** — `POST /entities/{type}/{id}/
  relations/{relationName}/attach`. Valida que la relación sea `HasMany`
  sin `viaTable`, confirma lectura del registro origen, y por cada id
  recibido (`ids[]`) llama `DataAccess::update($targetEntity, $targetId,
  [$fkField => $id], $actor)` — "vincular" es literalmente editar el
  campo FK del registro destino, lo mismo que un admin llenando ese campo
  a mano en el formulario de edición del destino. Cada id es una llamada
  independiente: una falla de permiso en un id no aborta el resto,
  reportado como mensajes flash de éxito/error por separado.
- **`EntityRelationDetachController`** — `POST /entities/{type}/{id}/
  relations/{relationName}/detach`, el complemento: un solo `targetId`,
  mismo `update()` pero con el campo FK a `null`. Nunca falla por una
  restricción `NOT NULL` — `provisionField()` (docs/20 §3) siempre crea
  esa columna anulable.
- Los tres viven en `Http/Controller/`, registrados en
  `Resources/config/services.yaml` junto a los demás controladores del
  Entity Manager genérico (docs/14).

Los dos de escritura piden el mismo formulario de reciprocidad
(`reciprocalFkField()`, duplicado entre los dos controladores — mismo
criterio que ya usa `assignableUsers()` entre `EntityCreatePageController`
y `EntityEditPageController`, docs/14): recorren
`$targetMeta->relations` buscando la `BelongsTo` que apunta de vuelta a
`$sourceEntityType`.

## 5. La UI: campo de selección + panel

**Campo de selección** (`EntityFormFields`, para un `BelongsTo`): un
campo lógico `{relación}Id` que coincide con una relación `BelongsTo`
declarada en la entidad recibe el widget `'relation'` en vez del
`<input type=text>` genérico que tenía antes de este capítulo — chequeo
agregado antes del `match(FieldType)` de siempre, así que un campo
`{x}Id` que no corresponde a ninguna relación declarada sigue cayendo en
el `text` de siempre. `EntityFormFields` sigue sin hacer I/O (su propio
docblock lo exige): la etiqueta del valor actual (`relationLabel`) la
resuelven los controladores de alta/edición ANTES de llamar a `build()`,
vía un `relationLabels()` privado que llama a `DataAccess::find()` sobre
cada `BelongsTo` con valor — el mismo patrón que ya existía para
`assignableUsers()`. El widget en Twig
(`entity/_form_fields.html.twig`) es un `input hidden` con el id real +
un `input readonly` con la etiqueta + un botón "Buscar" que abre un
modal por campo (`#picker-modal-{name}`).

**Panel de relacionados** (`entity/detail.html.twig`, alimentado por
`EntityDetailPageController::relatedSections()`): una tarjeta por cada
`HasMany` sin junction en la entidad — llama a `DataAccess::relate()`
(límite 50 registros) y arma `{id, label}` por fila con el mismo criterio
de etiqueta que el picker (`listFields[0]`). Una relación sin acceso de
lectura al destino se omite del todo, no se muestra vacía ni rompe la
página — mismo criterio de "no revelar de más" que ya usa el 404 de
`find()`. Cada tarjeta tiene una tabla con "Quitar" por fila (form POST a
`.../detach`) y un botón "Seleccionar registros relacionados" que abre un
modal de selección múltiple: buscador + resultados + "chips" (un
`<input type=hidden name="ids[]">` por selección) que persisten aunque
se vuelva a buscar, hasta enviar el form a `.../attach`.

**El JS compartido** (`backend/assets/app.js`, un solo bloque nuevo,
mismo patrón de "un solo entrypoint" que ya usa el toggle de tema): busca
todos los `.relation-picker-search` del documento, hace debounce de
~250ms sobre el evento `input`, y llama a
`GET /entities/{targetEntity}/picker?q=...`. Dos modos, decididos por qué
atributos `data-*` trae el input de búsqueda:

- `data-single-for` + `data-single-display`: clic en un resultado fija el
  id/etiqueta y cierra el modal (`window.bootstrap.Modal`, que Tabler ya
  expone globalmente — nunca se importa Bootstrap aparte, docs/15).
- `data-multi-chips`: clic en un resultado agrega un chip al contenedor
  indicado (sin duplicar, sin cerrar el modal) para ir armando la
  selección antes de enviar "Relacionar".

Al abrirse cualquiera de los dos modales (`shown.bs.modal`) se limpia el
buscador y se dispara una búsqueda vacía — `searchLabel()` la degrada a
"listar sin filtrar" (§2), así que el modal nunca abre completamente
vacío.

## 6. Lo que sigue sin resolver

- **`ManyToMany`** (§0): necesita un escritor de junction genérico
  (insertar/borrar filas en `account_contact`-como), que no existe hoy —
  sería un capítulo aparte.
- **Self-relations y relaciones múltiples entre el mismo par**: siguen
  sin existir (docs/20 §5) — no hay nada que este capítulo pueda ofrecer
  ahí, porque `createRelation()` las rechaza antes de escribir nada.
- **Paginación del panel**: `relatedSections()` trae como mucho 50 filas
  por relación (`RELATED_LIMIT`), sin "ver más" — una entidad con más de
  50 registros relacionados no los muestra todos.
- **Reordenar/reflejar en vivo el picker single tras "Quitar"**: quitar
  una relación recarga la página entera (el form de detach es un POST
  normal), no hay actualización sin recargar.

## 7. Verificación

1. Abrir el formulario de edición de un `Contact` que tenga una relación
   `BelongsTo` hacia `Account` (de código o creada por docs/20) — el
   campo de esa relación debe mostrarse como texto de solo lectura +
   botón "Buscar", no como `<input>` plano.
2. Click en "Buscar": el modal debe abrir con una lista inicial (sin
   escribir nada) y filtrar a medida que se escribe.
3. Elegir un resultado: el modal se cierra, el texto de solo lectura
   muestra la etiqueta elegida, y guardar el formulario debe persistir la
   relación (confirmar en el detalle del `Contact`).
4. Abrir el detalle de esa `Account`: debe aparecer una tarjeta con el
   nombre de la relación `HasMany` (p. ej. "contacts"), listando el
   `Contact` recién vinculado.
5. Click en "Seleccionar registros relacionados": elegir uno o más
   `Contact` (deben ir apareciendo como chips), enviar "Relacionar", y
   confirmar que aparecen en la tabla.
6. Click en "Quitar" en una fila: confirmar que desaparece de la tabla y
   que el `Contact` correspondiente ya no muestra esa `Account` en su
   propio campo de selección.
7. Confirmar que una relación `ManyToMany` (p. ej. si existiera una
   entidad con `account_contact`) NO aparece en el panel de relacionados
   — es de las que quedan fuera de esta ronda (§0).
