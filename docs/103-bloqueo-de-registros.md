# 103 — Bloqueo de registros

Estado: **implementado y con pruebas** (`RecordLockTest`). Falta aplicar la
migración 103 en la base real.

Pedido: es recurrente que, según el valor de un campo, un registro (o varios de
sus campos) deba dejar de poder modificarse. Hasta ahora había solo lectura por
campo (docs/87) y por relación, pero no un estado del registro entero. Este
cambio agrega un estado **bloqueado**: mientras está activo, ninguna persona
edita ni borra el registro. Se enciende y apaga desde Automations.

## Decisiones

- **Estado en tabla propia** (`xplaya_record_lock`, clave `entity_name` +
  `record_id`), no una columna por entidad: sirve igual para entidades de código
  y del Entity Manager, y no exige un `ALTER TABLE` por entidad. Desbloquear pone
  `is_locked = 0`; la fila no se borra (regla 9) y queda quién lo cambió último.
- **No es un campo ni un permiso.** El administrador no declara "campo de
  bloqueo": la condición que bloquea es la condición de la regla (por ejemplo
  `estado` `equals` `Cerrada`), que es donde ya se expresan las reglas por estado.
- **Dos acciones nuevas** en Automations: `lockRecord` y `unlockRecord`. Sin
  `relation` actúan sobre el registro de la regla; con `relation` (y `entity` si
  es `linkParent`), sobre los registros relacionados, igual que `updateRecord` y
  `addComment`. Aceptan `ifMissing: skip`.
- **El actor Sistema queda exento.** Es con quien corren las reglas: una regla que
  mantiene consistente un registro bloqueado (un total, un stock) debe poder
  seguir escribiendo, y el desbloqueo por regla también. Es el mismo criterio que
  ya aplica a los campos de solo lectura. Consecuencia: el bloqueo frena a las
  personas y a la API, no a las reglas.
- **Qué frena:** `DataAccess::update()`, `delete()` y `adjustNumeric()` lanzan
  `RecordLockedException` (extiende `AccessException`; en la API es 422, porque
  es una regla de estado y no un permiso). Las acciones masivas ya recorren
  registro por registro, así que cuentan el bloqueado como "no se pudo".
- **Cambiar el bloqueo** (`DataAccess::setLocked()`) exige permiso de edición
  sobre la fila, pero no lo frena el propio bloqueo (si no, no se podría desbloquear).
- **Alcance deliberado:** vincular o quitar registros relacionados (adjuntar a un
  padre bloqueado) no se bloquea todavía; solo edición y borrado del registro.

## Interfaz

- Detalle: aviso "Este registro está bloqueado…" y se ocultan Editar y Eliminar.
- Editar: si el registro está bloqueado, redirige al detalle con un mensaje.
- Listado: candado junto al nombre de los registros bloqueados.
- Editor de reglas: botones `lockRecord`/`unlockRecord` (propio y relacionado) y
  nodos en el diagrama. El prompt de Setup IA conoce las dos acciones.

## Dónde está

`Access/Contract/RecordLockGatewayInterface.php`,
`Infrastructure/Persistence/PdoRecordLockGateway.php`,
`Access/Exception/RecordLockedException.php`, `Access/DataAccess.php`
(`isLocked`, `lockedIds`, `setLocked`, `assertNotLocked`),
`Access/Automation/{ActionType,AutomationRuleParser,AutomationRuleValidator,ActionRunner}.php`,
`database/migraciones/103-bloqueo-de-registros.sql`.

## Probarlo

Aplicar la migración 103. Crear una regla `afterUpdate` con la condición
`estado` `equals` `Cerrada` y la acción `{"type": "lockRecord"}`, y otra con
`unlockRecord` para el estado que reabre. Cerrar un registro y comprobar que no
se puede editar ni borrar.

## Bloquear y desbloquear a mano (permiso global `lockRecord`)

Además de las acciones `lockRecord`/`unlockRecord` de Automations, se puede bloquear o
desbloquear a mano desde la pantalla. Lo permite el permiso global **`lockRecord`**
(se da por rol en `/admin/permissions/roles/{rol}`, "Bloquear y desbloquear registros"),
o ser administrador (`isAdmin`/`ROLE_ADMIN`), igual que `helpManage`. Así se puede dar
esta capacidad a otro tipo de usuario sin entregarle `role-admin` y todos sus permisos.

- **Detalle**: botón "Bloquear"/"Desbloquear" junto a "Editar"/"Eliminar"
  (`Http/Controller/EntityLockController.php`, `POST /entities/{type}/{id}/lock/{lock|unlock}`).
- **Listado**: "Bloquear seleccionados"/"Desbloquear seleccionados" en el menú de acciones
  masivas (`Http/Controller/EntityBulkLockPageController.php`,
  `POST /entities/{type}/bulk-lock/{lock|unlock}`), id por id y sin frenar el lote por uno que falle.
- La pregunta "¿puede?" vive en `Http/RecordLockAccess.php`; los controladores la repiten en el
  servidor, ocultar el botón es solo comodidad.

Además hace falta poder editar ese registro (`DataAccess::setLocked()` lo exige). El permiso
no se siembra en ningún rol: se activa por configuración. Las acciones de Automations no
dependen de él (corren como Sistema). No hay cambio de esquema.
