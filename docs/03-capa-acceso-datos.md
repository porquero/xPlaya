---
title: Diseño de la capa de acceso a datos centralizada (v2 — en inglés, alineado a EspoCRM)
fecha: 2026-08-28
estado: propuesta para revisión — sin implementación runtime todavía
---

# 1. Principio rector

Existe un único punto de entrada a cualquier lectura o escritura de las entidades de negocio: `DataAccess` (implementa `DataAccessInterface`, en `backend/core/Contract`). Ningún repositorio, servicio de aplicación, controlador HTTP futuro, ni **ninguna herramienta complementaria, plugin o extensión** — incluida una herramienta de BI/dashboards — construye su propio `WHERE` de permisos ni decide por su cuenta qué campos devolver. Esto último es explícito por tu instrucción: toda integración externa pasa por el mapper/API, nunca directo a la base de datos, incluso si esa integración usa una credencial de servicio con acceso amplio (`role-integration` en el seed demo tiene `access_level='all'` de solo lectura — amplio, pero sigue pasando por el mismo `DataAccess`, nunca con credenciales de MySQL propias).

Esto se sostiene con una restricción de diseño, no solo con disciplina de equipo: **ningún repositorio tiene una conexión a base de datos propia**. Solo `DataAccess` (y sus colaboradores internos) hablan con el query builder.

# 2. Componentes

```
UserContext             — quién pide el acceso (value object, inmutable)
ScopeResolver            — dado (actor, entidad, acción) -> predicado SQL de filas visibles
FieldSecurity            — dado (actor, entidad, roles-con-acceso-a-la-fila) -> qué campos mostrar/editar
EntityMeta               — metadata estática por entidad (tabla, soporta own/team, campos permitidos)
DataAccess               — fachada única: find / list / create / update / delete / relate
Repository/*             — wrappers delgados por entidad sobre DataAccess
```

## 2.1 `UserContext`

Resuelto una vez por operación (request HTTP, o inicio de procesamiento de un evento para una credencial de servicio) y pasado explícitamente en cada llamada — nunca un singleton ni un "usuario actual" ambiental. Contiene `userId`, `roleIds` (precomputados), `teamIds` (precomputados), `userType` (`regular`|`service`).

## 2.2 `EntityMeta`

```php
final class EntityMeta
{
    public function __construct(
        public readonly string $name,              // 'Account'
        public readonly string $table,              // 'account'
        public readonly bool $supportsOwnScope,     // tiene columna assigned_user_id
        public readonly bool $supportsTeamScope,    // participa en entity_team
        public readonly array $allowedFields,
    ) {}
}
```

Para las 6 entidades fijas, `supportsOwnScope`/`supportsTeamScope` son ambos `true` en Account/Contact/Task, y `false` para User/Team/Role en esta fase (solo soportan `no`/`all` — ver docs/00 nota de simplificación de la v1, que sigue vigente).

## 2.3 `ScopeResolver`

Sin cambios de algoritmo respecto a la v1 — solo de nombres y de la tabla física consultada para `team` (ahora `entity_team` genérica, filtrada por `entity_type`, en vez de una tabla dedicada por entidad):

```php
interface ScopeResolverInterface
{
    public function resolve(UserContext $actor, string $entityType, Action $action): ScopePredicate;
    public function rolesWithAccessToRow(UserContext $actor, string $entityType, Action $action, array $row): array;
}
```

Algoritmo — unión de predicados, no ranking (ver docs/00 §2, confirmado también contra la documentación oficial de EspoCRM: la fusión de roles es "more permissive rule will have a higher priority", es decir, unión):

```
rolesWithPermission = filas de role_permission para (entityType, action)
                      restringidas a actor.roleIds

si algún permiso tiene access_level = 'all':
    devolver fullAccess=true

si ninguno supera 'no':
    devolver noAccess=true

si no:
    terms = []
    si algún rol da 'own':
        terms[] = "assigned_user_id = :actorUserId"
    si algún rol da 'team':
        terms[] = "id IN (
            SELECT entity_id FROM entity_team
            WHERE entity_type = :entityType AND team_id IN (:actorTeamIds) AND deleted = 0
        )"
    where = OR(...terms)   -- UNIÓN, nunca se descarta 'own' por tener también 'team'
```

`rolesWithAccessToRow()` se evalúa por fila materializada (comparando `row.assigned_user_id` y la pertenencia a equipo de ESE id concreto contra el actor) — es el insumo obligatorio de `FieldSecurity`, nunca se le pasa la lista completa de roles del actor sin filtrar (ver docs/00 §2, fuga descrita en la v1 y que sigue vigente).

## 2.4 `FieldSecurity`

```php
interface FieldSecurityInterface
{
    public function readableFields(array $rolesWithAccessToThisRow, string $entityType): array;
    public function editableFields(array $rolesWithAccessToThisRow, string $entityType): array;
}
```

Booleano simple por rol y campo (`can_read`/`can_edit`), confirmado contra la documentación de EspoCRM (sin scope own/team/all a nivel de campo). Para cada campo, `readable = OR` de `role_permission_field.can_read` entre los roles en `$rolesWithAccessToThisRow` que declaran ese campo. Mismo criterio para `editable`.

**Qué pasa cuando ningún rol declaró el campo: se hereda del permiso de entidad.** `role_permission_field` guarda excepciones, no concesiones — un rol con permiso sobre una entidad alcanza sus campos sin enumerarlos, y el administrador declara ahí el campo que un rol concreto no debe ver o editar. Lo que sigue siendo explícito es el permiso de entidad del rol: sin rol, o sin permiso sobre la entidad, no se alcanza ningún campo. El detalle y sus consecuencias de configuración están en **docs/08**.
