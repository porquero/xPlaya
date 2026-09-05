# 17 — Entity Manager real: administración de esquema

Corrección de alcance sobre docs/14, planteada por Cristian: docs/14 es el
CRUD de **registros** que cualquier usuario con permiso de fila/campo puede
hacer sobre una entidad ya definida (Account, Contact, Task). El "Entity
Manager" en el sentido que importa acá es otra cosa — la pantalla donde un
**administrador** define y modifica el esquema mismo: qué entidades
existen, qué campos tiene cada una. Hasta esta ronda, ese segundo
significado solo existía por consola (`xplaya:schema:create-entity`,
`xplaya:schema:add-field`, docs/10 §7) — cero UI. Esta ronda le pone una
pantalla web encima, sin tocar una línea de `SchemaSynchronizer`: los
controladores nuevos llaman a los mismos dos métodos que ya llaman esos
comandos, con las mismas validaciones.

## 1. El problema que había que resolver antes de escribir un controlador

Repasé el motor de permisos completo (`Access/Permission/*`, `UserContext`,
`XplayaVoter`) buscando cómo restringir esta pantalla a un administrador, y
no existe ningún concepto de eso. `GlobalPermission` (docs/09) es un rol
más — assignment, export, dataPrivacy — todo dentro de la matriz de Roles
que un usuario puede o no tener; nada ahí es "puede administrar el
esquema". `UserType` (Regular/Service) distingue humano de credencial de
API, un eje totalmente distinto.

Y no es casualidad: docs/10 §7 ya lo dejaba escrito — "sin UI que edite
entidades y sin nadie más llamando a esa API, gobernar
`entity_definition`/`field_definition` por Rol es una capa de permisos
protegiendo una puerta que nadie más usa". El día que apareciera esta
pantalla, había que decidir el mecanismo. Dos caminos:

- **Flag `isAdmin` en `User`** (el elegido): un booleano aparte, en la
  misma familia que `User.passwordHash` — `FieldVisibility::Internal`,
  nunca editable por el CRUD genérico así el actor tenga permiso "edit"
  sobre `User`. Se mapea a `ROLE_ADMIN` de Symfony, y las pantallas nuevas
  se protegen con `#[IsGranted('ROLE_ADMIN')]` — el mismo mecanismo nativo
  que ya usa `IS_AUTHENTICATED_FULLY` en docs/14, sin voter propio. Es
  como EspoCRM resuelve exactamente esto (`user.type = 'admin'`), separado
  a propósito del `user_type` de esta base (`regular`/`service`), que acá
  tiene un significado más angosto y preexistente (humano vs. credencial
  de servicio) — mezclarlo con privilegio de administrador hubiera sido
  forzar dos ejes distintos dentro de una sola columna ENUM.
- **Un `GlobalPermission` nuevo, otorgable por Rol** — descartado: ese
  catálogo está calcado 1:1 de la pestaña "Permissions" de un Rol en
  EspoCRM, que justamente NO incluye administración de esquema — Espo la
  resuelve aparte, con el flag de usuario. Meterlo ahí hubiera sido más
  indirecto (crear/editar un Rol y asignarlo) sin ganar nada a cambio.

## 2. Qué cambió para que `isAdmin` exista

- `database/schema.sql`: nueva columna `is_admin TINYINT(1) NOT NULL
  DEFAULT 0` en `xplaya_user`, al lado de `user_type`.
- `UserDefinition::fields()`: `FieldDefinition('isAdmin', 'is_admin',
  FieldType::Bool, FieldVisibility::Internal, nullable: false)`.
- `HumanUserGatewayInterface`/`HumanUserGateway`: `findActiveByEmail()`
  ahora trae `isAdmin`; método nuevo `setAdmin(string $userId, bool
  $isAdmin): void`.
- `XplayaUser`: constructor con `bool $isAdmin = false` (último parámetro,
  no rompe la llamada existente de `SetHumanPasswordCommand`);
  `getRoles()` agrega `ROLE_ADMIN` cuando corresponde.
- `HumanUserProvider::hydrate()`: pasa `$row['isAdmin']`.
- **`xplaya:user:set-admin <email> [--revoke]`** (comando nuevo, mismo
  patrón que `xplaya:user:set-password`): la única puerta para otorgar o
  revocar el privilegio — nunca un formulario, exactamente la misma razón
  por la que `passwordHash` tampoco pasa por ahí.

**Para instalaciones ya existentes** (la tuya), la columna no aparece sola
— corré esto una vez contra tu base antes de usar `xplaya:user:set-admin`:

```sql
ALTER TABLE xplaya_user
  ADD COLUMN is_admin TINYINT(1) NOT NULL DEFAULT 0 AFTER user_type;
```

