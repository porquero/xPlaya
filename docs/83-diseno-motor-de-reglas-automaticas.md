# 83 — Diseño: motor de reglas automáticas (etapa 1)

> **Estado: borrador para aprobar. No hay nada implementado.** Commit base del código descrito: `0176ad6`.
> Lo marcado _(lectura mía)_ es una decisión que tomé por ti y está pendiente de confirmación. Lo marcado _(inferido)_ lo deduje leyendo el código.

## 1. Objetivo

Que un **administrador** pueda definir, sin escribir código, reglas que se ejecutan cuando cambia un registro: qué entidades y qué registros entran (por condiciones sobre campos) y qué se hace. El sistema entrega la capacidad; las decisiones de negocio quedan en manos del administrador.

El inventario (una venta pagada rebaja stock) es solo un ejemplo para visualizarlo. El foco es la regla: evento + condiciones + acciones, todo por parámetros.

## 2. Decisiones ya tomadas

| Decisión | Valor |
|---|---|
| Alcance | General. Cualquier entidad, no solo inventario |
| Actor de las reglas | **Sistema** (un usuario de servicio con rol sintético) |
| Ejecución | **La decide el administrador, por regla**: atómica (dentro de la transacción del guardado) o eventual. **Por defecto, atómica.** Primero se había dicho solo "eventual"; se reabrió porque un dato guardado con un error es una incoherencia (ver §4). Que sea un parámetro de la regla y no de la fórmula es _lectura mía, pendiente de confirmación_ |
| Estados y esperas | Ninguno. Una regla se evalúa en cada cambio y ejecuta; no espera un segundo cambio |
| Condiciones | Sobre uno o más campos, más filtros como un campo "aprobada" |
| Eventos | Crear, modificar, eliminar |
| Referencia | Los Workflows de EspoCRM, **solo como concepto** (ver §10) |

## 3. Modelo de una regla

Una regla tiene: **nombre**, **entidad objetivo**, **evento**, **activa** (sí/no), **condiciones** y **acciones** ordenadas.

Eventos: `afterCreate`, `afterUpdate`, `afterCreateOrUpdate`, `afterDelete`.

### Condiciones (lista unida por "y"; el "o" se logra con otra regla)

| Operador | Significa |
|---|---|
| `equals` / `notEquals` | El campo es / no es un valor (o el de otro campo) |
| `empty` / `notEmpty` | El campo está vacío / no |
| `changed` / `notChanged` | El campo cambió / no en este guardado |
| `was` / `wasNot` | El campo **era** / no era un valor antes de este guardado |
| `formula` | Una expresión que devuelve verdadero o falso |

`changed` y `was` necesitan la fila anterior. Dentro de `update()` ya está disponible (`DataAccess.php:236`, el `$row` previo, y `:267`, los cambios nuevos). En una creación no hay fila anterior; en un borrado, la fila anterior es la única.

### Acciones (catálogo cerrado, etapa 1)

El catálogo quedó más chico y más regular que el del primer borrador (`createRelatedRecord`, `updateTarget`, `updateRelated` y `executeFormula` se fundieron en cuatro acciones) _(lectura mía, tomada al implementar)_. Cada acción "está parada" sobre un **registro de alcance**: al principio, el registro que disparó la regla; dentro de un `forEachRelated`, cada registro relacionado en su turno. Las expresiones siempre leen el registro de alcance.

| Acción | Qué hace |
|---|---|
| `createRecord` | Crea un registro de cualquier entidad. `as` le pone un nombre para usar su id después (`created['nombre']`) |
| `updateRecord` | Asigna campos en el registro de alcance, o en los que están a una relación de distancia (`relation`) |
| `adjustField` | Suma o resta a un campo numérico en una sola sentencia atómica (§6), en el registro de alcance o a una relación de distancia |
| `forEachRelated` | Repite una lista de acciones para cada registro de una relación; hasta 3 niveles |

Por qué cuatro y no seis: crear "un registro relacionado" es `createRecord` con el campo de relación igual a `id`; "actualizar el objetivo" y "actualizar un relacionado" son `updateRecord` con o sin `relation`; y una fórmula suelta no necesita una acción propia, porque cada asignación ya puede ser una fórmula.

Una asignación es `{"field": "...", "value": ...}` (literal) o `{"field": "...", "formula": "..."}`, nunca las dos. Una relación a uno vacía **falla** salvo `"ifMissing": "skip"`; una a muchos sin registros no es un error.

Las expresiones usan el mismo lenguaje restringido de las fórmulas de entidad, con tres cosas más: `previous('campo')` (el valor del registro que disparó la regla **antes** de este guardado), `target('campo')` (el mismo registro, ahora; sirve para alcanzarlo desde dentro de un `forEachRelated`) y `created['nombre']`. Fuera de una regla, `previous()` y `target()` son un error.

**Tope.** Una ejecución no puede correr más de 500 acciones (contando cada una dentro de un `forEachRelated` una vez por registro) y una relación no puede traer más de 500 registros. Pasarse es un error, nunca un recorte en silencio.

### Los dos ejemplos, en el formato real

El formato lo define y valida `AutomationRuleParser`; es estricto, y una clave desconocida es un error, no se ignora.

```json
{
  "name": "Venta pagada rebaja stock",
  "entityName": "Venta",
  "event": "afterCreateOrUpdate",
  "executionMode": "atomic",
  "conditions": [
    {"field": "estado",   "operator": "equals",  "value": "Pagada"},
    {"field": "estado",   "operator": "changed"},
    {"field": "aprobada", "operator": "equals",  "value": true}
  ],
  "actions": [
    {"type": "createRecord", "entity": "Salida", "as": "salida", "set": [
      {"field": "ventaId", "formula": "id"},
      {"field": "estado",  "value": "Activa"}
    ]},
    {"type": "forEachRelated", "relation": "lineas", "actions": [
      {"type": "adjustField", "relation": "producto", "field": "stock", "by": "-cantidad"}
    ]}
  ]
}
```

