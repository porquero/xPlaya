---
title: SchemaSynchronizer — de la definición guardada a la tabla física
fecha: 2026-09-01
estado: diseño; sin implementar
---

# 1. La pieza que falta

Entre "el administrador guarda una definición" y "la tabla existe con esa forma" hay un componente que hoy no existe. `EntityMeta` describe lo que el sistema *cree*; `information_schema` dice lo que la base de datos *tiene*. `SchemaSynchronizer` es lo único autorizado a acercar lo segundo a lo primero.

Es el equivalente explícito del "Rebuild" de EspoCRM, con una diferencia deliberada: en Espo el rebuild es un botón que hace todo de una vez y uno espera. Acá la operación se **clasifica por costo antes de tocar nada**, y esa clasificación decide si se ejecuta en el mismo request o se encola.

Tres responsabilidades, en este orden:

1. **Diffear** el estado deseado (`entity_definition` / `field_definition`) contra `information_schema`.
2. **Clasificar y ejecutar** cada operación según su costo real.
3. **Verificar** el resultado contra `information_schema` antes de marcar la definición como `physically_applied`.

El tercer punto no es ceremonia. Un `ALTER TABLE` puede fallar por timeout de lock, por espacio, o aplicarse a medias en un multi-statement; sin releer el estado real, el sistema quedaría creyendo que un campo existe cuando no, y el primer `INSERT` lo descubriría en producción.

# 2. La clasificación de costo, verificada

Corrí cada operación contra MariaDB 10.11.14 real antes de escribir esta tabla, porque de esto depende qué se ejecuta en línea y qué se encola:

| Operación | `ALGORITHM=INSTANT` | Destino |
|---|---|---|
| `ADD COLUMN` (nullable) | acepta | en línea |
| `ADD COLUMN NOT NULL` sin default | **acepta** | en línea, con reparo — ver abajo |
| `ADD COLUMN NOT NULL DEFAULT ...` | acepta | en línea |
| `DROP COLUMN` | acepta | en línea |
| `MODIFY COLUMN` (cambio de tipo) | rechaza: *"Cannot change column type"* | cola |
| `ADD INDEX` | rechaza: *"ADD INDEX"* — sí acepta `INPLACE` | cola |
| Cualquiera sobre `ROW_FORMAT=COMPRESSED` | rechaza | cola |
| `CREATE TABLE` | n/a | en línea (tabla vacía, ver §4) |

## Una corrección a la premisa

Planteaste que `ADD COLUMN` instantáneo **requiere default si la columna es NOT NULL**. En MariaDB 10.11 no es así: la probé con y sin `sql_mode` estricto y pasa igual, y las filas existentes quedan con el default implícito del tipo — cadena vacía para `VARCHAR`, cero para numéricos.

Pero la regla es correcta como **regla de producto**, no como restricción del motor, y por una razón más fuerte que la que le atribuías: MariaDB no te detiene, te **inventa datos en silencio**. Agregar un campo obligatorio a una tabla con diez mil cuentas escribe cadena vacía en las diez mil, y nadie se entera hasta que alguien filtre por ese campo. Así que la restricción se queda —`SchemaSynchronizer` exige un default explícito para un campo `NOT NULL` sobre tabla no vacía— pero la impone él, no la base de datos, y por eso hay que codificarla y probarla en vez de confiar en que el motor falle.

## Dos consecuencias que no estaban en el brief

**La clasificación se consulta, no se hardcodea.** `schema.sql` declara compatibilidad con MySQL 8 además de MariaDB 10.6+, y ahí las capacidades divergen: `DROP COLUMN` instantáneo llegó a MySQL recién en 8.0.29. Una tabla de costos fija en el código clasificaría como "en línea" algo que en un despliegue concreto reconstruye la tabla entera y bloquea. El clasificador tiene que leer la versión real del servidor al arrancar y degradar a cola lo que esa versión no soporte instantáneamente. Con despliegue una-instancia-por-cliente esto no es hipotético: no todas van a correr el mismo motor.

