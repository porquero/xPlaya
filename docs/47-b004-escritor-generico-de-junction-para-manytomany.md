# 47 — B004: escritor genérico de junction para ManyToMany

## Pedido

"Continúa con B004" — de `ESTADO.md`: `Relaciones | Escritor de junction
genérico para ManyToMany | docs/21 §5`.

## Qué faltaba exactamente

El lado de LECTURA de una relación `ManyToMany` ya funcionaba de punta a
punta desde antes de esta ronda: `RelationType::ManyToMany` existe,
`DataAccess::relate()` -> `relateViaJunction()` sabe leer cualquier tabla
puente (genérica `entity_team` o dedicada, como `user_team`/`user_role`), y
las seis relaciones hardcodeadas (`Task.teams`, `User.roles`/`teams`,
`Team.users`, `Role.users`) ya la ejercitan en producción. Lo que faltaba
era todo lo demás:

- **Declaración.** No existía ninguna forma de que un administrador creara
  una relación `ManyToMany` NUEVA desde el Entity Manager — `docs/21 §5/§6`
  la dejaba explícitamente fuera ("no existe un escritor de junction
  genérico... sería un capítulo aparte").
- **Escritura.** `EntityRelationAttachController`/`EntityRelationDetachController`
  rechazaban de plano cualquier relación con `viaTable !== null` — el botón
  "Seleccionar registros relacionados"/"Quitar" nunca llegaba a ejercitar
  una tabla puente, ni genérica ni dedicada.

## Decisiones aprobadas antes de tocar código

Tres preguntas, las tres con la opción recomendada:

1. **Alcance de la declaración**: crear también la tabla puente (self-service
   completo, sin SQL manual) en vez de exigir que ya exista una tabla armada
   de antes.
2. **Permiso para attach/detach**: `Action::Edit` sobre el registro ORIGEN +
   `Action::Read` sobre el DESTINO — nunca `Edit` sobre el destino, porque
   ningún campo del destino se modifica (a diferencia del caso `HasMany` sin
   junction, donde "attach" es literalmente editar la columna FK del
   destino).
3. **Qué hacer con la relación actual de Account/Contact**: nada — se deja
   exactamente como quedó tras la conversión a entidades de usuario
   (`docs/46`), y este ítem se prueba contra un par de entidades nuevo.

## Por qué esta arquitectura

**Un escritor de junction realmente genérico, no uno atado a Account/Contact.**
Se probó contra `Articulo`/`Etiqueta` — un par creado desde cero solo para
los tests, nunca contra Account/Contact — precisamente para demostrar que el
mecanismo no asume nada sobre las dos entidades salvo su nombre.

**Las dos columnas de la tabla puente nunca son elegidas por el
administrador.** A diferencia de `fk_column` en `createRelation()` (un
`BelongsTo`/`HasMany` sí deja elegir el nombre de columna), las dos columnas
de una tabla puente `ManyToMany` nueva siguen siempre la misma convención
que ya usaba el único lugar que las necesitaba hasta ahora
(`DataAccess::relate()` -> `relateViaJunction()`'s `junctionColumnFor()`
privado): el nombre de la entidad en `snake_case` + `_id`. Se extrajo esa
función a `Access\Meta\JunctionNaming::columnFor()` — compartida ahora entre
el lado que LEE (`DataAccess`) y el lado que ESCRIBE/DECLARA
(`Admin\SchemaSynchronizer::createManyToManyRelation()`) — para que las dos
mitades del motor nunca puedan derivar un nombre de columna distinto para la
misma entidad. Antes de esta ronda esa función era privada y solo la
ejercitaba el lado de lectura sobre las seis relaciones hardcodeadas; ahora
la ejercita también una tabla recién creada.

**`RelationDefinition::$isManaged`, la pieza que evita una segunda ruta de
escritura sobre `entity_team`/`user_team`/`user_role`.** Generalizar el
escritor de junction a "cualquier relación `ManyToMany` con tabla dedicada"
habría alcanzado, sin querer, a `User.roles`/`User.teams`/`Team.users`/
`Role.users` — que YA tienen su propio mecanismo de escritura
(`HumanUserGatewayInterface::replaceUserTeams()`) y su propia pantalla
(`entity/_user_extra_fields.html.twig`, dentro del alta/edición de
`User`). Dejar que el panel "registros relacionados" y
`DataAccess::attachManyToMany()`/`detachManyToMany()` también escribieran
ahí habría creado dos caminos distintos escribiendo la misma tabla, con
reglas de validación potencialmente distintas — una fuente de bugs
silenciosos, no una mejora. Por eso `RelationDefinition` gana una propiedad
nueva, `bool $isManaged = false` (default `false`, así que ninguno de los ~10
call sites existentes de su constructor — las seis relaciones hardcodeadas,
más `EntityDefinition::toMeta()` — tuvo que cambiar): `true` únicamente para
una relación que viene de una fila en `xplaya_relation_definition`
(`CompositeEntityMetaProvider::all()`), sea `ManyToOne` (lo que
`createRelation()` ya producía) o `ManyToMany` (`createManyToManyRelation()`,
esta ronda). `DataAccess::resolveManyToManyRelation()` — la única puerta que
comparten `attachManyToMany()`/`detachManyToMany()` — exige `$isManaged`
además de `type === ManyToMany` y `viaTable !== null`; los dos controladores
HTTP y `EntityDetailPageController::relatedSections()` repiten el mismo
chequeo antes de ofrecer el botón. El resultado: `Task.teams`/`User.roles`/
etc. siguen leyéndose exactamente igual que siempre (`relate()` no cambió),
pero nunca ganan un botón "Seleccionar registros relacionados" ni se vuelven
alcanzables por el endpoint de attach/detach — ni por accidente, ni por una
petición armada a mano.

**DDL primero, metadata después — mismo orden que todo el resto de
`SchemaSynchronizer`.** `createManyToManyRelation()` corre el `CREATE TABLE`
de la tabla puente y lo verifica contra `information_schema`
(`verifyJunctionTable()`, mismo patrón que `verifySystemColumns()`/
`verifyColumn()`) ANTES de escribir la fila en `xplaya_relation_definition`
— un `CREATE TABLE` que falla nunca deja una fila huérfana apuntando a una
tabla que no llegó a existir.

**Forma fija de la tabla puente, sin la columna `role` de `account_contact`.**
`SchemaGatewayInterface::createJunctionTable()` reproduce la forma de la
tabla histórica `account_contact` (`database/schema.sql` §6: id `BIGINT`
autoincremental, dos columnas `VARCHAR(24)`, `deleted`, unique key sobre el
par, índice por lado) — pero deliberadamente SIN una columna descriptiva
como `role`, que era específica de esa relación puntual (Account↔Contact),
nunca parte del mecanismo genérico.

**`xplaya_relation_definition` gana dos columnas, reusa las que ya tenía
para el otro sentido.** `relation_type` (`'ManyToOne'` por defecto — toda
fila existente sigue significando exactamente lo mismo que antes — o
`'ManyToMany'`) y `via_table` (la tabla puente, `NULL` para `'ManyToOne'`).
`fk_column` pasa a ser `NULL`able (una fila `'ManyToMany'` no tiene columna
FK). Para una fila `'ManyToMany'`, `belongs_to_name`/`has_many_name` y
`many_entity`/`one_entity` se reusan con un significado ligeramente distinto:
ya no "el lado con la FK" vs. "el lado referenciado" (no existe tal
distinción en un Muchos a Muchos), sino simplemente "las dos entidades del
par" y "el nombre de la relación en cada una" — `insertManyToMany()` es
explícito sobre esto en su propio docblock. Se evitó así una tabla nueva o
una segunda columna de nombre por lado, reusando exactamente las cuatro
columnas que ya existían.

## Qué se hizo

- **`Access/Meta/JunctionNaming.php`** (nuevo): `columnFor(string $entityName): string`,
  extraído del antiguo método privado `DataAccess::junctionColumnFor()`.
- **`Access/Meta/RelationDefinition.php`**: nueva propiedad
  `bool $isManaged = false` (último parámetro, con default — ningún call
  site existente cambió).
- **`Access/Contract/RelationGatewayInterface.php`** /
  **`Infrastructure/Persistence/RelationGateway.php`**: `findAll()` ahora
  también trae `relationType`/`viaTable`; `insert()` explícito
  (`relation_type = 'ManyToOne'`, `via_table = NULL`); `insertManyToMany()`
  nuevo.
- **`Schema/CompositeEntityMetaProvider.php`**: el loop que fusiona
  `xplaya_relation_definition` en `EntityMeta::$relations` distingue
  `relationType` — una fila `'ManyToMany'` produce dos `RelationDefinition`
  de tipo `ManyToMany` (una por lado, `viaTable` convertido a físico vía
  `TableNaming`), con `isManaged: true` en los dos casos (también en las
  filas `'ManyToOne'` existentes, más preciso que antes aunque sin efecto
  funcional nuevo ahí).
- **`Access/Contract/SchemaGatewayInterface.php`** /
  **`Infrastructure/Persistence/SchemaGateway.php`**: `createJunctionTable()`
  nuevo (DDL fijo, ver arriba).
- **`Admin/SchemaSynchronizer.php`**: `createManyToManyRelation()` nuevo
  (self-relation, ambas entidades existen, `existsBetween()`, colisión de
  nombre en cualquiera de los dos lados, `via_table` no puede ser
  `'entity_team'` — la tabla genérica reservada de la relación `teams` —,
  DDL + verificación, `insertManyToMany()`, invalidar caché) +
  `verifyJunctionTable()` privado.
- **`Access/DataAccess.php`**: `attachManyToMany()`/`detachManyToMany()`
  nuevos (permiso Editar-origen/Leer-destino, idempotentes vía
  `linkViaJunction()`), `resolveManyToManyRelation()`/
  `requireEditAccessToRow()` privados; `junctionColumnFor()` ahora delega en
  `JunctionNaming::columnFor()`.
- **`Access/Contract/DataAccessInterface.php`**: las dos firmas nuevas.
- **`Access/Contract/EntityGatewayInterface.php`** /
  **`Infrastructure/Persistence/DbalEntityGateway.php`**:
  `linkViaJunction()`/`unlinkViaJunction()` nuevos — mismo patrón
  tombstone-safe (`UPDATE` si la fila ya existe, aunque esté borrada
  lógicamente; `INSERT` si no) que `replaceTeams()` ya usaba, adaptado a un
  solo par en vez de reemplazar el conjunto entero.
- **`Http/Controller/EntityRelationAttachController.php`** /
  **`EntityRelationDetachController.php`**: ya no rechazan de plano
  `viaTable !== null` — distinguen `HasMany` sin junction (camino de
  siempre, sin cambios) de `ManyToMany` con `$isManaged` (camino nuevo,
  `attachManyToMany()`/`detachManyToMany()`).
- **`Http/Controller/EntityDetailPageController.php`**:
  `relatedSections()` incluye también una relación `ManyToMany` `$isManaged`
  — el mismo panel Twig genérico (`entity/detail.html.twig`, sin cambios
  ahí: ya era agnóstico de qué relación renderiza) sirve sin tocarlo.
- **`Http/Controller/SchemaAddRelationPageController.php`** /
  **`relation_new.html.twig`** / **`app.js`**: tercera opción "Muchos a
  muchos" en el formulario de "Nueva relación" — pide el nombre de la
  relación en cada lado y el nombre de la tabla puente nueva (nunca las
  columnas, derivadas solas); el diagrama en vivo y el resumen en lenguaje
  llano se adaptan al nuevo modo.
- **`database/schema.sql`**: `xplaya_relation_definition` gana
  `relation_type`/`via_table`, `fk_column` pasa a `NULL`able — **requiere un
  `ALTER TABLE` manual contra tu base real**, ver más abajo.
- **Tests** (`backend/tests/Integration/SchemaSynchronizerTest.php`, nueva
  sección "B004"): declarar la relación (tabla verificada contra
  `information_schema`, los dos `RelationDefinition` con `isManaged: true`),
  self-relation rechazada, segunda relación entre el mismo par rechazada,
  nombre reservado `entity_team` rechazado, colisión de nombre rechazada,
  attach/detach ida y vuelta (incluida la lectura desde el otro lado),
  attach idempotente, re-attach después de un detach reusa la fila
  tombstoneada (nunca inserta una segunda), el permiso Editar-origen exigido,
  el permiso Leer-destino alcanza (Editar-destino NO hace falta), y una
  relación `ManyToMany` hardcodeada (`Task.teams`) queda fuera de alcance
  pase lo que pase con el permiso del actor.

## `ALTER TABLE` manual pendiente contra tu base real

`database/schema.sql` ya quedó al día para una instalación nueva, pero tu
base existente necesita este `ALTER TABLE` antes de poder declarar una
relación Muchos a Muchos nueva (no hace falta para nada de lo que ya
funcionaba — `Account`/`Contact`, `Task.teams`, etc. siguen igual sin
tocarlo):

```sql
ALTER TABLE xplaya_relation_definition
    MODIFY COLUMN fk_column VARCHAR(64) NULL,
    ADD COLUMN relation_type VARCHAR(20) NOT NULL DEFAULT 'ManyToOne' AFTER fk_column,
    ADD COLUMN via_table VARCHAR(64) NULL AFTER relation_type;
```

## Qué queda fuera, a propósito

- **Declarar una relación `ManyToMany` sobre una tabla puente YA
  EXISTENTE** (por ejemplo, reactivar `account_contact` para Account/Contact)
  — Q1 acotó el alcance a "crear la tabla puente también", siempre nueva.
  Reusar una tabla existente exigiría validar su forma física contra lo que
  el motor espera, fuera de este ítem.
- **`User.roles`/`User.teams`/`Team.users`/`Role.users` no ganan panel de
  "registros relacionados" ni botón de attach/detach** — a propósito, ver
  "Por qué esta arquitectura" arriba (`RelationDefinition::$isManaged`). Ya
  tienen su propia pantalla dentro del alta/edición de `User`.

  **Corrección (reportado en vivo por Cristian, probando el CRUD de
  `Role`):** esta última frase era cierta solo para `teams` — `User.roles`
  quedó DECLARADO como no-administrado (correcto, evita la segunda ruta de
  escritura) pero nunca ganó el mecanismo dedicado que este párrafo daba
  por hecho; `HumanUserGatewayInterface` tenía `replaceUserTeams()` pero
  ningún `replaceUserRoles()`, así que asignar un rol a un usuario no tenía
  NINGÚN camino salvo SQL directo. Se agregó `replaceUserRoles()` (mismo
  gateway, mismo shape que `replaceUserTeams()`) y una sección "Roles" en
  `entity/_user_extra_fields.html.twig`, mismo picker multi-chip que
  "Equipos" - ver la entrada correspondiente en `ESTADO.md`.
- **El picker "Solo disponibles"/exclusión de ya-relacionados
  (`searchLabel()` con `excludeRelatedToType`/`onlyUnassignedTo`) no filtra
  nada para una relación `ManyToMany`** — esos dos mecanismos dependen de
  una columna FK en el destino (`fkColumnFor()`), que un Muchos a Muchos no
  tiene. Degrada con gracia a una búsqueda sin filtrar (mismo
  comportamiento ya documentado para una relación inexistente), nunca
  rompe la página; un target ya relacionado puede reaparecer en el picker,
  pero volver a seleccionarlo es un no-op (`attachManyToMany()` es
  idempotente).

## Qué falta para probarlo

`php -l` en los archivos PHP tocados, barrido de `docs/NN` fuera de `.md`,
chequeo de sintaxis de `app.js` y balance de tags de `relation_new.html.twig`
— corridos y limpios. Tests nuevos en `SchemaSynchronizerTest` como se
detalla arriba. No se corrió `phpunit` real (sin `vendor/` instalado en este
entorno) — antes de dar el ítem por probado hace falta, contra una base real
con el `ALTER TABLE` de arriba aplicado:

- Crear dos entidades nuevas desde `/admin/schema`, ir a "Nueva relación" en
  una de las dos, elegir "Muchos a muchos", completar los tres campos y
  confirmar que la tabla puente se crea.
- Abrir el detalle de un registro de esa entidad y confirmar que aparece el
  panel "registros relacionados" con "Seleccionar registros relacionados"/
  "Quitar", y que funcionan en los dos sentidos.
- Confirmar que `Task`/`User`/`Team`/`Role` NO ganan ningún panel nuevo por
  este cambio.
- Confirmar que un rol sin permiso de Editar sobre el origen no puede
  relacionar, aunque tenga Leer sobre las dos entidades.