```json
{
  "name": "Venta anulada devuelve stock",
  "entityName": "Venta",
  "event": "afterUpdate",
  "executionMode": "atomic",
  "conditions": [
    {"field": "estado", "operator": "equals", "value": "Anulada"},
    {"field": "estado", "operator": "was",    "value": "Pagada"}
  ],
  "actions": [
    {"type": "updateRecord", "relation": "salidas", "set": [{"field": "estado", "value": "Anulada"}]},
    {"type": "forEachRelated", "relation": "lineas", "actions": [
      {"type": "adjustField", "relation": "producto", "field": "stock", "by": "cantidad"}
    ]}
  ]
}
```

La condición `was "Pagada"` evita sumar stock que nunca se descontó, y `changed` evita volver a rebajarlo al editar una nota de una venta ya pagada.

## 4. Modo de ejecución: lo decide el administrador, por regla

Cada regla tiene un parámetro **Modo de ejecución** con dos valores. El valor por defecto de una regla nueva es **atómico** (decidido).

| | Atómico | Eventual |
|---|---|---|
| Cuándo corre | **Dentro** de la misma transacción del guardado | Justo después de confirmar el guardado, en la misma petición |
| Si una acción falla | **Se deshace todo**, incluido el registro original. El usuario ve el error con el nombre de la regla | El registro queda guardado. La falla se registra y se puede reintentar |
| Coherencia | Siempre: o todo o nada | Puede haber efectos parciales |
| Úsalo para | Datos que deben cuadrar entre entidades (stock, saldos, totales) | Efectos que no necesitan estar en la transacción o que pueden fallar sin invalidar el registro |

**El modo es un parámetro de la regla, no de la fórmula.** Una fórmula es una expresión que produce un valor; la transacción es el alcance de toda una ejecución (condiciones y acciones), así que solo tiene sentido a nivel de regla. _(Lectura mía.)_

Las acciones que no se pueden deshacer (correo, HTTP, notificaciones externas; etapa 4) corren **siempre después de confirmar**, aunque la regla sea atómica. En la etapa 1 solo hay acciones sobre datos, así que todas pueden ir dentro.

### Flujo atómico

1. `DataAccess` abre la transacción y guarda.
2. Dentro de ella llama al motor, que evalúa las condiciones y ejecuta las acciones como Sistema.
3. Si todo sale bien, confirma. Si algo lanza una excepción, deshace todo y el guardado falla con el mensaje de la regla.

Verificado en el código instalado:

- `DbalEntityGateway::transactional()` envuelve la conexión de DBAL 4.4.4. Su `beginTransaction()` anidado crea un **savepoint** (`Connection.php:1061`), así que las escrituras que el motor haga con `DataAccessInterface` (que ya usan `transactional()`) se anidan sin problema.
- `PdoFactory::fromDbal()` entrega el **PDO nativo de esa misma conexión**: los gateways basados en PDO participan de la misma transacción.
- _(Inferido)_ Un gateway PDO que abra su propia transacción con `$pdo->beginTransaction()` (`HumanUserGateway` lo hace) no debe llamarse dentro del bloque atómico, porque DBAL ya tiene una abierta.

Riesgos propios del modo atómico:

- **Una regla mal escrita puede impedir guardar esa entidad.** Mitigación: validar la regla al guardarla, un interruptor "activa" y un mensaje de error que nombre la regla.
- **Las transacciones largas retienen bloqueos.** Mitigación: tope de acciones por ejecución.
- **La fila anterior debe leerse con bloqueo.** Hoy `update()` la lee antes de abrir la transacción (`DataAccess.php:236`). En modo atómico, las condiciones `changed` y `was` deben evaluarse sobre la fila leída **dentro** de la transacción con `SELECT … FOR UPDATE`. Si no, dos guardados simultáneos pueden decidir sobre un estado ya viejo.
- **El borrado hoy no usa transacción** (`DataAccess.php:349`). En modo atómico se envuelve.

### Flujo eventual

1. `DataAccess` guarda y confirma.
2. Llama al motor con el evento, la fila anterior y la nueva.
3. El motor evalúa las reglas eventuales de esa entidad y ese evento, y corre las acciones en orden como Sistema.

Consecuencias que el administrador debe conocer:

- **El registro original queda guardado aunque una acción falle.** No hay deshacer automático.
- **Una falla a medias deja efectos parciales.** Por eso cada ejecución se registra paso a paso y se puede reintentar desde el paso fallido.
- **El stock puede desfasarse si el sistema se cae entre el guardado y la regla.** La reconciliación sería una acción manual posterior; no está en la etapa 1.

### En los dos modos

**Una regla no dispara otras reglas.** Mientras el motor ejecuta acciones, los guardados que él mismo hace no vuelven a disparar el motor (guarda de reentrada). El encadenado es explícito: varias acciones dentro de una regla.

## 5. Registro de ejecuciones

Tabla nueva `xplaya_automation_run` _(inferido: nombre provisional)_: regla, entidad, id del registro, evento, modo, **clave de disparo**, estado (`running`, `done`, `failed`), paso actual, error, fechas.

**Modo atómico**

- La fila de ejecución se inserta **dentro** de la transacción. Si se confirma, existe, y su clave única `(regla, registro, clave de disparo)` impide repetirla. Si se deshace, desaparece. La idempotencia sale sola.
- Una falla atómica no deja pasos parciales que reintentar: el guardado no ocurrió y el usuario vuelve a guardar.
- Para que el administrador vea **por qué** una regla bloquea guardados, la falla se registra **después del rollback, fuera de la transacción**. Si se escribiera adentro, se deshacería junto con todo lo demás.