**Las operaciones instantáneas dejan deuda física.** La documentación de MariaDB lo dice: un `ADD`/`DROP COLUMN` instantáneo deja la tabla en un formato de almacenamiento no canónico, y acumularlos degrada hasta que una reconstrucción los normaliza. O sea que la baratura es real pero prestada. `SchemaSynchronizer` debería llevar la cuenta de operaciones instantáneas por tabla y, pasado un umbral, encolar una reconstrucción — un trabajo más de la cola, visible y auditado, en vez de una sorpresa de rendimiento seis meses después.

# 3. Ejecución: en línea contra cola

**En línea** (mismo flujo del request): `lock_wait_timeout` corto y reintento acotado. Corto a propósito — si la tabla está tomada, es mejor devolverle al administrador "no se pudo, reintenta" en dos segundos que dejar su request colgado bloqueando a todos los que escriben esa tabla. El reintento cubre el caso normal, que es una transacción larga terminando.

**Cola** (Symfony Messenger), con estados `pending → running → applied | failed` y auditoría de quién lo pidió, cuándo, con qué SQL y con qué resultado. Va a la cola todo lo que reconstruya o bloquee: cambios de tipo, índices, `ROW_FORMAT=COMPRESSED`, y lo que la versión del servidor no acepte instantáneamente.

Que el estado sea explícito importa más de lo que parece: es lo que permite que la interfaz muestre "el campo existe, el índice se está construyendo" en vez de mentir con un spinner o, peor, dar por aplicado algo que todavía no lo está.

# 4. Flujos de referencia

## Crear entidad

Provisiona la tabla **vacía, solo con las columnas de sistema** (`id`, `created_at`, `modified_at`, `deleted`, y las de auditoría/asignación si la entidad las declara). Es la operación de menor riesgo posible: `CREATE TABLE` sobre una tabla que no existe no bloquea nada ni toca datos.

La definición queda con `is_ready = false` hasta que la verificación contra `information_schema` confirme la tabla. Hasta entonces la entidad no se ofrece en ninguna parte. La razón de tener el flag y no asumir el éxito: si el `CREATE TABLE` falló a la mitad de un lote, la fila de definición ya está escrita, y sin `is_ready` el sistema arrancaría creyendo tener una entidad cuya tabla no existe — y el error aparecería como un fallo de consulta incomprensible en la primera lectura.

## Agregar campo

Se clasifica **antes de tocar nada**. Si es `ADD COLUMN` instantáneo, se aplica en el request y el campo queda usable al terminar. Si no, se encola y el campo queda `pending`.

**"Hacer buscable" es un trabajo aparte.** El índice no bloquea el uso básico del campo: se puede leer y escribir mientras se construye. Separarlo evita el peor resultado posible, que es que agregar un campo a una tabla grande deje la interfaz esperando minutos por un índice que casi nadie necesita de inmediato.

## Cambiar el tipo de un campo

No existe como operación atómica: el tipo es inmutable (docs/04 §2). Lo que existe es *expand and contract* — campo nuevo, backfill, repunte de referencias, y el viejo a `Deprecated` (docs/04 §3). Cada paso es una operación clasificada de las de arriba, y la contracción la confirma el administrador.

# 5. `entity_definition` y `field_definition` son entidades del sistema

No hay un "modo DBA" aparte del control de acceso normal. Quién puede crear o modificar entidades y campos se gobierna con el mismo `role_permission` que ya rige Account, Contact y Task: un rol "Schema Admin" es una fila de permiso más, no un mecanismo nuevo.

Esto responde también por qué son tablas y no archivos JSON en disco, que es lo que hace Espo:

- **Reutilizan el motor de permisos** en vez de necesitar uno propio. Un archivo en disco no tiene alcance `own/team/all`, ni permisos de campo, ni auditoría de quién lo cambió.
- **Son consultables en runtime** sin reflection ni autoload. Responder "¿qué entidades existen?" es un `SELECT`, no recorrer un directorio y cargar clases.
- **Viven en la misma transacción que el resto del sistema.** Esto es lo decisivo: un JSON en disco no se puede coordinar atómicamente con la base de datos. Si el `ALTER TABLE` falla, el archivo ya se escribió y queda mintiendo; si el archivo falla, la tabla ya cambió. Con la definición en una tabla, el registro de la definición y el trabajo encolado que la aplica se escriben en la misma transacción, y el estado nunca se parte en dos.

