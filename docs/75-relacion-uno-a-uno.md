# 75 — Relación Uno a Uno (B005)

## Pedido

"Bien, vamos con la relación Uno a Uno" — la segunda mitad de B005 (la
primera, self-relations y relaciones múltiples entre el mismo par, quedó
en docs/74). Es la última de las tres formas de relación que docs/20 §0.1
había dejado fuera a propósito en la primera ronda ("el caso simple
primero"): Muchos a Muchos ya se resolvió en docs/47 (B004), y ahora Uno a
Uno cierra la lista.

Antes de escribir código se le preguntó a Cristian cómo mostrar el lado
recíproco (`HasOne`) en el detalle de la entidad: reusar el panel de
"registros relacionados" que `HasMany`/`ManyToMany` ya tienen, o un campo
simple de solo lectura, igual que un `BelongsTo`. Eligió **campo simple**.

## Por qué Uno a Uno es "lo mismo que Uno a Muchos, más una restricción"

En MySQL (y en el motor, `RelationType`) un Uno a Uno no es una forma
físicamente distinta de un Uno a Muchos/Muchos a Uno: es la MISMA columna
FK en la MISMA tabla, con un `UNIQUE KEY` encima. El lado que tiene la
columna sigue siendo un `BelongsTo` común y corriente — mismo formulario
de edición, mismo picker de búsqueda, mismo `EntityDetailPageController::
relationLabels()` que ya resuelve cualquier `BelongsTo` a un texto plano.
Lo único genuinamente nuevo es:

1. Un cuarto tipo en `RelationType` (`HasOne`) para el lado recíproco, en
   vez de reusar `HasMany` — necesario porque el detalle de la entidad
   decide panel-vs-campo-simple mirando el tipo de la relación
   (`EntityDetailPageController::relatedSections()`/`oneToOneFields()`).
2. Una restricción `UNIQUE` sobre la columna FK, que hasta ahora no tenía
   ningún mecanismo que la agregara dinámicamente (`addColumn()` nunca la
   puso, `createJunctionTable()` la usa pero sobre una tabla puente nueva,
   no sobre una columna que ya existe).
3. Una forma de resolver el lado `HasOne` para mostrarlo como campo: a
   diferencia de un `BelongsTo` (que lee la columna FK directo de `$row`),
   el lado recíproco NO tiene columna propia — hace falta una consulta.

## Qué se hizo

### 1. `RelationType::HasOne` (nuevo)

`Access/Meta/RelationType.php` — mismo criterio que el resto del enum:
documenta la forma, `DataAccess::relate()` sigue sin usarlo para decidir
el JOIN, solo para decidir qué camino de resolución tomar (ver más abajo).

### 2. `SchemaGatewayInterface::addUniqueKey()` (nuevo)

`ALTER TABLE ... ADD UNIQUE KEY` sobre una columna que ya existe, mismo
criterio de `assertIdentifier()` que `addColumn()`/`createJunctionTable()`
ya usan (nombres de columna/tabla concatenados en el DDL, nunca
bindeados — no son valores). El nombre del índice físico es
`uq_{columna}` — una relación Uno a Uno nunca comparte columna FK con
otra (cada una provisiona la suya propia), así que no hace falta
desambiguar contra el nombre de la tabla.

MySQL/MariaDB tratan cada `NULL` como distinto bajo `UNIQUE` — una
relación Uno a Uno opcional (la columna FK es nullable, igual que
cualquier `BelongsTo` que `createRelation()` ya provisiona) convive sin
problema con múltiples filas sin relación todavía.

### 3. `SchemaSynchronizer::createOneToOneRelation()` (nuevo, hermano de `createRelation()`)

Mismos parámetros y mismos guardas que `createRelation()` (entidades
existentes, nombres no vacíos, choque de nombre propio o con un campo
existente en cualquiera de los dos lados, nombres iguales en una
self-relation). La única diferencia real: después de provisionar la
columna FK (`provisionField()`, igual que `createRelation()`), una
segunda `ALTER TABLE` agrega la `UNIQUE` (`SchemaGateway::
addUniqueKey()`) antes de escribir la fila en
`xplaya_relation_definition` (`RelationGatewayInterface::
insertOneToOne()`, `relation_type = 'OneToOne'`).

Una self-relation Uno a Uno (`$manyEntity === $oneEntity`) no tiene el
problema que sí tiene una self-relation Muchos a Muchos (docs/74, columnas
de tabla puente colisionando): sigue siendo una sola columna FK, igual
que su equivalente Uno a Muchos — el mismo guarda de nombres-iguales de
`createRelation()` alcanza.

### 4. `xplaya_relation_definition` — ninguna `ALTER TABLE` global hace falta

`relation_type VARCHAR(20)` ya admite `'OneToOne'` (8 caracteres),
`fk_column`/`via_table` ya tienen exactamente la nullability que esta
forma necesita (`fk_column` NOT NULL como `ManyToOne`, `via_table` NULL
como `ManyToOne`). A diferencia de self-relations (docs/74, migración 73,
que sacaba un `UNIQUE KEY` de la tabla ENTERA) o de Muchos a Muchos
(docs/47, que agrega una tabla puente nueva), Uno a Uno no toca el
esquema global en absoluto — cada `UNIQUE KEY` es una `ALTER TABLE` por
relación, disparada por `createOneToOneRelation()` en el momento en que
un administrador la crea. Por eso esta ronda **no tiene una migración
`database/migraciones/NN-*.sql`** — no hay nada que traer al día en una
base ya existente.

`database/schema.sql` solo se actualizó en los comentarios de
`xplaya_relation_definition` (documentación, no DDL).

### 5. Lado `HasOne` en `CompositeEntityMetaProvider::buildAll()`

Rama nueva paralela a la de `ManyToMany`: para una fila
`relationType === 'OneToOne'`, el lado `many_entity` recibe exactamente
el mismo `RelationDefinition` `BelongsTo` que una fila `ManyToOne`
(mismo `counterpartName`); el lado `one_entity` recibe `HasOne` en vez de
`HasMany`, también con `counterpartName` — así que `DataAccess::
fkColumnFor()` lo resuelve exactamente igual que a un `HasMany` sin
junction, sin ningún caso especial.

### 6. `DataAccess::relate()` — HasOne resuelve por `relateViaForeignKey()`

La condición que antes solo dejaba pasar `HasMany` sin `viaTable` ahora
también deja pasar `HasOne` (que nunca tiene `viaTable`). No hace falta
ningún límite explícito a una fila: la restricción `UNIQUE` de la base
garantiza que nunca haya más de una — `relate()` simplemente nunca ve
una segunda. El docblock de `fkColumnFor()` (que había quedado
desactualizado ya desde docs/74 — seguía diciendo "a lo sumo una
relación por par", una garantía que ya no existe) se corrigió de paso.

### 7. Campo simple para el lado `HasOne`: `EntityDetailPageController::oneToOneFields()`

Decisión de Cristian: NO el panel de "registros relacionados"
(`relatedSections()`) que `HasMany`/`ManyToMany` reciben — un campo de
solo lectura, igual que como se ve un `BelongsTo` hoy
(`relationLabels()`). La diferencia técnica entre los dos es real: un
`BelongsTo` lee su valor directo de `$row` (la columna FK vive en ESTA
entidad); un `HasOne` no tiene columna propia — vive del lado
`BelongsTo`, en la OTRA entidad — así que no hay forma de leerlo de
`$row`. `oneToOneFields()` hace su propia consulta (`DataAccess::
relate()` con `QueryCriteria(limit: 1)`, mismo patrón que
`relatedSections()` ya usa para `HasMany`/`ManyToMany`, la única consulta
de "una fila con un filtro" que el motor sabe hacer hoy) y devuelve, por
cada relación `HasOne`, el nombre de la relación y la etiqueta del
registro relacionado (o `null` si todavía no hay ninguno).

**Decisión de diseño no consultada explícitamente, tomada por
consistencia con el resto de la pantalla**: este campo se muestra en su
propia franja fija (una tarjeta nueva en `entity/detail.html.twig`,
entre el layout configurable y el panel de "registros relacionados"),
NUNCA dentro del layout de detalle administrable
(`$meta->detailLayout`). No podía ser de otra forma sin agrandar mucho
el alcance: el layout configurable solo conoce columnas físicas
(`field_definition`), y un `HasOne` no tiene ninguna — agregar soporte
para "campos" no respaldados por una columna en el admin de layouts es
un capítulo aparte, no pedido acá. Es exactamente el mismo criterio que
ya rige el panel de `relatedSections()`: tampoco es configurable, siempre
aparece en el mismo lugar fijo.

### 8. Formulario de alta de relación: dos opciones nuevas

`admin/schema/relation_new.html.twig` — el `<select>` de tipo de relación
ahora tiene, además de "Muchos a uno"/"Uno a muchos"/"Muchos a muchos",
dos opciones más: **"Uno a uno (esta entidad tiene la clave)"** y **"Uno
a uno (la otra entidad tiene la clave)"** (`oneToOneAsMany`/
`oneToOneAsOne`) — mismo par de opciones espejadas que ya existe para
Uno a Muchos/Muchos a Uno, por el mismo motivo: declarar la relación
desde cualquiera de las dos entidades sin tener que navegar a la otra.
"Muchos"/"uno" en los nombres de estas dos opciones no implica que Uno a
Uno admita más de un registro — es el mismo nombre heredado de la forma
física (quién tiene la columna), ver el docblock de
`RelationGatewayInterface::insertOneToOne()`.

`SchemaAddRelationPageController` traduce la selección a
`createOneToOneRelation(manyEntity, oneEntity, ...)` exactamente igual
que ya traduce `manyToOne`/`oneToMany` a `createRelation()`.

`backend/assets/app.js` — el resumen en lenguaje llano y las etiquetas de
los dos campos de nombre se ajustan para Uno a Uno: el lado con la
columna FK usa el mismo texto que Uno a Muchos ("Nombre del campo en X,
apunta a Y"), el lado recíproco cambia de "Nombre de la **colección** en
Y, agrupa los Z **relacionados**" a "Nombre del **campo** en Y,
identifica el/la Z **relacionado**" (singular, no colección) — y el
resumen final aclara la restricción UNIQUE en vez de hablar de "listar".

## Qué NO se tocó, a propósito

- **Formularios de alta/edición**: un `HasOne` no aparece nunca en el
  formulario de la entidad que lo tiene (ni como campo editable ni como
  picker) — ninguno de los dos controladores
  (`EntityCreatePageController`/`EntityEditPageController`) ni
  `EntityFormFields` filtran hoy por tipo de relación salvo `BelongsTo`
  explícitamente, así que un `HasOne` los atraviesa invisible, exactamente
  igual que un `HasMany` ya lo hacía antes de esta ronda. No hizo falta
  ningún cambio para lograr esto - ya funcionaba así.
- **Picker/buscador para asignar el lado `HasOne`** desde la propia
  entidad "uno": no existe (ni se pidió) - para asociar un registro hay
  que editarlo desde el lado `BelongsTo` (el picker común de cualquier
  `BelongsTo`), igual que ya es el único camino para asociar un hijo a un
  padre en Uno a Muchos.
- **Migración SQL**: no hace falta ninguna - ver §4 más arriba.

## Qué falta para probarlo

1. Crear una relación Uno a Uno desde `/admin/schema/entities/{entidad}/relations/new`
   (por ejemplo `Person`/`Passport`, "esta entidad tiene la clave" desde
   `Passport`) y confirmar que aparece el campo `ownerId` en el
   formulario de `Passport` (picker común de `BelongsTo`) y el campo de
   solo lectura "Passport" en el detalle de `Person` (franja nueva,
   antes del panel de registros relacionados si hay alguno).
2. Asociar un `Passport` a una `Person` y confirmar que el campo aparece
   resuelto (no un id crudo) en el detalle de `Person`.
3. Intentar asociar un segundo `Passport` a la MISMA `Person` y confirmar
   el error de MySQL (restricción `UNIQUE`) - todavía no hay un mensaje
   de error específico y amigable para este caso, llega el error crudo de
   la base.
4. Crear una self-relation Uno a Uno y confirmar que no tiene el problema
   de columnas colisionando que sí tiene Muchos a Muchos consigo misma
   (docs/74).

## Archivos tocados

- `packages/xplaya-core/src/Access/Meta/RelationType.php` — caso `HasOne`
  nuevo.
- `packages/xplaya-core/src/Access/Contract/SchemaGatewayInterface.php` /
  `Infrastructure/Persistence/SchemaGateway.php` — `addUniqueKey()`
  nuevo.
- `packages/xplaya-core/src/Access/Contract/RelationGatewayInterface.php`
  / `Infrastructure/Persistence/RelationGateway.php` —
  `insertOneToOne()` nuevo, docblock de `findAll()` actualizado.
- `packages/xplaya-core/src/Admin/SchemaSynchronizer.php` —
  `createOneToOneRelation()` nuevo.
- `packages/xplaya-core/src/Schema/CompositeEntityMetaProvider.php` —
  rama nueva en `buildAll()` para `relationType === 'OneToOne'`.
- `packages/xplaya-core/src/Access/DataAccess.php` — condición de
  `relate()` extendida a `HasOne`; docblock de `fkColumnFor()`
  corregido (ya estaba desactualizado desde docs/74).
- `packages/xplaya-core/src/Http/Controller/EntityDetailPageController.php`
  — `oneToOneFields()` nuevo, llamado desde `__invoke()`.
- `packages/xplaya-core/src/Resources/views/entity/detail.html.twig` —
  franja fija nueva para `oneToOneFields`.
- `packages/xplaya-core/src/Http/Controller/SchemaAddRelationPageController.php`
  — direcciones `oneToOneAsMany`/`oneToOneAsOne` nuevas.
- `packages/xplaya-core/src/Resources/views/admin/schema/relation_new.html.twig`
  — dos opciones nuevas en el `<select>`, sufijo del segundo campo de
  nombre partido en pre/post para poder cambiar su texto por JS.
- `backend/assets/app.js` — íconos, `sides()`, textos y resumen para las
  dos direcciones nuevas.
- `database/schema.sql` — comentarios de `xplaya_relation_definition`
  actualizados (sin cambio de DDL).
- `backend/tests/Integration/SchemaSynchronizerTest.php` — tests nuevos:
  creación permitida, rechazo de nombre repetido en self-relation,
  restricción UNIQUE verificada contra la base real, y `relate()`
  resolviendo el lado `HasOne` (vacío y con un registro).
- `backend/tests/Unit/Schema/CompositeEntityMetaProviderTest.php` — los
  dos dobles de `RelationGatewayInterface` actualizados con
  `insertOneToOne()`.
- `docs/20-relaciones-entre-entidades.md` — §5 corregido (Muchos a
  Muchos y Uno a Uno ya no están pendientes).