**Modo eventual**

- **Idempotencia.** Antes de ejecutar, el motor inserta una fila con la clave única de arriba. Si el insert choca, esa ejecución ya existe y se omite. Evita que un reintento descuente dos veces.
- **Fallo.** Se detiene en la primera acción que falla, queda `failed` con el mensaje y el paso.
- **Reintento.** El administrador lo dispara desde una pantalla de ejecuciones y continúa desde el paso fallido. Es el mismo patrón que Setup IA ya usa para ejecutar un plan una operación a la vez.
- Sin este registro una falla sería invisible. Es obligatorio, no opcional.

## 6. Concurrencia: lo que ni la transacción ni el modo eventual resuelven

Una transacción da todo o nada, pero no impide que dos ejecuciones se pisen. Si dos ventas se pagan a la vez y cada regla lee el stock, calcula y escribe, una pisa a la otra, sea atómica o eventual. Por eso la acción `adjustField` **no lee y escribe**: se traduce a `columna = columna ± valor` en una sola sentencia SQL. Eso exige un método nuevo en `EntityGatewayInterface` (hoy `update()` solo recibe valores absolutos), implementado en `Infrastructure/Persistence`, donde ya vive todo el SQL (regla 1).

## 7. Validadores (no son eventuales)

Un validador que **bloquea** debe correr **antes** de guardar, así que no entra en la ejecución eventual. Queda fuera de la etapa 1, y propongo dos niveles:

1. Una función `block('mensaje')` en una fórmula previa al guardado, para reglas expresables con el lenguaje actual (por ejemplo, stock menos cantidad bajo el mínimo, leyendo el producto con `related()`).
2. Una interfaz de servicio en `Access/Contract`, implementada por clases de `Custom` que se etiquetan solas, para lo que una fórmula no pueda expresar.

Avisar y pedir confirmación necesitan un protocolo nuevo en interfaz y API; se decide aparte.

## 8. Piezas que habría que construir

Todo esto es **cambio de núcleo** (no se resuelve con un decorador en `Custom`). El motor lo es en cualquiera de los dos modos; el modo atómico solo suma ejecutar dentro de la transacción, leer con bloqueo y envolver el borrado:

| Capa | Pieza |
|---|---|
| `Access/Contract` | `AutomationEngineInterface` (el gancho que llama `DataAccess`), `AutomationRuleGatewayInterface`, `AutomationRunGatewayInterface`, `SystemActorProviderInterface` |
| `Access` | El motor, en PHP puro: evalúa condiciones y ejecuta acciones con `DataAccessInterface` y `FormulaEvaluatorInterface` |
| `Access/DataAccess.php` | Llamar al motor en cada `create()`, `update()` y `delete()`: dentro de la transacción (reglas atómicas) o después de confirmar (eventuales). Hoy `delete()` ni siquiera usa transacción (`:349`) |
| `Infrastructure/Persistence` | Gateways de reglas y ejecuciones; método de ajuste atómico; lectura de fila con bloqueo (`FOR UPDATE`); entradas en `ConnectionIsolationPass::ALLOWED` |
| `Security` | Implementar el actor Sistema (usuario de servicio + rol sintético con acceso completo) |
| `Admin` | `AutomationAdministrator` (validación de reglas al guardarlas) |
| `Http` | Pantallas de administración: reglas y ejecuciones. `ROLE_ADMIN` |
| Base de datos | Dos tablas nuevas, con migración propia y `schema.sql` actualizado (regla 15) |

`DataAccessInterface` **no cambia**, así que no se rompe ninguna extensión. `DataAccess` gana una dependencia; nada en el repositorio lo construye a mano, así que los tests no se rompen por eso (verificado con búsqueda de `new DataAccess(`).

## 9. Decisiones

| # | Tema | Decisión |
|---|---|---|
| 1 | Modo por defecto de una regla nueva | **Atómico** |
| 1b | Modo eventual | **Inmediato** tras guardar, en la misma petición. La cola, después |
| 2 | Borrado en la etapa 1 | **Sí** |
| 3 | Acción "por cada registro relacionado" (líneas de venta) | _(Lectura mía, pendiente de confirmación)_ Es una acción más del catálogo, que el administrador **añade a una regla cuando su modelo la necesita**; el sistema solo ofrece la capacidad. Entra en la etapa 1. El motor recorre los relacionados con `DataAccessInterface::relate()`, que ya resuelve relaciones a muchos por clave foránea y por tabla puente; la limitación a `BelongsTo` es de la función `related()` de las fórmulas, no del motor. Lleva un **tope de registros por acción** (propongo 500, configurable): superarlo en modo atómico hace fallar la ejecución, porque truncar en silencio sería una incoherencia |
| 4 | Quién crea las reglas | **Dos entradas con un mismo formato**: el administrador, a mano, desde la pantalla; y el agente de Setup IA, cuando el usuario lo usa para acelerar la primera etapa de un módulo. Ver §9.1 |
| 5 | Política de fallo | **Aceptada.** Atómico: falla todo, con un mensaje que nombra la regla. Eventual: se detiene en la primera falla, se registra y se reintenta desde ese paso |
| 6 | Bucles | Guarda de reentrada más un tope de acciones por ejecución |

### 9.1 Dos entradas, una sola puerta

Ya hay un precedente: el esquema se administra desde pantallas web, comandos de consola y el ejecutor de Setup IA, y las tres entradas llaman al mismo `SchemaSynchronizer` (`SetupPlanExecutor` delega en él). Las reglas siguen el mismo patrón:

- Un solo **formato de regla** (JSON): el que escribe el agente y el que edita la pantalla.
- Un solo **`AutomationAdministrator`** que valida y guarda. Nadie escribe reglas por otro camino.
- **Pantalla manual:** el administrador crea, edita, activa o desactiva y borra reglas por sí solo, sin pasar por Setup IA.
- **Setup IA:** una operación nueva del catálogo del plan (`addAutomationRule`). El plan sigue pasando por la revisión del usuario antes de ejecutarse; ese es el punto de control de lo que genere el agente.
- Cada regla guarda su **origen** (`manual` o `setupIa`) para poder revisarlas después. _(Lectura mía.)_
- Los errores de validación deben ser claros y el formato simple: el agente corrige sus planes con esos mensajes (es el reintento de `AiPlanGenerator`).

## 10. Referencia y licencia

La estructura (entidad objetivo, disparo, condiciones, acciones) se toma del concepto de los Workflows de EspoCRM. Esa herramienta se distribuye como extensión aparte y no conozco su licencia. El diseño se hace a partir del concepto; **no se copia su redacción ni su código**. Esto importa porque xPlaya reemplaza a EspoCRM justamente por su licencia AGPL.

## 11. Verificación propuesta

- Unitarios (PHP puro): evaluación de condiciones (`changed`, `was`, `empty`), guarda de reentrada, clave de disparo.
- Integración (MariaDB real): una regla completa con encadenado, idempotencia ante un reintento, `adjustField` con dos ejecuciones simultáneas, falla a medias y reintento.

## 12. Etapas

1. **Etapa 1** (este documento): motor, reglas por condiciones, acciones del catálogo, ejecuciones registradas, `AutomationAdministrator` y sus dos entradas (pantalla y operación de Setup IA). Incluye actualizar el contexto de Setup IA, que hoy declara las automatizaciones como no soportadas.
2. **Etapa 2:** validadores que bloquean; botón manual en el detalle.
3. **Etapa 3:** notificaciones, correo, HTTP, programación.

## 13. Plan de implementación de la etapa 1

Pasos pequeños, uno a la vez, cada uno con su verificación. Sin commit hasta que lo pidas.

| # | Paso | Se verifica con |
|---|---|---|
| 1 | Tablas de reglas y de ejecuciones, con migración y `schema.sql`; gateways de lectura y escritura; entradas en `ConnectionIsolationPass` | Tests de integración de los gateways |
| 2 | Gateway: ajuste atómico y lectura de fila con bloqueo | Integración: ajustes acumulados y exactos, el bloqueo sobre una segunda conexión |
| 3 | Actor Sistema: proveedor, usuario de servicio y rol sintético con acceso completo | Test: el contexto Sistema lee y escribe donde el usuario no puede |
| 4 | Motor en PHP puro: condiciones (`equals`, `changed`, `was`, fórmula con `previous()`), acciones del catálogo, tope, guarda de reentrada | Unitarios |
| 5 | Gancho en `DataAccess`, modo atómico, en crear, modificar y borrar. Incluye envolver `delete()` en una transacción (hoy no usa ninguna): se movió desde el paso 2 porque, sin el motor dentro, envolver una sola sentencia no cambia nada que se pueda comprobar | Integración: regla encadenada; fallo con rollback total y mensaje con el nombre de la regla |
| 6 | Modo eventual, registro de ejecuciones, idempotencia y reintento | Integración: reintento, falla a medias |
| 7 | `AutomationAdministrator` con su validador | Unitarios del validador |
| 8 | Operación `addAutomationRule` en Setup IA: catálogo, validador del plan, ejecutor, contexto y prompt | Plan pegado a mano; después un caso con el agente |
| 9 | Pantalla de administración: reglas y ejecuciones | Prueba en el navegador |

Cada paso termina con su fila en `ESTADO.md` como "implementado, sin verificar" y la lista de lo que hay que probar. Los pasos 1 a 6 no tienen pantalla: se prueban con tests.

## 14. Avance

### Paso 1 — Tablas y gateways (verificado)

- **Tablas:** `xplaya_automation_rule` y `xplaya_automation_run`. Migración `database/migraciones/83-motor-de-reglas-automaticas.sql`; `database/schema.sql` ya trae la forma final para una instalación nueva.
- **Contratos** (en `Access/Contract`): `AutomationRuleGatewayInterface` y `AutomationRunGatewayInterface`.
- **Gateways** (en `Infrastructure/Persistence`): `PdoAutomationRuleGateway` y `PdoAutomationRunGateway`. Registrados en `services.yaml` y en `ConnectionIsolationPass::ALLOWED`.
- **Test:** `backend/tests/Integration/AutomationGatewaysTest.php`, con alias públicos en `backend/config/packages/test/services.yaml`.

Decisiones que tomé dentro del paso _(lectura mía)_:

- La regla guarda `conditions` y `actions` como JSON opaco. Su forma la define y valida el motor (paso 4), no la base.
- La entidad objetivo y el origen de una regla no cambian después de crearla: sus condiciones y acciones se refieren a los campos de esa entidad, así que apuntarla a otra es escribir una regla nueva.
- Evento, modo y origen son `VARCHAR`, no `ENUM`. Los valida el administrador (paso 7), así que sumar un evento nuevo no exige un `ALTER TABLE`.
- `claim()` devuelve `false` solo cuando choca la clave `uq_automation_run_trigger`. Un choque de clave primaria o cualquier otro error lanza la excepción: no se puede leer como "otro ya ejecutó esto".
- El mensaje de error de una ejecución se corta a 1000 caracteres.