Hay un matiz que conviene tener presente y que ninguna transacción resuelve: el DDL en MySQL/MariaDB es **auto-commit**, así que el `ALTER TABLE` en sí no participa de la transacción. Lo que sí es transaccional es el registro de la intención y su estado — por eso la verificación del §1 es obligatoria y no opcional: es lo único que cierra la brecha entre "escribí que quería esto" y "esto pasó".

## Un detalle de arranque que conviene resolver temprano

Si `entity_definition` es una entidad del sistema gobernada por `role_permission`, y `role_permission` a su vez referencia entidades del catálogo, hay un ciclo en el arranque: para saber quién puede editar entidades hay que leer entidades. Se resuelve como se resuelve siempre — las entidades del sistema (`User`, `Team`, `Role`, `EntityDefinition`, `FieldDefinition`) siguen viniendo de definiciones en código, y solo las entidades de negocio pueden venir de la tabla. El registro de la Fase 2 lee de ambos orígenes, que es exactamente lo que `EntityMetaProviderInterface` permite sin que el motor se entere (docs/04 §1).

# 6. Lo que este documento no resuelve

- **Concurrencia entre instancias.** Con despliegue por cliente cada instancia tiene su base, así que el problema es acotado, pero dos administradores de la misma instancia sincronizando a la vez necesitan un lock a nivel de aplicación. No está diseñado.
- **Rollback.** Un `ALTER TABLE` fallido no se deshace solo. La postura razonable es que el estado `failed` sea terminal y requiera intervención explícita, no un rollback automático que podría empeorar las cosas — pero hay que decidirlo.
- **Backfill de tablas grandes.** El job existe en el flujo de cambio de tipo, pero copiar millones de filas necesita lotes, control de presión y reanudación. Es un diseño propio.


# 7. Primera fase de implementación: solo el camino instantáneo

> **Actualización (docs/17):** las dos operaciones de esta fase ya tienen pantalla web (`/admin/schema/entities`, gateada por `User.isAdmin`), además del comando de consola — ambos caminos llaman al mismo `SchemaSynchronizer`. El resto de esta sección describe el alcance como se decidió originalmente, antes de que esa UI existiera.

Lo que sigue es el alcance acordado para la primera implementación real de este documento — no un diseño nuevo, un recorte del que ya está arriba.

## Qué entra y qué no

Entran dos operaciones, las dos ya descritas en §4: **crear entidad** (tabla vacía, solo columnas de sistema, gateada por `is_ready`) y **agregar campo** cuando la clasificación de §2 lo marca instantáneo — `ADD COLUMN` nullable, o `NOT NULL` con default explícito. Nada más se ejecuta; si una operación no clasifica como instantánea, `SchemaSynchronizer` la rechaza en vez de degradarla a ningún tipo de cola.

Queda fuera, explícitamente, todo lo que necesita la máquina que el resto del documento describe: degradar por versión real del servidor (§2), llevar la cuenta de deuda física y reconstruir (§2), la cola de Messenger y sus estados `pending/running/applied/failed` (§3), "hacer buscable" como trabajo aparte (§4), cambio de tipo con *expand and contract* (§4), y concurrencia o rollback (§6). Mismo criterio que ya se aplicó en la auth humana (docs/12 §5): no se construye la máquina completa antes de que algo la necesite de verdad. Cuando el primer caso real pida cola o cambio de tipo, se retoma desde acá — el diseño de arriba sigue siendo el destino, no cambia por este recorte.

## Una simplificación que no estaba en el brief anterior

