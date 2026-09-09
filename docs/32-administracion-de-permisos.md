---
title: Pantalla de administración de permisos (B002)
fecha: 2026-09-09
estado: implementado, sin commitear
---

# 0. Qué pide B002

`ESTADO.md`: "Pantalla de administración: matriz entidad/acción/alcance por rol, excepciones de
campo, permisos globales — docs/22 §6". Desde docs/22, un rol con `grantsFullEntityAccess` recibe
acceso completo automático a una entidad nueva, pero cualquier otro ajuste de permisos — dar acceso
`team` a un rol puntual, restringir un campo sensible para un rol, prender un permiso global — seguía
siendo `INSERT`/`UPDATE` a mano sobre `xplaya_role_permission`, `xplaya_role_permission_field` y
`xplaya_role_permission_global`. Esta ronda construye las tres pantallas que faltaban, sobre el mismo
motor de los tres ejes (docs/05, docs/08, docs/09) — ninguno de los tres cambia de comportamiento,
solo dejan de necesitar SQL a mano para administrarse.

Alcance deliberadamente acotado a lo que B002 pide: administrar permisos de roles YA existentes. Alta
de roles nuevos sigue siendo el CRUD genérico de `Role` (docs/22 §1, link "Nuevo rol" desde la
pantalla nueva); no hay una vista "qué puede hacer este usuario" que combine sus varios roles (eso
requeriría reimplementar la unión de `ScopeResolver` fuera del motor, ver docs/00 regla 3); y no hay
arreglo retroactivo para roles que ya quedaron con permisos incompletos (mismo criterio que docs/22 y
docs/23 tomaron para entidades).

# 1. Un puerto nuevo, deliberadamente separado de `PermissionGatewayInterface`

`Access/Contract/RolePermissionAdminGatewayInterface.php` + su implementación PDO
`Infrastructure/Persistence/RolePermissionAdminGateway.php`. No reutiliza `PermissionGatewayInterface`
(docs/05) a propósito: ese puerto es de solo lectura, para `ScopeResolver`/`FieldSecurity` en tiempo
de REQUEST; este es de lectura/escritura, para las pantallas `/admin/permissions` en tiempo de
ADMINISTRACIÓN — la misma separación que `DefaultRolePermissionGatewayInterface` (docs/22) ya traza
para el alta automática al crear una entidad. `xplaya_role` se lee acá también, nunca a través de
`DataAccess`, por el mismo motivo que la administración de esquema/menú/etiquetas se salta el ACL de
fila (docs/17): gatear "quién administra los permisos de todos los roles" por el ACL del ACTOR sobre
la entidad `Role` haría posible que un administrador mal configurado se bloquee a sí mismo la única
pantalla que podría arreglarlo. `#[IsGranted('ROLE_ADMIN')]` en los controladores es el único portón,
igual que el resto de `/admin/`.

Nueva entrada en `ConnectionIsolationPass::ALLOWED` para `RolePermissionAdminGateway` — mismo criterio
que `SchemaGateway`/`RelationGateway`/`PdoMenuGateway`: cuatro tablas sin `EntityDefinition` detrás
(`role_permission`, `role_permission_field`, `role_permission_global`, y `role` leído por fuera de
`DataAccess`), así que nada más puede escribirlas.

Ninguna de las tres tablas de escritura tiene `deleted` en su UNIQUE KEY (docs/02, misma forma que las
tablas puente `user_role`/`account_contact`) — así que cada "guardar" es
`INSERT ... ON DUPLICATE KEY UPDATE`, que revive correctamente una fila borrada lógicamente en vez de
chocar con ella. `setEntityPermission()` nunca borra — un `access_level='no'` es indistinguible de
"sin fila" (regla 4), así que quitar un permiso de entidad es simplemente guardar `'no'`, no una
operación de borrado separada.

# 2. `Admin/PermissionAdministrator` — la lógica de negocio

Mismo molde que `SchemaSynchronizer` (docs/10 §7): cero imports de Symfony (regla 13), solo sus
propias interfaces de `Access/Contract`. Toda validación que de otro modo aparecería como un error SQL
crudo pasa acá, en PHP, antes de que el gateway corra una sola sentencia — el gateway confía
completamente en quien lo llama, igual que `SchemaGateway` confía en `SchemaSynchronizer`.

