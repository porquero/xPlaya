# 93 · Preparar xPlaya para tareas y alertas automáticas

## Para qué

Un cliente pidió reglas del tipo "un descuento sobre el 10% necesita
aprobación" y "avisar cuando el stock baje del mínimo". Esas reglas concretas
las armará Setup IA más adelante. Lo que se hizo aquí es dejar al motor
genérico capaz de expresarlas, sin llevar ninguna regla del cliente adentro.
El cron queda para después.

La idea de fondo: una **tarea** centraliza todo aviso que pide una acción de
quien lo recibe. Crear la tarea y responderla son dos pasos independientes;
el segundo puede no ocurrir nunca. Cada respuesta dispara su propia regla.

## Qué se construyó (esta ronda)

1. **`lookup()` en las reglas.** Antes solo existía en el valor por defecto de
   un campo. Ahora una condición o una asignación puede hacer
   `lookup('Parameter', {code: 'x'}, 'value')`. El tercer argumento
   (opcional) devuelve ese campo del registro encontrado en vez de su id. En
   una regla lee como el actor Sistema; en un valor por defecto, como la
   persona que guarda. En una regla un error de nombre falla; en un valor por
   defecto sigue siendo `null`, para no impedir guardar.
   `Access/Automation/RecordLookup.php`.
2. **Entidad `Parameter`** (`code`, `value`, `name`, `detail`), sembrada como
   `Moneda`, editable por defecto, sin alcance propio ni de equipo. Guarda lo
   que el administrador cambia sin tocar la regla. Migración
   `database/migraciones/93-preparar-tareas-y-alertas-automaticas.sql`.
3. **Reglas sobre el registro de origen.** La relación `linkParent` (`parent`
   de `Task`) ahora se puede usar en `updateRecord`, `adjustField` y
   `forEachRelated`. Como el origen puede ser de cualquier entidad, la acción
   lleva `entity`; con otro tipo de origen cuenta como vacío (falla, o se
   omite con `ifMissing: skip`). Así una regla sobre `Task` puede actualizar
   la venta que la originó.
4. **`uniqueBy` en `createRecord`.** Lista de campos que la propia acción
   llena. Si ya hay un registro con esos mismos valores, no se crea nada y no
   hay error. `as` queda apuntando al registro que ya existía. Un valor vacío
   en la lista no se compara y el registro se crea. Para tareas el criterio
   natural es acción + usuario asignado + id del registro de origen, que
   permite varias tareas sobre el mismo registro si son de acciones distintas.

5. **`uniqueWhileEmpty` en `createRecord`.** Junto con `uniqueBy`: el registro
   existente solo cuenta como duplicado mientras esos campos sigan vacíos.
   Para tareas: `uniqueBy: [caseCode, assignedUserId, parentId]` y
   `uniqueWhileEmpty: [response]`. Una tarea ya respondida deja de bloquear
   una nueva del mismo caso.
6. **Botones de acción.** Un campo Lista con `actionsTarget` (columna
   `field_definition.actions_target`, `FieldDefinition::$actionsTarget`) es una
   paleta: su valor es la lista, separada por comas, de las acciones que ese
   registro ofrece, tomadas del catálogo del campo (con etiqueta y color).
   `actionsTarget` nombra el campo de texto donde se guarda la elegida.
   - El detalle dibuja los botones (`EntityActionAnswerController`, POST
     `/entities/{type}/{id}/answer`) y, ya respondida, la respuesta.
   - `DataAccess::assertActionResponse()` rechaza una respuesta que no sea una
     de las ofrecidas y un segundo cambio de respuesta
     (`InvalidActionResponseException`, 422 en la API). Vale igual para la
     pantalla, la API y las reglas.
   - Una regla escribe la lista como `["approve", "reject"]`; el parser
     acepta listas de textos solo para estos campos.
   - El formulario de alta/edición no muestra ni la paleta ni su respuesta.
   - `SchemaSynchronizer::setFieldActionsTarget()` la configura; todavía no hay
     pantalla ni operación de Setup IA para hacerlo (queda sembrada en `Task`).
7. **Campos sembrados en `Task`** (`schema.sql`, migración 93): `caseCode`,   `actions` (con el catálogo Aprobar, Rechazar, Enterado, Ejecutar) y
   `response`. Task queda abierta a personalización.

