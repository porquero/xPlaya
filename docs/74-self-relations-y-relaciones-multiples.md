# 74 — Self-relations y relaciones múltiples entre el mismo par (B005)

## Pedido

"Continúa con B005" — el backlog (`ESTADO.md`) lo tenía anotado como
"`Uno a Uno` y self-relations" (docs/20 §5), uno de los tres puntos que
docs/20 había dejado fuera a propósito ("el caso simple primero"). Como
`Uno a Uno` y self-relations son dos features independientes (una nueva
forma de relación vs. sacar dos restricciones sobre las formas que ya
existen), se le presentaron a Cristian por separado; eligió la opción
recomendada: **self-relations primero**, dejando `Uno a Uno` para una
ronda aparte.

## Por qué self-relations arrastra "relaciones múltiples entre el mismo
## par"

docs/20 §0.3 había rechazado las dos cosas juntas ("sin self-relations...
y una sola relación por par de entidades, sin importar la dirección").
Investigando el alcance real de "solo self-relations" quedó claro que
son la misma restricción vista desde dos ángulos: una self-relation es,
por definición, una relación entre una entidad y sí misma — el par
`(Categoria, Categoria)`. Si además hay que respetar "una sola relación
por par", una entidad solo podría tener UNA jerarquía propia (p. ej.
"padre"/"hijos"), nunca dos (p. ej. "padre"/"hijos" Y
"revisor"/"revisados" sobre la misma entidad) — un self-relation
degenerado, casi sin uso real. Por eso esta ronda saca las dos
restricciones juntas, no solo la de self-relation.

## Qué se hizo

### 1. Los dos guardas eliminados, uno agregado

`Admin\SchemaSynchronizer::createRelation()` (Uno a Muchos/Muchos a Uno)
y `createManyToManyRelation()` (B004) tenían, cada uno, dos chequeos
idénticos en espíritu:

```php
if ($manyEntity === $oneEntity) {
    throw new \InvalidArgumentException('... self-relations quedan fuera de alcance.');
}
// ...
if ($this->relations->existsBetween($manyEntity, $oneEntity)) {
    throw new \LogicException('... esta fase permite una sola relación por par de entidades.');
}
```

Los dos se sacaron de los dos métodos. En su lugar, se agregó un guarda
NUEVO, específico de self-relations: cuando `$manyEntity === $oneEntity`
(o `$entityA === $entityB`), los dos nombres de relación no pueden
coincidir.

**Importante: esto deja la self-relation completa solo para Uno a
Muchos/Muchos a Uno (`createRelation()`)**. `createManyToManyRelation()`
sigue rechazando una self-relation, pero por un motivo DISTINTO que ya
existía antes de esta ronda y que esta ronda no resuelve: sus dos
columnas de tabla puente (`$columnA`/`$columnB`, vía
`JunctionNaming::columnFor()`) se derivan del nombre de ENTIDAD, nunca
del nombre de relación - en una self-relation las dos siempre son
idénticas (p. ej. `articulo_id` y `articulo_id`), y una tabla puente así
no podría distinguir un lado del otro. El guarda `$columnA === $columnB`
(ya existía, pensado originalmente solo como red de seguridad contra un
cambio futuro de `JunctionNaming`) ahora es el que efectivamente
rechaza este caso, con un mensaje de error específico para cuando
`$entityA === $entityB`. Ver "Qué queda fuera" más abajo.

Es necesario porque `CompositeEntityMetaProvider::buildAll()`
arma, para una fila de `xplaya_relation_definition`, dos
`RelationDefinition` — uno por lado del par — y en una self-relation los
dos lados son LA MISMA entidad: si además compartieran nombre,
`EntityMeta::relation($nombre)` (una búsqueda lineal) se quedaría con el
primero que encuentre, en silencio, dejando el segundo invisible.
Contra cualquier OTRA entidad esto ya lo detectaban los dos chequeos de
colisión de nombre que `createRelation()`/`createManyToManyRelation()`
ya hacían por lado (`$manyMeta->relation(...) !== null`) — el caso nuevo
es exclusivamente el del propio par consigo mismo.