§5 describe `entity_definition`/`field_definition` como entidades del sistema gobernadas por `role_permission`, expuestas por la API genérica igual que Account o Task. Eso sigue siendo el diseño correcto — para cuando exista el Entity Manager. Hoy no existe: sin UI que edite entidades y sin nadie más llamando a esa API, gobernarlas por rol es una capa de permisos protegiendo una puerta que nadie más usa.

Así que en esta fase `SchemaSynchronizer` no se opera por la API genérica sino por comando de consola — el mismo patrón que `xplaya:api-credential:create` en docs/12 §6, elegido por la misma razón: sin UI, es la única puerta que hace falta. `entity_definition`/`field_definition` son tablas simples en esta fase, sin fila en `role_permission`, sin ruta en `/api/entities/`. §5 no se contradice, se aplaza — igual que docs/12 aplazó la autenticación humana con sesión.

## Tablas

```sql
CREATE TABLE xplaya_entity_definition (
    id                    VARCHAR(24)  NOT NULL,
    name                  VARCHAR(100) NOT NULL,  -- nombre lógico, el que usa EntityMeta::name()
    table_name            VARCHAR(64)  NOT NULL,  -- nombre lógico de tabla, sin prefijo (TableNaming lo aplica)
    supports_own_scope    TINYINT(1)   NOT NULL DEFAULT 0,
    supports_team_scope   TINYINT(1)   NOT NULL DEFAULT 0,
    is_ready              TINYINT(1)   NOT NULL DEFAULT 0,  -- ver §1/§4: no se ofrece hasta verificar contra information_schema
    created_at            DATETIME     NOT NULL,
    modified_at           DATETIME     NOT NULL,
    deleted               TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_entity_definition_name (name),
    UNIQUE KEY uq_entity_definition_table_name (table_name)
);

CREATE TABLE xplaya_field_definition (
    id                    VARCHAR(24)  NOT NULL,
    entity_definition_id  VARCHAR(24)  NOT NULL,
    logical_name          VARCHAR(100) NOT NULL,  -- FieldDefinition::$logicalName
    column_name           VARCHAR(64)  NOT NULL,  -- FieldDefinition::$column
    field_type            VARCHAR(20)  NOT NULL,  -- FieldType::value; nunca 'id' (siempre sintetizado, ver abajo)
    nullable              TINYINT(1)   NOT NULL DEFAULT 1,
    default_value         VARCHAR(255) NULL,      -- obligatorio cuando nullable=0 sobre tabla no vacía (§2 "Una corrección a la premisa")
    is_personal_data      TINYINT(1)   NOT NULL DEFAULT 0,  -- FieldDefinition::$isPersonalData, docs/08
    is_ready              TINYINT(1)   NOT NULL DEFAULT 0,
    created_at            DATETIME     NOT NULL,
    modified_at           DATETIME     NOT NULL,
    deleted               TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_field_definition_logical (entity_definition_id, logical_name),
    UNIQUE KEY uq_field_definition_column (entity_definition_id, column_name)
);
```

Deliberadamente sin columna `visibility`: todo campo creado por esta vía es `FieldVisibility::Standard` por construcción. `Deprecated` solo tiene sentido en el flujo de cambio de tipo (fuera de alcance); `System` e `Internal` solo aplican a entidades escritas a mano (`User.passwordHash`, las columnas de auditoría) y esas siguen viniendo de código, nunca de esta tabla — ver "Columnas de auditoría" abajo.

## Arquitectura de clases

La misma frontera que ya separó `PermissionGatewayInterface` de `PdoPermissionGateway` aplica acá, por la misma regla de deptrac: `Security` e `Infrastructure` no pueden depender entre sí, así que cualquier contrato que ambos lados necesiten vive en `Access/Contract`. `Schema` y el nuevo `Admin` quedan del lado que ya permite `deptrac.yaml` (`Schema: [Access]`, `Admin: [Access, Schema]`):