## Cómo se arma el flujo de aprobación

1. Regla sobre la entidad de origen: crea una tarea con `caseCode`,   `actions: ["approve", "reject"]`, el usuario asignado y el origen
   (`parentType`/`parentId`), con `uniqueBy` y `uniqueWhileEmpty`.
2. La persona elige un botón: se guarda `response`.
3. Una regla sobre `Task` (`afterUpdate`, `response` cambió y `caseCode` igual al
   caso) actualiza el registro de origen con `relation: "parent"`.

## Ejemplos de instrucciones para Setup IA

Texto para pegar en la pantalla de Setup IA. Todos usan la tarea con botones
(patrón de dos reglas) y piden un aprobador distinto de quien hace el cambio,
que el plan toma de `Parameter`. Antes de ejecutar el plan, crea en
`/entities/Parameter` el registro que el plan indique en sus supuestos, con
el id del usuario aprobador en `value`.

1. **Aprobar un cambio de un campo Sí/No**

   > La entidad Contact tiene un campo tipo check llamado 'cliente'. Crea una
   > regla automática para que, cuando un usuario marque ese check como
   > verdadero, se cree una tarea para que el cambio sea aceptado por otro
   > usuario. Hasta que se apruebe, el campo debe quedar sin marcar.

2. **Aprobar un descuento alto**

   > En la entidad Pedido, si el campo 'descuento' queda sobre 10, crea una
   > tarea con los botones Aprobar y Rechazar para otro usuario. Si el
   > descuento se aprueba, el pedido debe pasar al estado 'aprobado'. Si se
   > rechaza, el descuento vuelve a 0 y se deja un comentario en el historial
   > del pedido.

3. **Solo avisar (sin aprobar)**

   > Cuando se cree un Pedido con total mayor a 1.000.000, crea una tarea con
   > el botón Enterado para otro usuario, asociada al pedido. No necesita
   > cambiar nada en el pedido al responderla.

Qué debería devolver el plan: en el 1, dos reglas (una sobre Contact y otra
sobre Task) y un supuesto que pide crear el registro de `Parameter` del
aprobador; en el 2, lo mismo más una tercera regla sobre Task que, al
responder `reject`, restaura el descuento y comenta (el rechazo no tiene regla
propia por defecto, así que el requerimiento lo pide explícito); en el 3, una
sola regla, porque no hay nada que aplicar al responder. Si el plan trae un
campo de estado nuevo, una entidad de aprobaciones o `setFieldActions` sobre
Task, la instrucción no quedó clara o el contexto de Setup IA falla: revísalo.

## Qué NO se tocó, y por qué

- **Origen de la tarea:** ya lo dicen `parentType` y `parentId`; no hace falta
  un campo nuevo.
- **Quién puede responder:** lo resuelven los permisos normales de `Task`
  (propio, equipo, campo); no hay mecanismo nuevo.
- **Cron**: fuera de alcance.

## Qué probar

`backend/tests/Unit/Access/Automation/AutomationApprovalTasksTest.php`
(parámetro leído en una condición, nombre inexistente que falla, tarea creada
una sola vez, casos distintos que no se bloquean, alias hacia el existente,
valor vacío, regla sobre la tarea que actualiza el origen, origen de otro
tipo).

## Nombres en inglés (corrección)

El esquema principal va en inglés (CLAUDE.md, "Idiomas"). La primera versión
de esta ronda sembró identificadores en español; quedaron así:

| Antes | Ahora |
|---|---|
| entidad `Parametro` (`xplaya_parametro`, `clave`, `valor`) | `Parameter` (`xplaya_parameter`, `code`, `value`) |
| `Task.caso` | `Task.caseCode` (columna `case_code`) |
| `Task.acciones` | `Task.actions` |
| `Task.respuesta` | `Task.response` |
| valores `aprobar`/`rechazar`/`enterado`/`ejecutar` | `approve`/`reject`/`acknowledge`/`execute` (las etiquetas siguen en español) |

`database/migraciones/93-renombrar-a-ingles.sql` trae a este estado una base
que ya corrió la primera versión del 93; una instalación nueva o una que aún
no corrió el 93 no lo necesita.