### 2. El bug real que "relaciones múltiples" destapaba: `DataAccess::relate()`

Antes de tocar `SchemaSynchronizer`, se investigó todo lo que dependía de
la garantía "a lo sumo una relación por par" para no introducir un bug
silencioso al sacarla. Apareció uno real:
`DataAccess::fkColumnFor()` (usado por `relate()` para resolver, dado un
`HasMany` sin junction, qué columna FK filtrar) buscaba la columna
recorriendo las relaciones de la entidad destino por TIPO y ENTIDAD
DESTINO ("la" relación `BelongsTo` que apunta de vuelta a
`$sourceEntityType"), quedándose con la primera que encontraba. Mientras
"a lo sumo una relación por par" fue una garantía real, esa búsqueda
nunca podía ser ambigua. Con self-relations múltiples (dos `BelongsTo`
sobre la MISMA entidad, ambos con `targetEntity` igual a esa misma
entidad) la búsqueda deja de ser segura: pedir `relate('Categoria', id,
'revisados', ...)` podía terminar filtrando por la columna FK de
"padre" en vez de la de "revisor", devolviendo filas equivocadas sin
ningún error.

Se corrigió agregando `RelationDefinition::$counterpartName` (nuevo,
nullable): para una relación `BelongsTo`/`HasMany` declarada por el
Entity Manager, el nombre de la relación RECÍPROCA de la misma fila
(`CompositeEntityMetaProvider` ya conoce las dos, `belongsToName`/
`hasManyName` de la misma fila de `xplaya_relation_definition`).
`fkColumnFor()` ahora resuelve la columna directo por ese nombre, nunca
adivinando entre varios candidatos. El código que llama a
`excludingAlreadyRelated()`/`onlyUnassignedTo()` (el picker de "Solo
disponibles"/exclusión de ya-relacionados en `searchLabel()`, que solo
recibe un TIPO de entidad — nunca el nombre de una relación puntual —
así que no puede reusar `$counterpartName`) se quedó con la búsqueda
anterior por tipo+entidad, pero ahora explícitamente RECHAZA la
ambigüedad (más de un candidato) en vez de adivinar el primero en
silencio — los dos llamadores ya degradan a una búsqueda sin filtrar
ante un `\LogicException` (mismo `catch` de siempre), así que el picker
sigue funcionando, simplemente sin ese filtro puntual cuando hay más de
una relación posible — arreglar eso de raíz significaría hacer viajar
el nombre de la relación por la URL/JS del picker, fuera de alcance de
esta ronda.

### 2.1. Un segundo lugar donde `$counterpartName` podía perderse en silencio

`CompositeEntityMetaProvider::withRelationButtonOverrides()` (B048, la
excepción puntual de botones por relación) reconstruye un
`RelationDefinition` nuevo para pisar SOLO `$showCreateButton`/
`$showAttachButton` — su constructor lo hacía posicionalmente, sin pasar
`$counterpartName`, así que cualquier relación con un override de botón
configurado perdía silenciosamente la columna FK exacta que
`fkColumnFor()` necesita (B005) y volvía a fallar/adivinar. Se corrigió
agregando `counterpartName: $relation->counterpartName` a esa
reconstrucción — cubierto por
`test_relation_button_layout_override_does_not_break_fk_resolution_on_a_self_relation`.

### 3. `deleteRelation()` ya no identificaba una relación única por PAR

`SchemaSynchronizer::deleteRelation(string $entityA, string $entityB)` y
`SchemaDeleteRelationController` resolvían el borrado por el PAR de
entidades (`RelationGatewayInterface::findBetween()`) — correcto
mientras el par identificaba, como mucho, una relación. Con relaciones
múltiples entre el mismo par ya permitidas, el par deja de ser
suficiente: `deleteRelation('Categoria', 'Categoria')` no podría saber
si hay que borrar "padre"/"hijos" o "revisor"/"revisados".

`deleteRelation()` cambió de firma a `deleteRelation(string $entity,
string $relationName)` — identifica la relación por NOMBRE, visto desde
`$entity` (cualquiera de los dos lados), usando el método nuevo
`RelationGatewayInterface::findByName()`
(`RelationGateway::findByName()`), que busca por
`(many_entity, belongs_to_name)` O `(one_entity, has_many_name)` en vez
de por el par. `SchemaDeleteRelationController` ya resolvía `{relation}`
(el nombre) contra el `EntityMeta` de `{entity}` para validar que existe
antes de llamar a `deleteRelation()` — antes descartaba ese nombre y
pasaba solo `$relationDefinition->targetEntity`; ahora pasa el nombre
directo, sin ese paso intermedio.

`RelationGatewayInterface::existsBetween()` se eliminó (interfaz +
`RelationGateway` + los dos dobles de test en
`CompositeEntityMetaProviderTest`): dejó de tener un solo llamador en
todo el motor una vez sacados los dos guardas de §1.

### 4. Archivos tocados

- `packages/xplaya-core/src/Admin/SchemaSynchronizer.php` — los dos
  guardas eliminados + el nuevo guarda de mismo-nombre, en
  `createRelation()`/`createManyToManyRelation()`; `deleteRelation()`
  con la nueva firma.
- `packages/xplaya-core/src/Access/Meta/RelationDefinition.php` —
  `$counterpartName` nuevo.
- `packages/xplaya-core/src/Schema/CompositeEntityMetaProvider.php` —
  `buildAll()` completa `$counterpartName` al construir los
  `RelationDefinition` de una fila `BelongsTo`/`HasMany`.
- `packages/xplaya-core/src/Access/DataAccess.php` — `fkColumnFor()`
  reescrito para resolver por `$counterpartName` (usado por
  `relateViaForeignKey()`/`relate()`); `fkColumnForType()` nuevo,
  ambigüedad-segura, para `excludingAlreadyRelated()`/
  `onlyUnassignedTo()`.
- `packages/xplaya-core/src/Access/Contract/RelationGatewayInterface.php`
  / `Infrastructure/Persistence/RelationGateway.php` — `existsBetween()`
  eliminado, `findByName()` nuevo.
- `packages/xplaya-core/src/Http/Controller/SchemaDeleteRelationController.php`
  — pasa el nombre de la relación directo a `deleteRelation()`.
- `packages/xplaya-core/src/Http/Controller/SchemaAddRelationPageController.php`
  — ya no excluye a la propia entidad de `$otherEntities` (ver la
  sección del bug del picker, más abajo).
- `database/schema.sql` — `xplaya_relation_definition` sin el
  `UNIQUE KEY uq_relation_definition_pair (many_entity, one_entity)`.
- `database/migraciones/73-self-relations-y-relaciones-multiples.sql` —
  `ALTER TABLE ... DROP INDEX uq_relation_definition_pair` para una base
  ya existente.
- `backend/tests/Integration/SchemaSynchronizerTest.php` — tests nuevos
  para self-relation (`createRelation`/`createManyToManyRelation`),
  rechazo de nombre repetido, segunda relación entre el mismo par
  permitida, borrado por nombre desde cualquiera de los dos lados, y el
  test de regresión clave: dos self-relations sobre la misma entidad
  resuelven cada una su propia columna FK sin cruzarse
  (`test_relate_resolves_the_correct_fk_column_with_two_self_relations_on_the_same_entity`).
- `backend/tests/Unit/Schema/CompositeEntityMetaProviderTest.php` — los
  dos dobles de `RelationGatewayInterface` actualizados a la interfaz
  nueva (`findByName()` en vez de `existsBetween()`).

## Bug encontrado probando en el navegador: el picker de "entidad
## relacionada" excluía a la propia entidad

Cristian probó el flujo real (`/admin/schema/entities/{Entity}/relations/new`)
y la propia entidad no aparecía como opción en el desplegable "entidad
relacionada" — el backend ya soportaba self-relations, pero la UI nunca
lo dejaba pedir una. Causa: `SchemaAddRelationPageController::__invoke()`
armaba la lista de opciones con

```php
$otherEntities = array_values(array_filter(
    array_keys($this->entities->all()),
    static fn (string $name): bool => $name !== $entity,
));
```

— un filtro escrito intencionalmente para la restricción "sin
self-relations" que regía antes de esta ronda, nunca actualizado cuando
se sacó esa restricción del backend. Se sacó el filtro
(`$otherEntities` ahora es, simplemente, todas las entidades) y se
corrigió el docblock del controlador, que todavía decía "sin
self-relations y una sola relación por par" como si siguiera vigente.
Mismo formulario para las tres direcciones (Muchos a uno/Uno a
muchos/Muchos a muchos), así que el fix alcanza a las tres — aunque
Muchos a Muchos consigo misma sigue rechazada por el motivo de la
sección anterior, ahora al menos con un mensaje de error claro en vez
de aparecer inalcanzable desde el desplegable.

## `ALTER TABLE` manual pendiente contra tu base real

Correr `database/migraciones/73-self-relations-y-relaciones-multiples.sql`
una sola vez — sin este paso, un segundo `INSERT` sobre el mismo par de
entidades sigue siendo rechazado por MySQL aunque el motor ya lo
permita, y una self-relation con dos nombres distintos fallaría igual.

## Qué queda fuera

- **Self-relation Muchos a Muchos (`createManyToManyRelation()`)**: NO
  funciona todavía, a diferencia de Uno a Muchos/Muchos a Uno — ver el
  recuadro "Importante" en §1 más arriba. Detectado DESPUÉS de escribir
  la primera versión de este documento (probando el flujo real en el
  navegador), no una decisión de alcance a propósito como el resto de
  esta lista. Queda como deuda técnica concreta: derivar las dos
  columnas de la tabla puente por nombre de RELACIÓN en vez de por
  nombre de entidad para este caso, y enseñarle a
  `DataAccess::relateViaJunction()`/`attachManyToMany()`/
  `detachManyToMany()`/`junctionColumnFor()` a elegir la columna por
  relación específica en vez de por tipo de entidad — el mismo patrón
  que `RelationDefinition::$counterpartName` ya resuelve para
  Uno a Muchos/Muchos a Uno (§2).
- **`Uno a Uno`**: la otra mitad de docs/20 §5 — elegida por Cristian
  para una ronda aparte. Sigue sin existir ni el caso
  `RelationType::OneToOne` ni el FK con `UNIQUE` que necesitaría.
- **El picker de `searchLabel()` (`excludeRelatedToType`/
  `onlyUnassignedTo`) sigue sin distinguir entre relaciones ambiguas** —
  ver §2 más arriba. Se degrada con seguridad (sin filtrar, nunca con
  el filtro equivocado) en vez de resolverse del todo; resolverlo del
  todo significa hacer viajar el nombre de la relación por la URL del
  picker, no solo por `DataAccess`.
- **`SchemaDeleteRelationController`/`deleteRelation()` no ofrecen
  todavía una forma de elegir, desde la UI, CUÁL relación borrar cuando
  hay más de una entre el mismo par con el mismo nombre visible en dos
  pantallas distintas** — no aplica hoy porque cada relación ya tiene un
  nombre único por entidad (el guarda de colisión de nombres lo
  garantiza), pero si alguna vez dos relaciones distintas comparten
  nombre EN ENTIDADES DISTINTAS del mismo par... no, eso no puede pasar
  tampoco (el nombre es único dentro del meta de una entidad, no global)
  — se deja esta nota solo para que quede constancia de que se pensó el
  caso.

## Qué falta para probarlo

1. Correr la migración 73 contra la base real.
2. Crear una self-relation (p. ej. `Categoria` "padre"/"hijos") desde
   `/admin/schema/entities/Categoria` y confirmar que el campo `padreId`
   y las dos relaciones (`padre` BelongsTo, `hijos` HasMany) aparecen en
   el mismo `EntityMeta` de `Categoria`.
3. Crear una segunda self-relation sobre la misma entidad (p. ej.
   "revisor"/"revisados") y confirmar que las dos conviven sin pisarse.
4. Intentar crear una self-relation con el mismo nombre en los dos lados
   y confirmar el rechazo.
5. Intentar crear una segunda relación normal (no self) entre un par que
   ya tenía una, y confirmar que ahora se permite.
