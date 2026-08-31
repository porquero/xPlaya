---
title: Motor de permisos - primera implementación real (ScopeResolver, FieldSecurity)
fecha: 2026-08-29
---

# Qué es esto

Hasta la revisión anterior, `ScopeResolver`/`FieldSecurity`/`DataAccess` eran solo interfaces (`backend/core/Contract`) y pseudocódigo (`docs/03`). Esto es la primera implementación real de las dos primeras - el corazón del pedido "es necesario desde ya implementar la gestión de usuarios, con roles y permisos". `DataAccess` (la fachada CRUD completa sobre las 6 entidades) queda para el siguiente paso, después de que corras `composer install` - necesita Doctrine DBAL para las consultas variables de `list()`/`relate()`, y ese paquete no se pudo instalar en ningún entorno disponible aquí (ver docs/06). `ScopeResolver` y `FieldSecurity`, en cambio, solo necesitan leer 3 tablas pequeñas y de forma fija (`role_permission`, `role_permission_field`, `entity_team`) - no ganan nada con un query builder, así que las implementé directo sobre PDO (siempre disponible en PHP, cero dependencias de Composer) a través de una pieza nueva: `PermissionGatewayInterface` / `PdoPermissionGateway`.

# Piezas nuevas

- `backend/core/Contract/PermissionGatewayInterface.php` - puerto de solo lectura sobre las tablas del motor de permisos. `DataAccess` seguirá sin conocer esta interfaz directamente cuando se construya; solo `ScopeResolver`/`FieldSecurity` la usan.
- `backend/core/Infrastructure/Persistence/PdoPermissionGateway.php` - implementación PDO. Es el único lugar de `core/` que hoy escribe SQL para el motor de permisos.
- `backend/core/Access/ScopeResolver.php` - implementa el algoritmo de unión de predicados de `docs/03 §2.3`, literalmente (no una reinterpretación): calcula el nivel efectivo de cada rol del actor para (entidad, acción), corta temprano si alguno da `all`, y si no arma un `OR` entre el término `own` (comparado contra `assigned_user_id`) y el término `team` (subconsulta contra `entity_team`) - nunca "me quedo con el nivel más alto". También implementa `rolesWithAccessToRow()`, evaluando la fila materializada contra cada rol.
- `backend/core/Access/FieldSecurity.php` - booleano simple `can_read`/`can_edit` por rol y campo, default-deny, filtrado contra `EntityDefinition::securableFieldNames()` para ignorar filas huérfanas de un campo que ya no existe.

# Cómo se verificó (sin poder instalarlo en tu máquina todavía)

Con MariaDB real en mi propio sandbox (no en el puente a tu carpeta, que no tiene motor de base de datos - ver docs/06), cargué tu `schema.sql` + `seed_demo.sql` (con el único cambio de `docs/04`: `role_permission_field.field` ahora dice `creditLimit`, no `credit_limit`) y corrí 15 aserciones contra datos reales, no simulados a mano. Las 15 pasaron. Cubren exactamente los 3 requisitos de validación del prototipo, más el hallazgo propio de la v1 que seguía pendiente de probarse con código real:

1. **Usuario multi-rol (Rocío = Sales Rep + Account Manager)**: `ScopeResolver::resolve()` para ella sobre `Account` con `Action::Read` da un predicado condicional (ni `fullAccess` ni `noAccess`), y ejecutado contra la base real devuelve **ambas** cuentas del seed - la unión de sus dos equipos (`team-sales` vía Sales Rep, `team-actmgmt` vía Account Manager), nunca solo una.
2. **Recurso multi-equipo (Andes Sur en Sales Y Account Management)**: Matías, que SOLO está en `team-sales`, sigue viendo Andes Sur - confirma que la subconsulta contra `entity_team` no asume una membresía única.
3. **Campo sensible enmascarado por acceso a la fila, no por la lista completa de roles del actor**: esta es la prueba que más me importaba, porque es el hallazgo propio de la v1 (`docs/00 §2`) que hasta ahora solo estaba documentado, no codificado. `rolesWithAccessToRow()` para Matías sobre el registro de Andes Sur devuelve `['role-sales-rep']` únicamente - y con ESE resultado, `FieldSecurity::readableFields()` correctamente excluye `creditLimit`. Para Rocío, sobre el MISMO registro, devuelve ambos roles - y con eso, `creditLimit` aparece como legible Y editable (su rol Account Manager lo habilita). La prueba también arma deliberadamente el caso incorrecto (pasarle a `FieldSecurity` un rol que el actor no tiene) para confirmar que el resultado SÍ cambia - es decir, que `rolesWithAccessToRow()` no es un paso cosmético: si `DataAccess` alguna vez se equivoca y pasa la lista completa de roles del actor en lugar del filtro por fila, el campo sensible se filtra. Eso es exactamente la fuga que la v1 identificó.
4. **`access_level='all'` corta camino**: Administrator obtiene `fullAccess=true` sin fragmento `WHERE` - nunca se construye una subconsulta innecesaria.
5. **Sin ninguna fila de permiso, ninguna consulta se ejecuta**: Finance Analyst no tiene ninguna fila de `role_permission` para `Contact` → `noAccess=true` antes de tocar la base de datos.
6. **Campos `System` nunca pasan por `role_permission_field`**: `id`/`createdAt` no aparecen nunca en el resultado de `FieldSecurity`, para ningún rol - eso lo garantiza `EntityDefinition::securableFieldNames()`, no una excepción caso por caso dentro de `FieldSecurity`.

El archivo `backend/tests/Integration/AccessLayerTest.php` es esta misma verificación, reescrita como PHPUnit para que la corras tú mismo una vez que `composer install` haya bajado `phpunit/phpunit` (ver docs/06) - debería pasar exactamente igual, porque el código que quedó en tu carpeta es el mismo que usé para validar (mismos checksums, no una reescritura "a mano" después).

# Qué falta

`Access/DataAccess.php` (la fachada `find`/`list`/`create`/`update`/`delete`/`relate` completa) - necesita Doctrine DBAL instalado para armar las consultas variables sobre las entidades de negocio. Es el paso inmediato siguiente una vez que confirmes que `composer install` corrió bien en tu WSL.
