# 41 — Contraseña y equipos de usuario desde la UI (B001, parcial)

## Pedido

B001 en `ESTADO.md`: "Alta y gestión de equipos desde UI (hoy solo consola:
`xplaya:user:set-password`/`set-admin`)". Alcance acordado con Cristian
antes de construir:

- Cubrir **contraseña** y **equipos** desde la UI. El toggle de "es
  administrador" queda **fuera de esta ronda a propósito** — sigue siendo
  solo por consola (`xplaya:user:set-admin`), por ser el permiso más
  sensible del sistema.
- **Integrado** en las pantallas ya existentes `/entities/User/new` y
  `/entities/User/{id}/edit` — no una pantalla aparte tipo
  `/admin/usuarios`.

## Por qué esto no es un fix chico

User y Team ya tienen CRUD genérico completo (`/entities/User`,
`/entities/Team` — listado, alta, edición, detalle) desde antes de esta
ronda, para los campos `Standard`: `name`, `email`, `userType`,
`isActive`. Lo que faltaba son dos campos que el CRUD genérico **nunca
puede tocar, por diseño**:

- `passwordHash` es `FieldVisibility::Internal` — igual que
  `User.isAdmin`, declarado así a propósito para que ningún rol pueda
  exponerlo por `role_permission_field` ni que `EntityFormFields`/
  `_form_fields.html.twig` lo rendericen jamás. `xplaya:user:set-password`
  es hoy el único escritor.
- Los equipos de un **usuario** (a qué equipo pertenece, para el motor de
  permisos) viven en `xplaya_user_team` — una tabla completamente
  distinta de `xplaya_entity_team` (a qué equipo(s) pertenece un
  **registro de negocio**, ver docs/40). `UserDefinition` declara la
  relación `teams` (`ManyToMany`, `viaTable: 'user_team'`) desde antes de
  esta ronda, y de hecho **ya se podía leer** de forma genérica
  (`DataAccess::relate('User', $id, 'teams', ...)` → `relateViaJunction()`
  ya resuelve `user_id`/`team_id` correctamente vía
  `junctionColumnFor()`). Pero **nada podía escribirla**:
  `DataAccess::resolveTeams()` rechaza de plano un payload `teams` para
  cualquier entidad con `supportsTeamScope === false` — y `User` es
  exactamente esa (`supportsTeamScope` gobierna equipos de negocio, no
  membresía). `EntityRelationAttachController` tampoco sirve: excluye
  `ManyToMany` a propósito. Hacía falta un escritor nuevo, dedicado.

## Qué se hizo