**Verificado:** `php -l`, YAML, contenedor compilado (`lint:container --env=test`) y `deptrac` con 0 violaciones.

**Verificado con una corrida real:** `php vendor/bin/phpunit --filter AutomationGatewaysTest`, desde `backend/` (21 tests, 124 aserciones, OK).

**Sin verificar:** la migración `83-motor-de-reglas-automaticas.sql` sobre una base que ya existía; los tests cargan `schema.sql`, no los archivos de migración.

Para probar:

1. Ejecutar `database/migraciones/83-motor-de-reglas-automaticas.sql` en una base existente.
2. `vendor/bin/phpunit --filter AutomationGatewaysTest`.

Cuatro de esos tests comprueban lo que más importa de este paso: que los gateways PDO comparten la transacción que abrió DBAL. Un `claim` dentro de un guardado deshecho no deja fila, un `claim` duplicado no aborta la transacción en curso, y una regla escrita dentro de una transacción se deshace con ella. Es la base del modo atómico.

### Paso 2 — Ajuste atómico y lectura con bloqueo (verificado)

Dos métodos nuevos en `EntityGatewayInterface`, implementados en `DbalEntityGateway` (la única implementación; ningún test ni doble la implementaba):

- **`adjustNumeric(tabla, id, columna, delta, alsoSet)`:** suma o resta con **una sola sentencia** (`columna = COALESCE(columna, 0) + delta`), que evalúa la base. Nunca lee y reescribe, así que dos ajustes simultáneos no se pisan.
  - El delta es un número decimal plano en texto (`'10'`, `'-2.5'`, `'+0.25'`), validado con un regex estricto (el modificador `D`, porque sin él `$` acepta un salto de línea final) y convertido con `CAST ... AS DECIMAL(38,10)`. Un operando de texto sin conversión se vuelve de coma flotante, y se perdería justo la precisión que una columna `DECIMAL` existe para guardar.
  - Una columna `NULL` cuenta como cero. El gateway no decide si un saldo puede quedar negativo: eso es política del motor.
  - `alsoSet` escribe columnas adicionales en la misma sentencia (por ejemplo `modified_by_id`), para que el ajuste y su auditoría no se separen.
  - Una fila inexistente o borrada lanza `LogicException`: un ajuste que no hace nada en silencio dejaría a quien llama creyendo que un saldo se movió. Un delta cero sobre una fila existente no es un error.
  - Nombres de tabla y columna citados con `quoteSingleIdentifier()`.
- **`fetchRowForUpdate(tabla, id, scope)`:** igual que `fetchRow()`, con `SELECT ... FOR UPDATE`. **Se niega a correr sin una transacción activa** (`LogicException`): fuera de una, el bloqueo se libera al terminar la consulta y devolvería una fila que parece protegida y no lo está.

`fetchRow()` y `fetchRowForUpdate()` comparten la consulta (`rowQuery()`), así que el ámbito, el filtro `deleted = 0` y el resto no pueden divergir.

**Cambio respecto del plan:** la transacción en `delete()` se movió al paso 5. Envolver una sola sentencia en una transacción no cambia nada comprobable hasta que el motor corra dentro (ver §13).

**Verificado:** `php -l`, YAML, contenedor compilado, `deptrac` con 0 violaciones, y el regex estricto con una ejecución directa.

**Verificado con una corrida real** de `backend/tests/Integration/EntityGatewayAtomicTest.php` (`php vendor/bin/phpunit --filter EntityGatewayAtomicTest`, desde `backend/`): 23 tests, 75 aserciones, OK. Incluye una prueba con una **segunda conexión independiente** que demuestra que el bloqueo hace esperar a otra transacción (expira con `LockWaitTimeoutException`) y que se libera al terminar la primera.

### Paso 3 — El actor Sistema (verificado)

- **Contrato:** `SystemActorProviderInterface::actor(): UserContext`, en `Access/Contract`.
- **Implementación:** `Security/SystemActorProvider`. Arma el `UserContext` con constantes (`user-system`, rol `role-system`, tipo `service`, sin equipos) y **no lee la base**. Si las filas sembradas faltan o al rol le quitaron permisos, el actor se devuelve igual y `DataAccess` niega lo que el rol no concede: falla cerrado, no se ensancha en silencio.
- **Semilla** (al final de `database/schema.sql`, y en la migración `database/migraciones/83-actor-sistema.sql` para una base existente):
  - Usuario `user-system`, nombre "Sistema", tipo `service`, **sin contraseña ni selector de token**. El inicio de sesión por formulario solo carga usuarios regulares y un token necesita un selector, así que nadie puede autenticarse como él.
  - Rol `role-system`, sintético (solo asignable a usuarios de servicio) y con `grants_full_entity_access = 1`, así que las entidades que se creen después le llegan solas.
  - Vínculo usuario-rol, acceso total (`create`, `read`, `edit`, `delete` en alcance `all`) a **todas** las entidades del catálogo `xplaya_entity_type`, y el permiso global `assignment = all`.
- **Está en `schema.sql` y no en `seed_demo.sql`** porque los roles y usuarios de demostración viven en el segundo, y el actor Sistema lo necesita el motor en toda instalación. Va al final del archivo para que todas las entidades ya estén en el catálogo.

Qué significa en la práctica _(verificable en `SystemActorTest`)_:

- Los registros que cree una regla llevan `created_by_id = user-system`: la auditoría dice "Sistema", no una persona.
- **Sin un dueño explícito, el registro queda asignado a Sistema** (la regla de siempre: si el rol no lo indica, hereda del actor). Por eso el permiso global `assignment = all`: una acción de regla puede darle el registro a una persona. El motor (paso 4) deberá tomar el dueño de la acción o del registro de origen.
- Sistema no es un bypass: pasa por `DataAccess` y por los mismos permisos que cualquier otro actor. Lo único especial es que su rol concede todo.

