# 22 — Permisos por defecto en entidades nuevas

Pedido de Cristian, a partir de un caso real: creó la entidad "pqr" desde
el Entity Manager (docs/17) y quedó inservible — ni siquiera él, como
administrador, podía usarla — hasta que le di un `INSERT` a mano en
`xplaya_role_permission`. La causa es una consecuencia directa de una
regla que ya estaba fijada a propósito (docs/09): **"sin establecer"
deniega, y nada llena esa fila cuando se crea una entidad nueva.**
`User.isAdmin` (docs/17) no es un atajo alrededor de eso — solo abre las
rutas de administración de esquema (`ROLE_ADMIN` de Symfony), nunca el
motor de permisos por fila/campo, que es enteramente por Rol.

## 0. Alcance de esta ronda (tres decisiones de Cristian)

1. **Cómo se identifica "el rol administrador"**: una bandera nueva y
   explícita en `Role` (`grantsFullEntityAccess`), no una convención por
   id/nombre fijo (`role-admin`/"Administrator") ni un bypass de
   `isAdmin` sobre el motor de permisos. Cualquier rol marcado así recibe
   acceso completo automático a cada entidad nueva — puede ser más de
   uno, o ninguno.
2. **Alcance**: solo el arreglo automático en esta ronda. Una pantalla
   completa de administración de permisos (matriz por entidad/acción,
   excepciones de campo, alta de roles) queda para un capítulo aparte,
   igual que Entity Manager → relaciones (docs/20) → picker (docs/21)
   fueron pasos separados.
3. **Entidades ya creadas sin permisos** (como "pqr" antes del `INSERT`
   manual): no se tocan. El arreglo aplica de acá en adelante — una
   entidad que ya quedó así se sigue arreglando a mano si hace falta.

## 1. La bandera nueva: `Role.grantsFullEntityAccess`

Columna nueva en `xplaya_role`, `TINYINT(1) NOT NULL DEFAULT 0`. Nada de
esto necesitó una pantalla nueva: `Role` ya es una entidad de CRUD
genérico completa (`RoleDefinition`, docs/14) desde antes — nunca tuvo
link propio en el menú porque nada la necesitaba desde el frontend hasta
ahora. Agregar el campo a `RoleDefinition::fields()`/`layout()` alcanzó
para que aparezca como un checkbox más en `/entities/Role/{id}/edit`, y
esta ronda solo le agrega el link "Roles" al menú (detrás de
`ROLE_ADMIN`, igual que "Administración") para no obligar a escribir la
URL a mano.