**La matriz** (`entityPermissionMatrix()`/`saveEntityPermissionMatrix()`): toma cada entidad
registrada de `EntityMetaProviderInterface::all()` (código y creadas por el Entity Manager, ordenadas
alfabéticamente) y arma sus 4 acciones — una fila sin permiso en `xplaya_role_permission` se completa
con `AccessLevel::No`, que se comporta exactamente igual que "sin establecer" (regla 4), así que la
matriz siempre está completa aunque el rol nunca se haya tocado. Al guardar, `own`/`team` se
rechazan para una entidad que no soporta ese alcance (`EntityMeta::supportsOwnScope`/
`supportsTeamScope` — mismo criterio que ya usa el `<select>` de docs/22 para no ofrecer una opción
que el motor va a rechazar). La validación es en dos pasadas — primero se valida el envío COMPLETO,
después se escribe — porque este codebase no usa transacciones PDO en ningún lado (la nota de DDL de
docs/10 §5 es el precedente más cercano); sin las dos pasadas, una celda inválida a mitad de una
matriz grande dejaría permisos a medio guardar.

**Excepciones de campo** (`fieldExceptionRows()`/`setFieldException()`/`removeFieldException()`): una
fila por cada campo *securable* de la entidad (`EntityMeta::securableFields()`, docs/08 §1 — System/
Internal/Deprecated quedan afuera, nunca son configurables por rol). `exception: null` significa
heredado del permiso de la entidad, no denegado — la tabla guarda solo EXCEPCIONES (regla 4).
`setFieldException()` valida el CHECK constraint de `database/schema.sql`
(`can_edit=0 OR can_read=1`) en PHP antes de escribir, para que nunca dependa de que MariaDB lo
rechace — la UI de radios de 4 estados (§3) hace, además, imposible construir la combinación inválida
desde el navegador.

**Permisos globales** (`globalPermissions()`/`setGlobalPermission()`/`removeGlobalPermission()`): un
permiso ausente significa "sin establecer", que no concede nada — a diferencia de un campo, un
permiso global no tiene un padre del que heredar (regla 4, docs/09). `setGlobalPermission()` valida el
valor contra `GlobalPermission::allowedValues()` antes de escribir — un booleano (`DataPrivacy`,
`Export`, ...) nunca acepta `'team'`, y un permiso con alcance (`Assignment`, `User`, `Message`) nunca
acepta `'yes'`.

# 3. Las pantallas

**`GET /admin/permissions`** (`PermissionOverviewPageController`, ruta
`xplaya_admin_permissions_list`) — tabla de roles con nombre, descripción, badges de
`grantsFullEntityAccess`/`isSynthetic`, y un link "Nuevo rol" hacia el CRUD genérico de `Role`
(docs/22 §1) en vez de duplicar sus campos acá.

**`GET /admin/permissions/roles/{role}`** (`PermissionRolePageController`, ruta
`xplaya_admin_permissions_role`) — dos formularios independientes en la misma página:

- La matriz: una fila por entidad, un `<select>` por acción (`PermissionMatrixSaveController`, POST
  `/admin/permissions/roles/{role}/matrix`), con las opciones de alcance filtradas por
  `supportsOwnScope`/`supportsTeamScope` de esa entidad — el mismo criterio de docs/22 aplicado acá.
  Cada fila tiene además un link "Excepciones de campo" hacia la pantalla de §3.3.
- Los permisos globales: una fila por `GlobalPermission::cases()`, un `<select>` con "Sin establecer"
  más los valores permitidos de esa permission (`PermissionGlobalSaveController`, POST
  `/admin/permissions/roles/{role}/global`), y un badge "aplicado"/"sin implementar aún" según
  `GlobalPermission::isEnforced()` — para no sugerir que fijar `export` o `massUpdate` ya tiene efecto
  cuando el motor todavía no los mira (docs/09).

