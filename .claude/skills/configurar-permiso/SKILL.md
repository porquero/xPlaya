---
name: configurar-permiso
description: Configura qué puede hacer un rol en xPlaya sobre una entidad (crear, leer, editar, borrar con alcance propio/equipo/todo), excepciones por campo y permisos globales. Úsala cuando un requerimiento diga quién debe ver o modificar qué.
---

# Configurar permisos de un rol

> **Commit base de esta receta:** `5b02d9b`. Lo marcado _(inferido)_ lo deduje leyendo el código. Contexto en `docs/EXTENDING.md`; símbolos en `docs/CODEMAP.md`.

## El modelo (léelo antes de tocar nada)

Tres ejes, todos por **rol**:

1. **Permiso global del rol.** `GlobalPermission`. Aplicados: `assignment`, `dataPrivacy`, `export`, `import`, `print`, `helpManage`, `lockRecord`, `printTemplateManage`, `automationManage`, `connectorManage`, `menuManage` y `actionAnswer`. Declarados pero **sin efecto todavía**: `user`, `massUpdate`, `groupEmailAccount`, `followerManagement` y `message`. Un permiso global sin declarar **deniega**.
2. **Entidad + acción.** Acciones `create|read|edit|delete`; alcance `no|own|team|all`. Una combinación sin declarar **deniega**.
3. **Campo.** Un campo sin fila **hereda** el permiso de su entidad. La tabla de campos guarda **excepciones**, no concesiones.

Reglas que se rompen fácilmente:

- **Varios roles se unen** (regla 3): el usuario recibe lo que da *cualquiera* de sus roles. Para **quitar** algo hay que quitarlo en **todos** sus roles; uno que calle lo devuelve.
- **`isPersonalData` no es un permiso** (regla 5). Marcar un campo personal no lo oculta.
- Un usuario sin roles no accede a nada.
- Un administrador (`User.isAdmin`) accede a todo sin necesitar roles, salvo editar registros bloqueados y campos de solo lectura. `Role.grantsFullEntityAccess` da acceso a las entidades que se creen después.

## Pasos

### Por la web (camino normal, requiere `ROLE_ADMIN`)

1. Si el rol no existe: `/entities/Role/new` (CRUD genérico). Para una credencial de API, `isSynthetic` lo restringe a credenciales de servicio.
2. `/admin/permissions` → elige el rol.
3. **Matriz entidad × acción**: elige el alcance y guarda.
4. **Excepciones de campo** de esa entidad: puede leer / puede editar por campo.
5. **Permisos globales** del rol.
6. Asigna el rol al usuario desde su formulario de edición (`/entities/User/{id}/edit`, sección "Roles").

### Por datos (siembras y migraciones) _(SQL no ejecutado por mí)_

Si el cambio debe viajar con el código (por ejemplo, una instancia nueva), va como `.sql` propio en `database/migraciones/`, con el número y nombre de su `docs/NN` (regla 15). La tabla `xplaya_role_permission` tiene clave única `(role_id, entity_type, action)` **sin** `deleted`: una fila borrada lógicamente hay que **revivirla**, no duplicarla.

## Archivos involucrados

No se edita código. Referencia: `Admin/PermissionAdministrator.php` (`saveEntityPermissionMatrix()`, `setFieldException()`, `setGlobalPermission()`), `Http/Controller/Permission*Controller.php`, tablas `xplaya_role_permission`, `xplaya_role_permission_field`, `xplaya_role_permission_global`.

## Registro

Ninguno. Los permisos son filas; no hay clase ni servicio.

## Ejemplo completo: rol "Compras" sobre Proveedor

Requerimiento: "Compras crea y edita proveedores de su equipo, ve todos, no borra; y no ve el RUT".

Por la web:
1. `/admin/permissions` → rol **Compras**.
2. Matriz, fila `Vendor`: **create = team, read = all, edit = team, delete = no**.
3. Excepciones de campo de `Vendor`: `taxId` → leer **no**, editar **no**.

Equivalente en datos:

```sql
-- Revive o inserta la matriz del rol "Compras" sobre Vendor.
INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level)
SELECT r.id, 'Vendor', a.action, a.access_level
FROM xplaya_role r
JOIN (
    SELECT 'create' AS action, 'team' AS access_level
    UNION ALL SELECT 'read', 'all'
    UNION ALL SELECT 'edit', 'team'
    UNION ALL SELECT 'delete', 'no'
) a
WHERE r.name = 'Compras' AND r.deleted = 0
ON DUPLICATE KEY UPDATE access_level = VALUES(access_level), deleted = 0;

-- Excepción de campo: el RUT no se lee ni se edita.
INSERT INTO xplaya_role_permission_field (role_id, entity_type, field, can_read, can_edit)
SELECT r.id, 'Vendor', 'taxId', 0, 0
FROM xplaya_role r
WHERE r.name = 'Compras' AND r.deleted = 0
ON DUPLICATE KEY UPDATE can_read = 0, can_edit = 0, deleted = 0;
```

El campo se escribe con su **nombre lógico** (`taxId`), nunca con el de la columna (regla 6).

## Verificar

- Entra como un usuario con **solo** el rol "Compras": ve todos los `Vendor` y no ve la columna RUT.
- Intenta editar un proveedor de otro equipo: acceso denegado.
- Si el usuario tiene además otro rol con más permisos, ese rol gana (unión): revísalo antes de concluir que el permiso "no funciona".
- `vendor/bin/phpunit --testsuite integration` si tocaste datos de seed.

## Qué no hacer

- No agregues un permiso global nuevo: es un enum del núcleo (`GlobalPermission`) y editarlo es cambiar el núcleo.
- No uses `isPersonalData` para ocultar un campo.
- No "arregles" un permiso que sobra quitándolo en un solo rol.
- No uses el rol de una credencial de servicio con más alcance del necesario: la API aplica exactamente los mismos permisos.