Importante: entrar a `/entities/Role` sigue pasando por el motor de
permisos normal — el usuario necesita que **su propio Rol** tenga acceso
a la entidad `Role` (en el seed, `role-admin` ya lo tiene: "Full access,
all entities" incluye las entidades de identidad). `isAdmin` sigue sin
ser un atajo para nada de esto, a propósito (docs/17).

## 2. `DefaultRolePermissionGatewayInterface` — separado de `PermissionGatewayInterface`

`PermissionGatewayInterface` es un puerto de **lectura**, para
`ScopeResolver`/`FieldSecurity` en tiempo de request (docs/05). Este es
uno de **escritura**, para `SchemaSynchronizer` en el momento de crear
una entidad — la misma separación que ya existe entre
`EntityGatewayInterface` (lectura de negocio en tiempo de request) y
`RelationGatewayInterface`/`EntityFormulaGatewayInterface` (escritura de
catálogo en tiempo de administración).

Dos métodos, implementados en `DefaultRolePermissionGateway` (PDO plano,
mismo criterio que `RelationGateway`/`SchemaGateway`: consultas fijas y
simples sobre tablas de catálogo, no hace falta DBAL):

- `findRoleIdsGrantingFullAccessByDefault()`: los ids de rol con
  `grants_full_entity_access = 1`, `deleted = 0`.
- `grantFullEntityAccess($roleId, $entityType)`: inserta una fila en
  `xplaya_role_permission` por cada acción (`create`, `read`, `edit`,
  `delete`), todas con `access_level = 'all'`. Nunca hace *upsert* — la
  llama `SchemaSynchronizer::createEntity()` justo después de confirmar
  que la entidad no existía, así que una fila previa para ese par
  (rol, entidad) sería un bug en otro lado, no un caso a tolerar en
  silencio.

Nunca toca `xplaya_role_permission_field` ni `xplaya_role_permission_global`:
una entidad recién creada no tiene ningún campo que excepcionar (docs/08
§1 — el permiso de entidad alcanza todos sus campos por herencia, sin
nada que declarar), y los permisos globales no son de ninguna entidad en
particular.

Se agregó a `ConnectionIsolationPass::ALLOWED` con la misma justificación
que `RelationGateway`: no puede pasar por `DataAccess` porque la entidad
a la que le está dando acceso todavía no tiene ACL funcionando — es
justamente el punto de este gateway.

## 3. `SchemaSynchronizer::createEntity()` — un paso más, al final

```php
$this->schema->markEntityReady($id);

foreach ($this->defaultRolePermissions->findRoleIdsGrantingFullAccessByDefault() as $roleId) {
    $this->defaultRolePermissions->grantFullEntityAccess($roleId, $name);
}
```

Corre **después** de `markEntityReady()`, a propósito: si este paso
fallara, es preferible una entidad `is_ready` pero sin accesos
automáticos (arreglable desde Roles) a una entidad a medio crear por un
error en un paso que ni siquiera toca su DDL.

`enableCustomization()` (abrir una entidad de código — Account, Contact,
Task, User, Team, Role — a `addField()`) **no** llama a esto: esas
entidades ya existen y ya tienen sus permisos desde el seed original; no
hay ningún `entity_type` nuevo ahí que necesite una primera concesión.

## 4. Verificación

1. Aplicar el `ALTER TABLE` de más abajo contra tu base.
2. Ir a `/entities/Role`, abrir "Administrator" (o el rol que corresponda
   en tu instalación) y tildar el nuevo checkbox "Grants full entity
   access" — guardar.
3. Crear una entidad nueva desde `/admin/schema/entities/new` (o
   `xplaya:schema:create-entity`).
4. Sin tocar `xplaya_role_permission` a mano, entrar a
   `/entities/{NombreDeLaEntidadNueva}` logueado con un usuario que tenga
   ese rol — debería listar (vacío) en vez de dar 403, y "Nuevo" debería
   dejar crear un registro.
5. Confirmar que un rol SIN la bandera (p. ej. Sales Representative en el
   seed de demo) sigue sin ver la entidad nueva en absoluto — el arreglo
   es automático solo para los roles marcados, no un bypass general.
6. Crear una segunda entidad y repetir (4) para confirmar que no fue
   casualidad de la primera.

## 5. Paso manual pendiente

```sql
ALTER TABLE xplaya_role
  ADD COLUMN grants_full_entity_access TINYINT(1) NOT NULL DEFAULT 0 AFTER is_synthetic;

-- Marcar el/los rol(es) que deben recibir acceso completo automático -
-- ajustar el id/nombre al de tu instalación real:
UPDATE xplaya_role SET grants_full_entity_access = 1 WHERE id = 'role-admin';
```

Mismo mecanismo manual que ya pidieron `is_admin` (docs/17),
`xplaya_entity_formula` (docs/19) y `xplaya_relation_definition`
(docs/20) — no hay migración automática en este prototipo.

## 6. Lo que sigue sin resolver (a propósito, ver §0.2)

- **Administración completa de permisos por frontend**: matriz de
  entidad × acción × alcance por rol, excepciones de campo
  (`role_permission_field`), permisos globales (`role_permission_global`)
  y alta/edición de roles nuevos — hoy todo eso sigue siendo SQL a mano,
  salvo el checkbox nuevo de esta ronda. Sería el próximo capítulo si
  Cristian lo pide.
- **Entidades ya creadas sin permisos** (§0.3): no hay comando ni botón
  para aplicarles retroactivamente lo que este capítulo automatiza — se
  arreglan a mano si aparece otro caso como "pqr".
- **Alcance parcial (`own`/`team`) por defecto**: esta ronda solo cubre
  el caso "acceso total" — no hay forma de decir "este rol recibe alcance
  `team` en cada entidad nueva", porque `grantFullEntityAccess()` siempre
  escribe `'all'`.