Después, para volverte administrador:

```
php bin/console xplaya:user:set-admin camila.soto@example.com
```

## 3. `deptrac.yaml`: `Http` ahora puede depender de `Admin`

Los controladores nuevos llaman a `Admin\SchemaSynchronizer` — antes de
esta ronda, `Http` solo podía depender de `Access` y `Security` (el
comentario original de la capa `Admin`, de antes de que
`SchemaSynchronizer` existiera, ya avisaba: "la capa existe desde ahora
para que el día que aparezca [el Entity Manager] ya tenga sus límites
puestos"). Es el mismo salto que `Command` ya daba para los dos comandos
de consola (`Command: [Access, Security, Admin]`) — acá es el mismo
llamado, por HTTP en vez de consola. `Admin/SchemaSynchronizer` en sí no
cambió ni una línea, y sigue sin importar Symfony (regla 13) — el
controlador es lo que se para en el medio y sí lo importa, en `Http/`,
donde siempre se esperó que viviera ese acoplamiento.

Correr `backend/vendor/bin/deptrac analyse --config-file=deptrac.yaml`
(desde la raíz) para confirmar que la regla nueva es la única que cambió.

## 4. Pantallas y rutas nuevas

| Ruta | Método | Qué hace |
|---|---|---|
| `/admin/schema/entities` | GET | Lista todas las entidades vivas (`EntityMetaProviderInterface::all()` — combina las escritas a mano y las creadas por esta vía, igual que ya hacía `CompositeEntityMetaProvider`) |
| `/admin/schema/entities/new` | GET/POST | Crea una entidad — llama a `SchemaSynchronizer::createEntity()` |
| `/admin/schema/entities/{entity}` | GET | Todos los campos de una entidad, incluidos System/Internal/Deprecated — lo que el CRUD de registros (docs/14) nunca muestra |
| `/admin/schema/entities/{entity}/fields/new` | GET/POST | Agrega un campo — llama a `SchemaSynchronizer::addField()` |

Las cuatro protegidas con `#[IsGranted('ROLE_ADMIN')]`. `/entities/new`
lleva `priority: 10` — mismo motivo que en docs/14: sin eso, compite con
`/entities/{entity}` por el segmento "new".

El link "Administración" en el sidebar (`_app_layout.html.twig`) solo se
muestra con `is_granted('ROLE_ADMIN')` — un usuario sin el flag ni lo ve.

## 5. Qué NO entra en esta ronda

- ~~Agregar campos a una entidad definida en código~~ — resuelto en
  docs/18 (`SchemaSynchronizer::enableCustomization()` +
  `is_customizable`), sin necesidad de migrar `Account`/`Contact`/`Task`
  de `EntityRegistry` a `entity_definition`.
- **Cambio de tipo de un campo** (*expand and contract*, docs/10 §8):
  sigue por consola (`xplaya:schema:change-field-type`,
  `xplaya:schema:job-status`, `xplaya:schema:contract-field-type`).
  Decisión explícita de Cristian: es una pieza más grande (job en
  background, estado `pending/running/applied/failed`, confirmación
  manual de la contracción) que amerita su propia ronda de diseño de UI.
- Los formularios no validan nada del lado del cliente más allá de
  `required` en los campos obligatorios y una pista visual (JS opcional)
  de que el valor por defecto importa si el campo es NOT NULL — todas las
  reglas reales (nombre duplicado, tipo no soportado, NOT NULL sin
  default, verificación contra `information_schema`) las sigue imponiendo
  `SchemaSynchronizer`, nunca duplicadas en Twig.
- Sin edición ni borrado de una entidad o campo ya creado — `SchemaSynchronizer`
  tampoco los ofrece todavía (solo crear entidad, agregar campo, cambiar
  tipo).
- Sin catálogo de valores para `FieldType::Enum` — sigue sin ofrecerse en
  el selector de tipos, igual que en `AddFieldCommand`.

## 6. Verificación sugerida

1. Aplicar el `ALTER TABLE` de la sección 2 contra tu base.
2. Correr `xplaya:user:set-admin <tu-email>`.
3. Correr `deptrac analyse` y confirmar que pasa.
4. Loguearte: debería aparecer "Administración" en el sidebar.
5. Entrar, ver el listado de Account/Contact/Task/User/Team/Role.
6. Crear una entidad de prueba, confirmar que aparece en el listado y que
   sus columnas de sistema están ahí.
7. Agregarle un campo (probá uno nullable y uno NOT NULL con default), y
   confirmar en el detalle que aparece con el tipo y la nulabilidad
   correctos.
8. Intentar entrar a `/admin/schema/entities` con un usuario sin el flag
   `isAdmin` — debería dar 403.