- **`Access/Contract/EntityDefinitionGatewayInterface`** — lectura únicamente: definiciones de entidad y campo con `is_ready = true`. Lo consume `Schema/DbEntityMetaProvider`.
- **`Access/Contract/SchemaGatewayInterface`** — escritura de las dos tablas, ejecución del DDL (`CREATE TABLE`, `ALTER TABLE ... ADD COLUMN`) y verificación contra `information_schema`. Lo consume `Admin/SchemaSynchronizer`.
- **`Infrastructure/Persistence/SchemaGateway`** — una sola clase implementa ambas interfaces, PDO plano, mismo estilo que `PdoPermissionGateway`: sin Doctrine DBAL para esto, consultas de forma fija.
- **`Schema/DbEntityMetaProvider`** — implementa `EntityMetaProviderInterface` leyendo `EntityDefinitionGatewayInterface`. No extiende `EntityDefinition` (su `toMeta()` es `final` y está pensado para la ergonomía de clases escritas a mano, docs/04 §1) — construye `EntityMeta`/`FieldDefinition`/`Layout` directamente por constructor, sintetizando las columnas de sistema igual que hace cada `*Definition` de código (ver `AccountDefinition` como referencia).
- **`Schema/CompositeEntityMetaProvider`** — implementa `EntityMetaProviderInterface` combinando `EntityRegistry` (código) y `DbEntityMetaProvider` (tabla), con la misma regla de nombre duplicado → `\LogicException` que ya tiene `EntityRegistry::all()`. Reemplaza el alias directo a `EntityRegistry` en `services.yaml` — el motor (`ScopeResolver`, `FieldSecurity`, `DataAccess`) no se entera del cambio, que es exactamente lo que la interfaz existe para permitir.
- **`Admin/SchemaSynchronizer`** — el punto de entrada, en la capa `Admin` reservada desde el `deptrac.yaml` original. Dos métodos únicamente: `createEntity(...)` y `addField(...)`. Nada de clasificación de costo con ramas para cola: si `addField` recibe una operación que no es instantánea, lanza — no hay a dónde encolarla todavía.
- **`Command/CreateEntityCommand`**, **`Command/AddFieldCommand`** — consola, mismo patrón que `CreateApiCredentialCommand`.

## Columnas de auditoría

Toda entidad creada por esta vía recibe `created_by_id`/`modified_by_id` sin condición — es lo que ya tiene cada entidad escrita a mano (`AccountDefinition` y las demás). `assigned_user_id` se agrega solo cuando `supports_own_scope` es verdadero, porque es la única de las tres cuyo propósito depende de esa bandera (docs/03: el alcance "own" se resuelve contra `assigned_user_id`). No se introduce ninguna bandera de configuración nueva para esto — las tres columnas siguen la misma regla implícita que ya rige en código, simplemente aplicada por `SchemaSynchronizer` en vez de por quien escribe la clase.

## El flujo, en esta fase

**Crear entidad**: `SchemaSynchronizer::createEntity()` inserta la fila en `xplaya_entity_definition` con `is_ready = false`, arma la lista de columnas de sistema (más `assigned_user_id` si aplica) y pide a `SchemaGateway` un `CREATE TABLE`. Verifica la tabla contra `information_schema.columns` y recién entonces marca `is_ready = true`. Si el `CREATE TABLE` falla, la fila de definición queda con `is_ready = false` — visible, no oculta — y no se ofrece por `DbEntityMetaProvider` hasta que alguien lo resuelva; no hay reintento automático en esta fase.

**Agregar campo**: `SchemaSynchronizer::addField()` clasifica primero (§2: nullable, o `NOT NULL` con default explícito — cualquier otra combinación se rechaza antes de tocar la base), inserta la fila en `xplaya_field_definition` con `is_ready = false`, ejecuta el `ALTER TABLE ... ADD COLUMN`, verifica la columna contra `information_schema.columns` (tipo y nulabilidad incluidos, no solo que el nombre exista) y marca `is_ready = true`.

Las dos operaciones son síncronas de punta a punta — sin separar "intención" de "ejecución" como haría la cola, porque en esta fase no hay cola. Es la misma razón por la que `is_ready` sigue existiendo aunque no haya nada asíncrono que lo justifique todavía: el `ALTER TABLE`/`CREATE TABLE` es DDL auto-commit (§5), así que puede fallar a la mitad sin que ninguna transacción lo cubra, con o sin cola.

