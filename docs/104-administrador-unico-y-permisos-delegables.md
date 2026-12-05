# 104 — Un solo administrador y permisos delegables

## El problema

Había dos "administradores" que no se hablaban:

- `User.isAdmin` → `ROLE_ADMIN` de Symfony: abre las pantallas de `/admin/`.
- El rol `role-admin` (`grantsFullEntityAccess`): da acceso a todos los datos.

Un usuario con uno solo veía la mitad del sistema. Además, cada puerta
decidía a mano "administrador o permiso" (`HelpAccess`, `RecordLockAccess`),
mientras que `export`, `print` y `dataPrivacy` no dejaban pasar ni al
administrador. Y todo `/admin/` era "o todo o nada": para que alguien editara
plantillas de impresión había que darle también esquema y permisos.

## La regla nueva

**El administrador de plataforma (`User.isAdmin`) tiene acceso a todo sin
necesitar ningún rol.** `role-admin` pasa a ser un rol más (útil para dar
"acceso completo a datos" a quien no es administrador).

### Cómo lo resuelve el motor

`UserContext::$isPlatformAdmin` (último parámetro del constructor, `false` por
defecto) lo llena `UserContextFactory` desde `XplayaUserInterface::isXplayaPlatformAdmin()`.
Una credencial de servicio nunca es administradora.

| Pieza | Para el administrador |
|---|---|
| `ScopeResolver::resolve()` | alcance "todos" en toda entidad y acción |
| `ScopeResolver::rolesWithAccessToRow()` | devuelve el rol ficticio `UserContext::PLATFORM_ADMIN_ROLE` |
| `FieldSecurity` | todos los campos de seguridad, sin mirar excepciones por rol |
| `GlobalPermissionResolver::resolve()` | el valor más amplio de cada permiso global |

Lo que **no** cambia, a propósito:

- Un **registro bloqueado** se desbloquea primero; solo el actor Sistema lo salta.
- Un campo de **solo lectura fijo** (`FieldDefinition::$readOnly`) y los campos
  `Internal` (`passwordHash`, `isAdmin`) siguen cerrados. La regla de negocio
  pesa más que el privilegio.

## Una sola regla para los permisos globales (D)

Como el resolvedor ya cubre al administrador, `HelpAccess` y `RecordLockAccess`
dejan de preguntar `ROLE_ADMIN` aparte: llaman solo a `grants()`. `export`,
`print`, `dataPrivacy` y `assignment` ya pasaban por ahí, así que el
administrador entra sin que se le dé nada.

La pantalla de roles solo ofrece los permisos que alguna función consulta
(`isEnforced()`); `user`, `massUpdate`, `groupEmailAccount`,
`followerManagement` y `message` quedan declarados pero ocultos, y guardar
los permisos globales no los toca.

## Administración delegable por áreas (C)

`Security/GlobalPermissionVoter` traduce `xplaya.<permiso>` a un permiso
global: `#[IsGranted('xplaya.printTemplateManage')]`.

| Permiso | Pantallas |
|---|---|
| `printTemplateManage` | plantillas de impresión (4 controladores) |
| `automationManage` | Automations y sus ejecuciones (6) |
| `menuManage` | menú de navegación (8) |

El administrador pasa por todos. **Siguen solo para administradores**
(`ROLE_ADMIN`): esquema, permisos, configuración general, Setup IA y asignar
el privilegio de administrador — dan escalada de privilegios.

En el menú, un ítem "solo administradores" cuya ruta es una de las tres
anteriores también se le muestra a quien tiene el permiso
(`MenuBuilder::ROUTE_PERMISSIONS`).

## Asignar el privilegio desde la interfaz (B)

La sección "Usuario" del formulario de User (solo visible para un
administrador) gana la casilla **Administrador**
(`Http/UserAdminAssignment`). El servidor rechaza:

- marcar como administrador a un usuario que no es de tipo "Regular";
- quitarte a ti mismo el privilegio;
- quitárselo al último administrador.

`xplaya:user:set-admin` sigue existiendo como puerta de emergencia.

## Sin cambio de esquema

`role_permission_global.permission` es `VARCHAR`, así que los tres permisos
nuevos no necesitan migración. No hay `.sql` en `database/migraciones/`.

## Efecto a tener presente

Un usuario con `isAdmin` y sin roles ahora **ve y edita todos los datos**
(antes solo abría `/admin/`). Quien tiene `role-admin` sin `isAdmin` no cambia.

## Pruebas

`backend/tests/Integration/PlatformAdminTest.php`: administrador sin roles lee
y escribe todo; sin la bandera no alcanza nada; tiene todos los permisos
globales; una credencial de servicio nunca lo es; no salta un bloqueo ni un
campo de solo lectura; salvaguardas de la casilla; el voter abre cada área al
rol que tiene el permiso.
