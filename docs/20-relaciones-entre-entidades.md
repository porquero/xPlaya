# 20 — Relaciones entre entidades

Pedido de Cristian: administrar relaciones entre entidades desde el
Entity Manager (docs/17), "como ya sabemos es administrable desde cada
entidad en el sistema considerando los tipos de relaciones que permite
MySQL", con la documentación de Entity Manager de EspoCRM como referencia
(https://docs.espocrm.com/administration/entity-manager/#relationships).

## 0. Alcance de esta ronda (tres decisiones de Cristian)

Antes de tocar código se investigó el estado real de las relaciones en el
motor (`RelationType`, `RelationDefinition`, `DataAccess::relate()`,
`related()` de docs/19) y se le presentaron tres decisiones a Cristian,
las tres resueltas con la opción recomendada:

1. **Tipo de relación soportado**: Uno a Muchos / Muchos a Uno
   únicamente. EspoCRM también ofrece Muchos a Muchos y Uno a Uno — quedan
   fuera de esta ronda (ver §5, "Lo que falta").
2. **Profundidad de la UI**: solo administrar la relación (crear el campo
   FK y el metadato), sin picker ni panel de registros relacionados en el
   CRUD (docs/14) todavía. Es decir: esto es Entity Manager, no el CRUD.
3. **Casos especiales**: el caso simple primero — sin self-relations
   (una entidad relacionada consigo misma) y una sola relación por par de
   entidades, sin importar la dirección.

## 1. Por qué Uno a Muchos / Muchos a Uno son la misma relación

En MySQL (y en el motor, `RelationType`, `Access/Meta/RelationType.php`)
no existen dos relaciones distintas para "Account tiene muchos Contact" y
"Contact pertenece a una Account" — es la misma columna FK vista desde
los dos lados. `RelationType` ya lo modela así desde antes de esta ronda:

- `BelongsTo` — la entidad que tiene la columna (`Contact.accountId`).
- `HasMany` — el lado inverso, sin columna propia (`Account` "tiene"
  varios `Contact`, filtrando por `accountId`).

Este capítulo simplemente le da a un administrador una forma de crear ESE
par (una columna nueva + los dos `RelationDefinition` que la describen)
sin escribir una clase `*Definition` a mano — lo mismo que docs/17 ya
hizo para campos sueltos, ahora para relaciones.

Se sigue la terminología de EspoCRM en el formulario ("Muchos a uno" /
"Uno a muchos", relativo a la entidad desde la que se abre el formulario)
porque es la que Cristian trajo como referencia, pero por dentro se
resuelve siempre a los mismos dos lados:

- **`manyEntity`** — la entidad que se queda con la columna FK.
- **`oneEntity`** — la entidad referenciada por esa columna.

Si desde la página de `Contact` elegís "Muchos a uno" (Contact tiene una
Account), `manyEntity = Contact`, `oneEntity = Account`. Si desde
`Account` elegís "Uno a muchos" (Account tiene muchos Contact), es
exactamente la misma relación vista al revés: `manyEntity = Contact`,
`oneEntity = Account` de nuevo. El controlador (`SchemaAddRelationPageController`)
hace ese despeje antes de llamar a `SchemaSynchronizer::createRelation()`
— la columna FK termina siempre del lado "muchos", nunca en la entidad
desde la que abriste el formulario porque sí.

## 2. Almacenamiento: una tabla nueva, independiente de field_definition

`xplaya_relation_definition` (nueva):

```sql
CREATE TABLE xplaya_relation_definition (
    id                  VARCHAR(24)  NOT NULL,
    many_entity         VARCHAR(100) NOT NULL,
    one_entity          VARCHAR(100) NOT NULL,
    belongs_to_name     VARCHAR(100) NOT NULL,
    has_many_name       VARCHAR(100) NOT NULL,
    fk_column           VARCHAR(64)  NOT NULL,
    created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted             TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_relation_definition_pair (many_entity, one_entity)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

Independiente de `xplaya_entity_definition`/`xplaya_field_definition` a
propósito, mismo criterio que ya usa `xplaya_entity_formula` (docs/19
§2): una relación referencia entidades que ya existen, así que no
necesita el "managed"/"customizable" de esas dos tablas más allá de lo
que `SchemaSynchronizer::createRelation()` ya valida antes de escribir
(§3). La entidad `one_entity` en particular puede no ser "customizable" —
ni siquiera "managed" — porque no recibe ninguna columna nueva: solo
`many_entity` la recibe.

`belongs_to_name`/`has_many_name` son los nombres lógicos de la relación
en cada lado (p. ej. `account`/`contacts`) — nunca se derivan uno del
otro. El campo FK que se crea en `many_entity` se llama siempre
`{belongs_to_name}Id` (p. ej. `accountId`), la misma convención por
nombre que `SymfonyFormulaEvaluator::resolveRelated()` ya usa para
resolver `belongsTo`/`linkParent` en un campo calculado (docs/19 §4) — así
que `related('account')` funciona igual para una relación creada acá que
para una de las 6 `*Definition` hardcodeadas, sin tocar el evaluador.

`fk_column` es la columna física, explícita en el formulario en vez de
derivada de `belongs_to_name` — `TableNaming` (`Access/Meta/TableNaming.php`)
solo convierte el prefijo `xplaya_` de nombres de TABLA, no hace
camelCase↔snake_case de columnas, así que sería inventar una conversión
nueva solo para este caso. Mismo criterio que ya usa el formulario de
"Agregar campo" (docs/17), que pide "Nombre lógico" y "Columna física" por
separado.

`UNIQUE KEY (many_entity, one_entity)` es una protección de base de
datos contra el doble-submit del mismo par exacto — la regla real de "una
relación por par, en cualquier dirección" (§0.3) la aplica
`RelationGatewayInterface::existsBetween()`, que chequea las dos
direcciones antes de insertar.

## 3. `SchemaSynchronizer::createRelation()`

```php
public function createRelation(
    string $manyEntity,
    string $oneEntity,
    string $belongsToRelationName,
    string $hasManyRelationName,
    string $fkColumnName,
): void
```

Antes de escribir nada, en este orden:

1. `$manyEntity !== $oneEntity` — sin self-relations (§0.3).
2. Las dos entidades existen (`EntityMetaProviderInterface::has()`) —
   cualquiera de código o de base de datos, gestionable o no.
3. Los dos nombres de relación no están vacíos.
4. `RelationGatewayInterface::existsBetween()` — nada previo entre este
   par, en ninguna dirección (§0.3).
5. Ninguno de los dos nombres de relación choca con un campo o relación
   ya existente en su entidad (`EntityMeta::relation()`/`fieldByLogicalName()`).

Recién ahí:

6. **`provisionField()`** — el mismo cuerpo "DDL primero, metadata
   después" que ya usaba `addField()` (docs/10 §2, extraído a un método
   privado compartido en esta ronda), llamado directo con
   `FieldType::Id` para la columna `{belongsToRelationName}Id` en
   `many_entity`. `addField()` en su forma pública rechaza
   `FieldType::Id` (`UNSUPPORTED_FIELD_TYPES`) porque ese tipo está
   reservado para la clave primaria sintetizada — el rechazo es correcto
   para un administrador eligiendo el tipo de un campo cualquiera, no
   para la columna FK que esta clase genera internamente. La columna
   queda siempre anulable (una fila existente no tiene por qué apuntar a
   nada todavía).
7. `RelationGatewayInterface::insert()` — la fila de
   `xplaya_relation_definition`, solo después de que el `ALTER TABLE`
   de (6) ya haya corrido y verificado contra `information_schema` — el
   mismo invariante "DDL antes que metadata" de docs/10 §2, ahora
   aplicado también acá.

**Bug real encontrado al probar (ya corregido)**: `SchemaGateway::sqlTypeFor()`
tiraba `LogicException` para `FieldType::Id` — un rechazo que tenía sentido
antes de esta ronda (nada llamaba nunca a `addColumn()` con ese tipo,
`addField()` ya lo excluye en su gate público) pero que dejó de ser
correcto en cuanto `createRelation()` empezó a necesitarlo de verdad.
`FieldType::Id` no es solo "la clave primaria sintetizada" en este
esquema — ya se usaba para columnas FK escritas a mano (`ContactDefinition.accountId`,
`TaskDefinition.parentId`/`assignedUserId`), todas `VARCHAR(24)`, el mismo
formato que `IdGeneratorInterface` genera. `sqlTypeFor()` ahora mapea
`FieldType::Id => 'VARCHAR(24)'` explícitamente — `FieldType::Enum` sigue
siendo el único tipo sin mapeo (sin catálogo de valores todavía).

## 4. `CompositeEntityMetaProvider` sirve las dos mitades

`CompositeEntityMetaProvider::all()` ahora hace, además de mezclar campos
extra (docs/18) y fórmulas (docs/19), un tercer paso: por cada fila de
`xplaya_relation_definition`, arma DOS `RelationDefinition` y las agrega
al `EntityMeta` correspondiente —

- En `many_entity`: `RelationDefinition($belongsToName, RelationType::BelongsTo, $oneEntity)`.
- En `one_entity`: `RelationDefinition($hasManyName, RelationType::HasMany, $manyEntity)`.

Exactamente el mismo shape que ya usan las 12 relaciones hardcodeadas de
las 6 `*Definition` de `EntityRegistry` — el motor (`ScopeResolver`,
`FieldSecurity`, `DataAccess`) no distingue una relación de código de una
declarada acá, ni falta que le haga: las dos terminan siendo el mismo
`RelationDefinition`.

## 5. Lo que falta (fuera de esta ronda, a propósito)

- **Picker/panel de registros relacionados en el CRUD** (docs/14): hoy
  se puede crear la relación y el campo FK aparece en el formulario de
  alta/edición como un `<input type="text">` plano (`EntityFormFields`
  no tiene un widget de relación) — llenarlo a mano con el id real
  funciona, pero no hay buscador ni panel de "Contactos de esta cuenta".
  Es la profundidad de UI que Cristian pidió dejar para después (§0.2).
- ~~**Muchos a Muchos y Uno a Uno**: EspoCRM los ofrece, el motor
  (`RelationType`) no tiene ni una tabla de junction genérica para
  relaciones administradas ni un caso `OneToOne` — quedaría para un
  capítulo aparte si hace falta.~~ Los dos se resolvieron, cada uno en su
  propio capítulo: Muchos a Muchos en docs/47 (B004, con la self-relation
  específica de esa forma detectada después y documentada en docs/74 -
  B005), Uno a Uno en docs/75 (B005).
- ~~**Self-relations y relaciones múltiples entre el mismo par** (p. ej.
  "Task.parentTaskId" o dos FKs distintas entre las mismas dos
  entidades): explícitamente rechazadas por `createRelation()` en esta
  ronda (§0.3) — el caso simple primero.~~ Resuelto en docs/74 (B005):
  las dos restricciones se sacaron juntas de `createRelation()`/
  `createManyToManyRelation()`.
- **Editar o borrar una relación ya creada**: no existe todavía, mismo
  estado que "editar/borrar una entidad o campo" en el Entity Manager
  general (ver el "Falta" de CLAUDE.md).
- **`DataAccess::relate()` con esta forma de `HasMany`**: `relate()`
  (usado hoy solo por 4 tests de integración, nunca por una ruta real)
  no maneja `HasMany` con `viaTable = null` — lanza el mismo error
  genérico que ya lanza para `BelongsTo`/`LinkParent`. No hace falta
  arreglarlo para esta ronda porque nada llama a `relate()` sobre una
  relación creada acá (§0.2, no hay picker todavía) — pero es lo primero
  que va a hacer falta tocar el día que se construya el picker/panel.

## 6. Paso manual pendiente

Ejecutar el `CREATE TABLE xplaya_relation_definition` de §2 sobre la base
existente — no hay migración automática, mismo mecanismo manual que ya
pidieron `xplaya_entity_formula` (docs/19) y `xplaya_data_privacy_log`
(docs/08).

## 7. Verificación

1. Crear una relación Muchos a Uno desde una entidad existente (p. ej.
   `Contact` "tiene una" `Account`, si no la tuviera ya de código) o
   entre dos entidades nuevas creadas por el Entity Manager (docs/17).
2. Confirmar que el campo `{belongsToName}Id` aparece en
   `/admin/schema/entities/{manyEntity}` como un campo normal (tipo `id`,
   anulable).
3. Confirmar que la sección "Relaciones" aparece en el detalle de las
   DOS entidades (`many_entity` con `belongsTo`, `one_entity` con
   `hasMany`), con el link a la entidad relacionada.
4. Desde un script de fórmula (docs/19) en la entidad `many_entity`,
   probar `related('{belongsToName}', 'algúnCampoDe{oneEntity}')` (o el
   nombre de función real que exponga `related()`) y confirmar que lee
   a través de la relación recién creada sin cambiar nada del evaluador.
5. Intentar crear una segunda relación entre el mismo par de entidades
   (en cualquier dirección) y confirmar el mensaje de error de
   `existsBetween()`. Intentar una self-relation y confirmar el rechazo
   inmediato, antes de tocar la base.