**`GET/POST /admin/permissions/roles/{role}/entities/{entity}/fields`**
(`PermissionFieldExceptionsPageController`, ruta `xplaya_admin_permissions_role_fields`) — una fila
por campo securable, 4 radios mutuamente excluyentes por fila (Hereda / Sin acceso / Solo lectura /
Lectura y edición) que comparten `name="field[{{ field }}]"`. "Hereda" es
`removeFieldException()` (vuelve a heredar del permiso de entidad); las otras tres son
`setFieldException()` con la combinación `canRead`/`canEdit` correspondiente — la cuarta combinación
(`canRead=false, canEdit=true`) no tiene radio, así que el navegador no puede enviarla nunca.

Los tres POST llevan su propio token CSRF (`xplaya_admin_permissions_role_matrix`,
`_role_global`, `_role_fields`) y redirigen de vuelta a la misma pantalla con un flash de error si
`PermissionAdministrator` rechaza el envío — nada de excepciones sin capturar llegando al usuario.

# 4. Menú y test de navegación

Nueva entrada "Permisos" en el grupo "Administración" de `database/seed_demo.sql`
(`xplaya_menu_item`, después de "Menú"), apuntando a `xplaya_admin_permissions_list` — mismo patrón
que las entradas de docs/27/docs/28. Ningún `xplaya_label` nuevo: los otros tres items de ese mismo
grupo (`Admin.entities`, `Admin.menu`, y el propio `Admin.nav`) tampoco tienen fila en `xplaya_label`
y caen al `label_default` sembrado en el propio `menu_item` (docs/27) — agregar una traducción para
"Permisos" y no para sus vecinos habría sido inconsistente sin que nadie lo pidiera.

Esa entrada nueva cambia la composición esperada del grupo "Administración", así que
`backend/tests/Integration/MenuAdministrationTest.php` necesitó 3 actualizaciones de aserciones (las
mismas 3 que ya habían cambiado en las rondas de docs/27 y docs/28 por el mismo motivo) para seguir
describiendo el árbol real en vez de uno desactualizado.

# 5. Verificación

`backend/tests/Integration/PermissionAdministrationTest.php` (nuevo) ejercita
`PermissionAdministrator` contra una base real, a través del contenedor real (mismo patrón de
`reloadFixtures()` que `SchemaSynchronizerTest`/`FieldTypeChangeTest`/`MenuAdministrationTest`):
matriz completa por defecto, guardado y sobre-escritura sin duplicar, rechazo de alcance no soportado
y de entidad desconocida, rechazo de la submission completa cuando una sola celda es inválida,
excepciones de campo (heredado por defecto, CHECK constraint, campo no securable), permisos globales
(vacío por defecto, valor fuera de dominio), y en los dos casos de borrado lógico — excepción de campo
y permiso global — que quitar y volver a fijar el mismo valor revive la fila existente en vez de
duplicarla. Requirió un alias nuevo, `public: true`, en `backend/config/packages/test/services.yaml`
(`test.xplaya.permission_administrator`) — mismo motivo que `test.xplaya.schema_synchronizer` ya
existente ahí: `PermissionAdministrator` es una clase concreta y privada en dev/producción, y un test
no puede pedirla sin un alias así. No hizo falta un alias para el gateway — el test verifica el
resultado de las escrituras con la conexión DBAL de solo lectura que ya expone
`test.xplaya.connection`, nunca con el gateway PDO directamente.

No se pudo correr `phpunit`/`deptrac` en el entorno donde se escribió esto (mismo límite que el resto
de esta sesión, ver docs/06) — falta que Cristian corra ambos y confirme en el navegador antes de
dar esto por terminado.

# 6. Lo que queda fuera

Sin cambios al motor de permisos en sí — `ScopeResolver`, `FieldSecurity` y el merge por unión de
roles (regla 3) son exactamente los mismos de antes de esta ronda; esto es administración, no motor.
Los 6 permisos globales que ninguna pantalla del motor mira todavía (`user`, `export`, `massUpdate`,
`groupEmailAccount`, `followerManagement`, `message`) ahora SÍ son configurables acá, pero el badge
"sin implementar aún" dice explícitamente que fijarlos todavía no cambia nada (siguen siendo B015).
Sin i18n en las pantallas nuevas — mismo hueco que el resto de `admin/schema/*` (B009). Sin una
vista "efectivo" que muestre, para un usuario puntual, el resultado ya fusionado de sus varios roles
— eso es un problema de `ScopeResolver`, no de esta pantalla.