**Riesgo conocido, sin resolver en este paso:** `Sistema` aparece en las listas de usuarios y de roles, y un administrador puede editarlo o borrarlo desde el CRUD genérico. Si le quitan permisos, las reglas fallan (cerrado). Proteger esas dos filas contra edición y borrado queda para el paso 9, donde se toca la administración.

**Verificado:** `php -l`, YAML, contenedor compilado, `deptrac` con 0 violaciones, y que el bloque SQL se parte en las cinco sentencias esperadas con el procesador que usan los tests.

**Verificado con una corrida real:** `php vendor/bin/phpunit --filter SystemActorTest`, desde `backend/` (10 tests, 56 aserciones, OK).

**Sin verificar:** la migración `83-actor-sistema.sql` sobre una base que ya existía; los tests cargan `schema.sql`.

Para probar, **desde `backend/`**:

1. Ejecutar `database/migraciones/83-actor-sistema.sql` en una base existente.
2. `php vendor/bin/phpunit --filter SystemActorTest`.

### Paso 4 — El motor en PHP puro (implementado, verificado con tests unitarios)

Vive en `Access/Automation/`, sin Symfony ni base de datos (ver §8 para el reparto por capas).

- **Formato de regla:** `AutomationRuleParser` convierte el JSON guardado en objetos tipados (`RuleCondition`, `RuleAction`, `Assignment`) y lo rechaza si no es exactamente el formato. Reporta **todos** los problemas juntos, cada uno con su ruta (`actions[0].actions[0].by: …`), porque quien corrige una regla, persona o agente, avanza más con la lista completa. Es la única definición del formato: el administrador y la operación de Setup IA (pasos 7 y 8) validarán con él.
- **Condiciones:** `ConditionEvaluator`. Para una creación, "antes" está vacío y un campo que llega con valor "cambió"; para un borrado nada cambió y `was` lee el registro borrado. `ValueComparator` fija cómo se comparan valores de tipos distintos: un `DECIMAL` de la base (`'10.00'`) es igual a `10`; `'007'` no es igual a `'7'`, porque casi seguro es un código.
- **Acciones:** `ActionRunner`. Todo pasa por `DataAccessInterface` y `NumericAdjusterInterface` con el actor Sistema: los permisos, la auditoría y la fórmula de la entidad se aplican como a una persona. `BelongsTo` se lee de la clave foránea del propio registro (`relate()` no soporta esa dirección); `linkParent` no está soportada todavía y falla con un mensaje claro.
- **Motor:** `AutomationEngine`. Por cada regla: interpreta, evalúa condiciones, **reclama** la ejecución (idempotencia), corre las acciones en orden y registra cada paso. No abre transacciones: quien lo llama decide dónde corre, que es justamente la diferencia entre los dos modos.
  - **Atómico:** el primer fallo escapa como `AutomationRuleException`, con el nombre de la regla y el paso, para que la transacción de quien llama se deshaga.
  - **Eventual:** el fallo se registra en la ejecución y sigue con la regla siguiente. Una definición rota también se registra (con paso 0), para que no sea invisible.
  - **Reglas que no disparan reglas:** mientras el motor corre, `run()` no hace nada. La guarda se libera siempre, también tras un fallo.
- **Contratos nuevos** (en `Access/Contract`): `AutomationEngineInterface` (el gancho que usará `DataAccess`), `ExpressionEvaluatorInterface` (una sola expresión, implementada además por `SymfonyFormulaEvaluator`) y `NumericAdjusterInterface`. Éste último es un contrato aparte a propósito: `DataAccessInterface` es el contrato público que las extensiones implementan y decoran, y agregarle un método las rompería. `DataAccess` lo implementará en el paso 5.
- **Evaluador:** `SymfonyFormulaEvaluator` gana `evaluateExpression()`/`validateExpression()` y las funciones `previous()` y `target()`. No se amplió `FormulaEvaluatorInterface` porque dos tests existentes la implementan a mano.

**Verificado (yo, sin base de datos):** 106 tests nuevos, la suite unitaria completa pasa (297), `deptrac` con 0 violaciones, `lint:container` válido. Además comprobé con mutaciones que los tests detectan fallos reales: rompí a propósito la guarda de reentrada, la idempotencia, el operador `changed`, el tope de registros y la relanzada del modo atómico, y la suite lo notó en los cinco casos.

**Sin verificar:** nada de esto corre todavía contra una base real ni dentro de una transacción; el motor no está conectado a `DataAccess` (paso 5), así que **no cambia el comportamiento de la aplicación**. Que un fallo atómico deshaga de verdad lo escrito se prueba en el paso 5.

**Para el paso 5:** `DataAccess` dependerá del motor y el motor de `DataAccessInterface`: un ciclo. Se resuelve con un servicio perezoso (`lazy`) en una de las dos puntas.

### Paso 5 — El gancho atómico en `DataAccess` (verificado)

- **Crear y modificar:** las reglas atómicas corren dentro de la misma transacción del guardado, después de escribir el registro. Si una falla, `AutomationRuleException` escapa y se deshace todo: el guardado que la disparó, lo que ya habían escrito sus acciones y el reclamo de la ejecución. En una creación, "antes" está vacío; en una modificación, "antes" es la fila tal como estaba.
- **Borrar:** si hay reglas atómicas para la entidad, `delete()` abre una transacción y corre las reglas **antes** del borrado lógico, mientras todavía se pueden leer las relaciones del registro; si una falla, no se borra. Sin reglas no abre nada: el comportamiento de siempre.
- **`DataAccess::adjustNumeric()`** implementa `NumericAdjusterInterface`: exige permiso de edición sobre la fila y el campo, rechaza un campo que no sea `Int`/`Decimal`, escribe en una sola sentencia y vuelve a correr la fórmula de la entidad para que los campos calculados sigan al día. No dispara reglas: es el camino de escritura de las propias reglas.
- **Motor:** `handles()` evita leer el registro antes y después cuando no hay reglas para ese cambio. El motor se registra `lazy` para cortar el ciclo con `DataAccess`.
- **API:** `AutomationRuleException` se traduce a 422.
- El modo eventual todavía no está conectado (paso 6).