## Lo que sigue sin resolver

Sin cambios respecto a §6, más lo que esta fase agrega deliberadamente a la lista: exponer `entity_definition`/`field_definition` por la API genérica y gobernarlas por `role_permission` (§5) queda pendiente de que exista el Entity Manager que las consuma.

# 8. Segunda fase de implementación: cambio de tipo de un campo (expand and contract)

Recorte deliberado sobre §4 "Cambiar el tipo de un campo": de todo lo que *expand and contract* podría cubrir, esta fase implementa solo el caso donde el campo nuevo es siempre nullable, sin recorte de referencias externas (no hay Entity Manager todavía que las genere) y con contracción manual — el administrador confirma, no hay barrido automático. Lo que sigue resuelve, para ese caso, los tres puntos que §6 dejaba abiertos, y lo hace con recursos reales de Symfony, no con un sistema de jobs, locking o máquina de estados propios: `symfony/messenger`, `symfony/lock` y `symfony/workflow`, todos nuevos en `packages/xplaya-core/composer.json`.

## Por qué tres componentes de Symfony y no uno

`Admin/SchemaSynchronizer` sigue sin importar ningún símbolo de Symfony (CLAUDE.md regla 13): ve únicamente sus propias interfaces en `Access/Contract/` — `SchemaJobDispatcherInterface`, `SchemaLockInterface` — igual que ya veía `SchemaGatewayInterface` en la fase anterior. Todo lo real vive en `Infrastructure/`:

- **Symfony Messenger** resuelve el "cola" de §3 para este flujo específico: `BackfillFieldBatchMessage` (un DTO con el id del job) y `BackfillFieldBatchHandler` (`#[AsMessageHandler]`), que procesa un lote y, si quedan filas, se reencola a sí mismo despachando el siguiente mensaje al mismo bus — no hay un job que sostenga una conexión abierta por todo el backfill. El transporte es el **síncrono por defecto** de Messenger: sin `framework.messenger.routing` declarado (`backend/config/packages/framework.yaml`), el bus invoca el handler en el mismo proceso, así que no hay worker que arrancar ni supervisar todavía. Pasar a una cola real más adelante es una línea de configuración, no un cambio de código — el handler ya solo conoce un lote a la vez.
- **Symfony Lock** resuelve el punto de concurrencia de §6, acotado a lo que dice esa sección: una sola instancia por cliente, así que el lock es de aplicación, no distribuido entre instancias. `Symfony\Component\Lock\Store\PdoStore` apunta a la misma conexión PDO del motor (`xplaya.pdo`, nunca una DSN nueva) y a su propia tabla, `xplaya_lock_keys` — nunca una tabla de negocio, así que `ConnectionIsolationPass` no tiene nada que decir sobre esto (la clase es de Symfony, no empieza con `Xplaya\` ni con un id `xplaya.`, ver el docblock de ese pass sobre la plomería propia de Doctrine). `Infrastructure/SymfonyLockAdapter` es el único punto donde `Symfony\Component\Lock` se importa; `SchemaSynchronizer::changeFieldType()` toma el lock (`xplaya_schema_sync`, TTL 300s) antes de validar nada y lo libera en un `finally`. Si el lock ya está tomado, `SchemaLockInterface::acquire()` devuelve `false` y `SchemaSynchronizer` lanza `\RuntimeException` — nunca deja avanzar dos cambios de esquema en paralelo.
- **Symfony Workflow** resuelve el rollback de §6 con la postura que ese párrafo ya adelantaba como razonable: `failed` es terminal. `Infrastructure/SchemaJobStateMachine` construye un `Symfony\Component\Workflow\StateMachine` programático (no vía `framework.yaml`, para no adivinar la forma exacta de esa configuración) con lugares `pending, running, applied, failed` y transiciones `start` (pending→running), `complete` (running→applied) y `fail` (pending|running→failed). No existe transición fuera de `failed`: un job fallido no se reintenta ni se deshace solo, la recuperación es que el administrador dispare un `changeFieldType()` nuevo. El *subject* es `Access/SchemaJob`, una clase sin una sola importación de Symfony, con `getStatus()`/`setStatus()` para que `MethodMarkingStore` la gobierne. `Infrastructure/Persistence/SchemaGateway` es el único llamador de `SchemaJobStateMachine` — ni `SchemaSynchronizer` ni el handler de Messenger ven una transición por nombre, solo métodos semánticos (`markSchemaJobRunning/Applied/Failed`).

## Tablas nuevas

```sql
ALTER TABLE xplaya_field_definition
    ADD COLUMN deprecated TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE xplaya_schema_job (
    id                       VARCHAR(24)  NOT NULL,
    entity_definition_id     VARCHAR(24)  NOT NULL,
    old_field_definition_id  VARCHAR(24)  NOT NULL,
    new_field_definition_id  VARCHAR(24)  NOT NULL,
    status                   VARCHAR(20)  NOT NULL DEFAULT 'pending',
    rows_total               INT          NULL,
    rows_processed           INT          NOT NULL DEFAULT 0,
    last_processed_id        VARCHAR(24)  NULL,
    error_message            TEXT         NULL,
    created_at               DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at              DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted                  TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id)
);

