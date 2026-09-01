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