**Escritura nueva, mínima:** `HumanUserGatewayInterface::replaceUserTeams()`
(implementada en `HumanUserGateway`, PDO plano, misma casa que
`updatePasswordHash()`/`setAdmin()` — el gateway que ya es "el único lugar
que lee o escribe el lado humano de `xplaya_user`"). Mismo patrón
borrar-lo-no-pedido-más-upsert-selectivo que
`DbalEntityGateway::replaceTeams()` ya usa para `entity_team`, adaptado a
PDO plano y a `user_team`, dentro de una transacción propia (dos
sentencias, no una — un fallo a mitad de camino no debe dejar equipos a
medio reemplazar).

**Wiring en las pantallas existentes**, no pantallas nuevas:
`EntityCreatePageController` y `EntityEditPageController` ahora inyectan
`HumanUserGatewayInterface`, `UserPasswordHasherInterface` y
`AuthorizationCheckerInterface`, y comparten (cada uno con su propia copia
privada, mismo criterio que ya usan para `assignableUsers()`/
`relationLabels()`) un método `applyUserExtras()`:

- Contraseña: si se envió algo en `_password`, y el usuario es
  `userType === 'regular'` (los `service` se autentican con token de API,
  reusan la misma columna `password_hash` como verificador de token —
  escribirla acá los rompería), se hashea con el mismo
  `UserPasswordHasherInterface` que `SetHumanPasswordCommand` ya usa
  (`hashPassword()` solo lee la clase del objeto pasado, nunca su
  contraseña — de ahí el `XplayaUser` descartable) y se llama a
  `updatePasswordHash()`.
- Equipos: siempre se reemplaza por la lista completa que trajo el
  formulario (`replaceUserTeams($id, $teamIds)`) — mismo contrato
  todo-o-nada que `EntityTeamsController` ya usa para `entity_team`
  (docs/40): los chips ya muestran la membresía actual al abrir el
  formulario, así que enviarlo siempre significa "esta es la lista
  entera ahora", nunca "agregar a lo que había".

**Permiso: `ROLE_ADMIN`, explícito y propio — no el ACL genérico de
`User`.** Que un rol tenga o no `role_permission_field` sobre `User` es
un dato de seed (hoy solo `role-admin` lo tiene), no una guardia de
código sobre esta ruta de escritura nueva, que además pasa por un gateway
y una tabla completamente distintos de los que ese ACL gobierna. Por eso
`applyUserExtras()` exige `AuthorizationCheckerInterface::isGranted('ROLE_ADMIN')`
él mismo, tirando `AccessDeniedException` si no — mismo rol que ya usan
las pantallas `/admin/schema/*`, en vez de inventar un tercer criterio.
La sección "Usuario" del formulario también se oculta en Twig
(`is_granted('ROLE_ADMIN')`) para quien no es admin, pero eso es
cosmético — el chequeo real, el único que importa, es el del controlador.

**El sentinel `_userExtrasPresent`.** La sección de contraseña/equipos
vive dentro del MISMO `<form>` que el resto del alta/edición de `User`
(pedido explícito: "integrado", no una pantalla aparte) — pero el diff de
cambios de `EntityEditPageController` (`onlyActualChanges()`) no sabe
nada de estos dos campos, y los equipos se reemplazan siempre por la
lista completa del formulario. Sin una forma de distinguir "esta sección
se envió, con 0 equipos marcados" de "esta sección ni siquiera se
renderizó", cualquier edición de un `User` por alguien sin la sección
visible se interpretaría como "vaciar los equipos". El campo oculto
`_userExtrasPresent` (dentro de `_user_extra_fields.html.twig`, el mismo
parcial que insertan `new.html.twig`/`edit.html.twig`) resuelve
exactamente eso: el controlador solo llama a `applyUserExtras()` si ese
campo vino en el POST, lo que solo puede pasar si la sección se
renderizó — y si se renderizó, ya pasó el chequeo `is_granted` de Twig
(aunque, otra vez, la guardia real sigue siendo la del controlador, por
si alguien arma el POST a mano).

**Sin transacción compartida entre las tres escrituras.** Crear/editar el
`User` (`DataAccess::create()`/`update()`, DBAL) y tocar contraseña/equipos
(`HumanUserGateway`, PDO plano) son gateways y conexiones distintas — no
hay forma barata de envolver los tres en una sola transacción sin tocar
la plomería de conexiones del proyecto entero. Si el alta/edición del
`User` en sí falla después de haber aplicado contraseña/equipos (o
viceversa), el registro queda con esas dos cosas aplicadas y el resto no
— mismo nivel de atomicidad "por concern, no todo-o-nada" que
`EntityRelationAttachController` ya acepta para adjuntar varios
registros a la vez.

## Qué queda fuera, a propósito

- **"Es administrador" sigue siendo solo consola** (`xplaya:user:set-admin`) —
  decisión explícita de Cristian, no un olvido.
- Sin cambio de contraseña **por el propio usuario** ("cambiar mi
  contraseña") — B001 es gestión por un admin sobre CUALQUIER usuario,
  no autoservicio. Quedaría, si se pide, como una ronda aparte con su
  propio endpoint (sin `ROLE_ADMIN`, pero exigiendo la contraseña actual).
- Sin validación de fuerza/política de contraseña — mismo nivel que
  `SetHumanPasswordCommand` (que solo exige no-vacía y que las dos
  confirmaciones coincidan; acá ni siquiera hay confirmación, es un solo
  campo, igual que el resto de los campos de estas pantallas).

## Qué falta para probarlo

`php -l` en los cuatro PHP tocados, balance de tags Twig en los tres
templates, y el barrido de `docs/NN` fuera de `.md` — no se corrió
`phpunit`/`deptrac` real ni se probó en el navegador. Antes de darlo por
probado hace falta, como admin: crear un usuario nuevo con contraseña y
uno o más equipos desde `/entities/User/new`, confirmar que puede iniciar
sesión con esa contraseña; editar un usuario existente cambiándole solo
los equipos (sin tocar contraseña) y confirmar que la contraseña anterior
sigue funcionando; confirmar que un usuario `service` no puede recibir
contraseña por acá (debe verse el aviso, sin tocar `password_hash`); y
confirmar que sin `ROLE_ADMIN` la sección ni siquiera aparece.