**Verificado:** `AutomationAtomicHookTest` (16 tests, 73 aserciones, OK; incluye rollback total en modificación, creación y borrado, un usuario sin permiso de edición sobre Producto que igual dispara la regla que lo ajusta, y que lo que crea una regla no dispara las reglas de esa entidad). Suite de integración completa: 227 pruebas, los mismos 2 errores y 7 fallos que antes del cambio (ninguno nuevo). `deptrac` 0 violaciones, `lint:container` OK.

### Paso 6 — Modo eventual, registro de ejecuciones y reintento (verificado)

- **Cuándo corre:** `DataAccess` ejecuta las reglas eventuales **después** de confirmar el guardado (crear, modificar y borrar). Un fallo queda registrado y nunca llega a quien guardó: el registro ya está guardado y eso es lo que pidió.
- **Un paso, una transacción:** en modo eventual cada acción de primer nivel corre en su propia transacción (contrato nuevo `TransactionRunnerInterface`, que implementa el gateway de entidades). Un paso que falla a medias no deja nada escrito, así que reintentar desde él no aplica dos veces lo ya hecho. En modo atómico no se abre ninguna: el guardado ya es la transacción.
- **Instantánea:** cada ejecución guarda el cambio que la disparó (el registro antes y después) en la columna nueva `change_snapshot` (migración `83-reglas-automaticas-instantanea.sql`, `schema.sql` actualizado). Sin ella, `previous()` y `changed` no se podrían reproducir al reintentar. **Contrapartida:** el registro de ejecuciones contiene datos del negocio, incluidos datos personales _(decisión mía, pendiente de confirmación)_.
- **Reintento:** `AutomationEngineInterface::retry()` retoma una ejecución eventual fallida desde el paso que falló, con el mismo antes y después. No vuelve a evaluar condiciones (se cumplían al empezar) y lee la regla tal como está hoy: si se cambiaron sus acciones, los pasos se cuentan sobre la lista nueva. Se rechaza si la ejecución no existe, no es eventual o no falló, no tiene instantánea (se registró antes de la migración), su regla ya no existe, o alguien ya la está reintentando (`reopen()` es condicional al estado `failed`). Una definición rota (paso 0) se reintenta desde el inicio una vez corregida la regla.
- **Limitación conocida:** una regla eventual de borrado corre cuando el registro ya está borrado lógicamente y no se puede leer, así que sus acciones no pueden recorrer sus relaciones. Para eso hay que usar una regla atómica. El validador del paso 7 debería rechazar esa combinación.
- **Orden de los modos:** si una regla atómica falla, el guardado se deshace y las eventuales no corren.

**Verificado:** 10 tests unitarios nuevos (`AutomationRetryTest`; suite unitaria 307 OK) y 8 de integración (`AutomationEventualHookTest`; las pruebas de automatización suman 78 OK). Suite de integración completa: 235 pruebas, los mismos 2 errores y 7 fallos de la línea base, ninguno nuevo. Mutación: desactivar la transacción por paso hace fallar dos pruebas. `deptrac` 0 violaciones, `lint:container` OK.

**Sin probar:** la migración sobre una base existente.

### Paso 7 — `AutomationAdministrator` y su validador (verificado)

- **`AutomationRuleValidator`** (`Access/Automation`): la mitad de la validación que necesita el esquema; la forma ya la revisa `AutomationRuleParser`. Comprueba que la entidad, los campos y las relaciones existan, que las fórmulas se puedan interpretar y que el modo encaje con el evento. Sigue el mismo "alcance" que el motor: las fórmulas se leen contra la entidad donde está parada la acción, y los campos que se escriben se buscan en la entidad que la acción alcanza. Rechaza además: ajustar un campo no numérico, escribir `id`, un campo calculado o interno, dos acciones con el mismo `as`, relaciones `linkParent` (el motor aún no las soporta) y una regla **eventual de borrado** que haga algo distinto de crear registros (el registro ya está borrado y no se puede leer ni modificar; para eso, modo atómico). Informa todos los problemas juntos, cada uno con su ruta.
- **`AutomationAdministrator`** (`Admin`): la única vía para guardar reglas. Valida forma y después esquema; crear, editar (la entidad y el origen no cambian; la actividad y el orden se conservan), activar, borrar, buscar y listar. **Activar vuelve a validar**: una regla guardada cuando era válida puede dejar de serlo si se borró un campo que usa. Desactivar nunca valida. El orden de ejecución de una regla nueva es el siguiente de su entidad.
- **Pendiente para el paso 8:** este validador necesita la entidad ya creada. Un plan de Setup IA crea entidades y reglas en el mismo plan, así que ahí hará falta validar contra el esquema simulado del plan.

**Verificado:** 26 tests unitarios nuevos (validador y administrador; suite unitaria 334 OK) y 3 de integración con campos reales creados por el administrador de entidades (una regla guardada por el administrador rebaja stock de verdad; borrar después un campo impide reactivarla). Suite de integración completa: 238 pruebas, los mismos 2 errores y 7 fallos de la línea base. Mutación: desactivar dos chequeos del validador hace fallar dos pruebas. `deptrac` 0 violaciones, `lint:container` OK.