-- Forma exacta que Symfony\Component\Lock\Store\PdoStore espera (nombres
-- de columna por defecto; solo el nombre de tabla se fija en services.yaml).
CREATE TABLE xplaya_lock_keys (
    key_id         VARCHAR(64) NOT NULL,
    key_token      VARCHAR(44) NOT NULL,
    key_expiration INTEGER UNSIGNED NOT NULL,
    PRIMARY KEY (key_id)
);
```

`deprecated` es storage puro: la clasificación que ya existía en el motor (`FieldVisibility::Deprecated`, excluida de `RowMapper` y del `Layout` desde antes de que hubiera una fila que la produjera) simplemente empieza a recibir un valor real de `DbEntityMetaProvider::toMeta()` en vez de `Standard` siempre. Un campo deprecado sigue siendo una columna real y sigue en `EntityMeta::fields` — solo desaparece de `listFields`/`detailFields`.

## La matriz de conversión soportada

`Admin/SchemaSynchronizer::SUPPORTED_TYPE_TRANSITIONS` es una lista explícita, no "todo lo que `CAST()` acepte":

| De | A |
|---|---|
| `Int` | `Decimal`, `String`, `Text` |
| `Decimal` | `String`, `Text` |
| `Bool` | `Int` |
| `DateTime` | `String` |

Deliberadamente no hay ninguna conversión *hacia* `Int`, `Decimal` o `DateTime` desde un tipo de texto: `CAST(texto AS SIGNED)` o `CAST(texto AS DATETIME)` sobre datos arbitrarios puede fallar fila por fila o, peor, truncar en silencio — ese caso queda fuera hasta que haya una estrategia de validación previa. Cualquier transición fuera de la tabla se rechaza con `\InvalidArgumentException` antes de tocar la base — igual que el resto de las validaciones del motor.

## El flujo

`changeFieldType(entityName, oldLogicalName, newLogicalName, newColumnName, newType)`:

1. Toma el lock de esquema (`SchemaLockInterface::acquire`). Si está tomado, `\RuntimeException` — nada de lo que sigue se ejecuta.
2. Valida entidad y campo viejo existentes, campo viejo no deprecado ya, transición permitida por la matriz, y el nuevo nombre lógico libre.
3. Inserta el nuevo `field_definition` (siempre `nullable = true`, sin default — esta fase no soporta un destino `NOT NULL`) y ejecuta `ADD COLUMN`, verificado contra `information_schema` igual que en §7.
4. Cuenta las filas de la tabla (`countRows`), inserta la fila en `xplaya_schema_job` y despacha el primer `BackfillFieldBatchMessage` vía `SchemaJobDispatcherInterface`.
5. Libera el lock (`finally`) y devuelve el id del job.

Cada lote de `BackfillFieldBatchHandler` corre dos sentencias, no una: primero `SELECT id FROM tabla [WHERE id > :afterId] ORDER BY id ASC LIMIT :batchSize` para fijar un conjunto de ids, después `UPDATE tabla SET nueva = CAST(vieja AS tipo) WHERE id IN (...)`. Es deliberado: un solo `UPDATE ... ORDER BY ... LIMIT` no garantiza qué filas tocó si hay inserciones concurrentes de tráfico normal durante un backfill largo (el lock de esquema protege contra otro *cambio de esquema* en paralelo, no contra el uso normal de la tabla) — con el `SELECT` primero, el lote siempre sabe exactamente qué ids procesó. Tamaño de lote fijo en 500 (`BackfillFieldBatchHandler::BATCH_SIZE`).

Terminado el último lote, el handler marca el nuevo campo `is_ready` y el job `applied`. Cualquier `\Throwable` en el medio — de la conversión, de Messenger, de lo que sea — se atrapa y marca el job `failed` con el mensaje de error, **sin relanzar**: dejar que la excepción escape lo entregaría a la política de reintentos propia de Messenger, y "failed requiere intervención de un administrador" es exactamente el punto de que ese estado sea terminal.

`contractFieldTypeChange(jobId)` exige el job en `applied` (si no, `\LogicException`) y marca `deprecated = true` en el campo viejo — nunca borra la columna. `jobStatus(jobId)` es lectura simple para consulta externa.

## Consola

`xplaya:schema:change-field-type <entity> <old-field> <new-field> <new-column> <type>`, `xplaya:schema:job-status <job>`, `xplaya:schema:contract-field-type <job>` — mismo patrón que `xplaya:schema:create-entity`/`add-field` de §7. Sin exposición por la API genérica todavía, misma razón que el resto de `SchemaSynchronizer`: no hay Entity Manager ni UI que lo consuma.

## Verificación de esta fase

A diferencia de §7, que se verificó de punta a punta contra MariaDB real, esta fase tiene dos capas de verificación distintas:

- **El SQL y la lógica de negocio** (clasificación de transiciones, los dos `SELECT`/`UPDATE` del backfill, el `CAST()` por tipo, la exclusión de un campo deprecado del `Layout`) se verificaron contra MariaDB real con una máquina de estados equivalente pero sin una sola importación de Symfony, escrita solo para esa verificación y descartada después — nunca formó parte de lo que se entrega.
- **El cableado real de Symfony Messenger/Lock/Workflow** — que `services.yaml` arma el contenedor correctamente, que `PdoStore`, `LockFactory`, `MessageBusInterface` y el `StateMachine` programático se instancian y funcionan como se espera — no se pudo ejecutar en este entorno de desarrollo (sin acceso a Packagist para instalar esos tres paquetes). Es exactamente lo que `backend/tests/Integration/FieldTypeChangeTest.php` ejercita contra el contenedor real: corre después de `composer update` y valida el flujo completo, incluida una prueba que toma el lock manualmente para confirmar que `Symfony\Component\Lock` está realmente sirviendo la sección crítica.

## Lo que sigue sin resolver

- **Concurrencia entre instancias distintas.** Sigue fuera de alcance, como en §6 — el lock de esta fase es de una sola instancia contra sí misma.
- **Un destino `NOT NULL`.** El campo nuevo es siempre nullable en esta fase; ofrecer un destino obligatorio necesitaría decidir qué pasa con las filas que el `CAST()` deja en `NULL`.
- **Conversión desde/hacia tipos de texto libres hacia `Int`/`Decimal`/`DateTime`.** Deliberadamente fuera de la matriz (ver arriba) hasta que exista una estrategia de validación previa al backfill.
- **Recorte automático de referencias externas.** No hay Entity Manager que las genere todavía, así que no hay nada que recortar — la contracción de esta fase es solo marcar `deprecated`.