### Paso 8 — La operación `addAutomationRule` de Setup IA (implementado; falta probar con el agente)

- **Catálogo:** `addAutomationRule(entity, name, event, conditions, actions, executionMode?)`; `executionMode` es `atomic` si se omite. El origen de la regla queda en `setupIa`.
- **Validación del plan (V17):** `SetupPlanValidator` comprueba la regla contra el **esquema simulado del plan**, no contra el real: un mismo plan puede crear las entidades, sus campos y relaciones, y la regla que los usa. Reusa tal cual `AutomationRuleParser` (forma) y `AutomationRuleValidator` (esquema), por lo que el administrador, la pantalla y el agente no pueden discrepar sobre qué es una regla válida. Los problemas salen todos juntos, cada uno con su ruta, asociados al `id` de la operación. Una regla que nombra una entidad que el plan crea más adelante recibe la misma pista que el resto ("muévela antes"); si la entidad ya falló, no se apilan errores sobre la regla. `SetupPlanValidator` gana el parámetro `ExpressionEvaluatorInterface`.
- **Ejecución:** `SetupPlanExecutor` llama a `AutomationAdministrator::create()`, que valida de nuevo contra el esquema real antes de guardar (el ejecutor además revalida el plan restante antes de cada operación, como siempre).
- **Contexto del agente** (`prompt-contexto.md`): nueva sección "5b. Reglas automáticas" con eventos, modos, condiciones, acciones, el ejemplo de la venta pagada y los límites; la regla de las fórmulas ya no manda el stock a "No soportado" sino a una regla; "No existe" deja de declarar las automatizaciones como no soportadas (siguen sin existir los flujos que esperan un segundo cambio, los disparadores por fecha o botón y las notificaciones); el orden de operaciones suma `addAutomationRule` después de las fórmulas. Contrato del plan actualizado (`docs/setup-ia-contrato-del-plan.md`, validación V17).
- **Límite conocido:** la foto del esquema que recibe el agente **no incluye las reglas que ya existen**, así que puede proponer una regla repetida; el usuario la ve en el plan antes de ejecutar.

**Verificado:** 10 tests unitarios nuevos (`SetupPlanAutomationRuleTest`; suite unitaria 344 OK) y 2 de integración en `SetupPlanExecutorTest`: un plan que crea las entidades y la regla se ejecuta de punta a punta y la regla guardada rebaja stock de verdad; una regla que no calza con el esquema real falla su operación y no guarda nada. Suite de integración completa: 240 pruebas, los mismos 2 errores y 7 fallos de la línea base. `deptrac` 0 violaciones, `lint:container` OK.

**Sin verificar:** un caso real con el agente (Claude u otro modelo) pidiendo una regla; que el prompt la use bien es lo que falta ver.

### Paso 9 — Pantalla de administración y protección del actor Sistema (implementado; falta verlo en el navegador)

- **Pantallas** (`ROLE_ADMIN`, menú Administración → "Reglas automáticas"):
  - `/admin/automations`: lista de reglas con entidad, evento, modo, origen (Manual / Setup IA) y estado; activar o desactivar, editar, borrar.
  - `/admin/automations/new` y `/{id}/edit`: nombre, entidad (no cambia al editar), evento, modo, y las condiciones y acciones **como JSON**, el mismo formato del plan de Setup IA. Un constructor visual podría venir después y tendría que producir ese mismo JSON. Si la regla se rechaza se muestra de nuevo lo escrito con **todos** los problemas, cada uno con su ruta.
  - `/admin/automations/runs`: ejecuciones recientes, filtro por estado, y "Reintentar desde el paso N" en las eventuales fallidas que tienen instantánea.
  - Activar una regla vuelve a validarla: si usa un campo que se borró, se rechaza con el motivo y sigue apagada.
- **Protección del actor Sistema** (`Access\SystemRecords`, `ProtectedRecordException`): el usuario `user-system` y el rol `role-system` no se pueden editar ni borrar por `DataAccess` (CRUD genérico, API, borrado masivo), el usuario no admite contraseña, bandera de administrador, equipos ni roles, el rol no se puede asignar a una persona (pantalla de usuario y gateway), y los permisos del rol no se editan desde las pantallas de permisos. Un Sistema al que le quitaran permisos cambiaría en silencio lo que pueden hacer todas las reglas. La API traduce la excepción a 403.
- **Menú:** fila nueva en `seed_demo.sql` y migración `83-reglas-automaticas-pantalla.sql`.

**Hallazgo fuera de alcance, sin tocar:** 46 archivos del proyecto importan `Symfony\Component\Security\Csrf\Exception\InvalidCsrfTokenException`, una clase que **no existe** (la real está en `Symfony\Component\Security\Core\Exception`). Con un token CSRF inválido esos controladores fallan con "class not found" en vez de un 403: igual rechazan la petición, pero con un error 500. Los controladores nuevos usan la clase correcta.

**Verificado:** 7 tests de integración de la protección (`SystemRecordsProtectionTest`; desactivar el chequeo de `DataAccess` hace fallar uno) y 11 de las pantallas (`AutomationScreensTest`, manejando los controladores con peticiones reales: renderizado de lista, formulario y ejecuciones, crear, editar, rechazo con problemas y JSON inválido, CSRF, activar y desactivar, borrar, filtro y reintento). Suite de integración completa: 258 pruebas, los mismos 2 errores y 7 fallos de la línea base; suite unitaria 344 OK; `deptrac` 0; `lint:container` OK; `lint:twig` OK.

**Sin verificar:** cómo se ven las pantallas en el navegador, y la migración de menú sobre una base existente.
