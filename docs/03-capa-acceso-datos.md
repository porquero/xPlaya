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

**Qué pasa cuando ningún rol declaró el campo cambió respecto a lo que decía aquí.** Este documento decía default-deny; al ejecutar `DataAccess` contra la base real resultó que eso deja al sistema sin poder leer ni el nombre de una cuenta. Ahora lo decide el campo, no el rol: `Standard` se ve salvo negación explícita, `Sensitive` no se ve salvo habilitación explícita. El razonamiento completo, las alternativas descartadas y la decisión que necesito de ti están en **docs/08**.

## 2.5 `assignedUser` y `teams` como campos comunes y corrientes — no un caso especial

Este es el punto donde el modelo de EspoCRM simplifica algo que en mi v1 traté como una regla aparte. `assigned_user_id` y la pertenencia a `entity_team` de un registro **son campos como cualquier otro**, sujetos al mismo mecanismo de `FieldSecurity` que `credit_limit` o `industry` — no hay una ruta de código especial para ellos. Esto resuelve tu instrucción de "created_by y team heredados del usuario, con posibilidad de que el rol permita modificarlos":

- Al crear un registro, `DataAccess::create()` fija `created_by_id` siempre al actor (auditoría, nunca override) y por defecto fija `assigned_user_id` = actor y `entity_team` = equipos del actor.
- Si el rol del actor tiene `can_edit=1` para el campo `assigned_user_id` (o para la relación `teams`, tratada como pseudo-campo) en `role_permission_field`, puede fijarlos explícitamente a otro valor en el mismo `create()` o en un `update()` posterior.
- Restricción adicional, específica de estos dos campos y no del mecanismo general de `FieldSecurity`: si el `access_level` efectivo del actor para esa acción es `team` (no `all`), el valor que intente fijar para `entity_team` debe ser un subconjunto de `actor.teamIds` — no puede, aunque tenga permiso de campo para editar `teams`, asignar el registro a un equipo del que no es miembro. Esta capa extra es la que en la v1 llamé "alcance en create" (docs/00 v1 §2.4) y sigue siendo necesaria: el permiso de campo dice *si puede tocar el campo*, el alcance de la acción dice *a qué valores*.

## 2.6 `DataAccess` — la fachada

```php
interface DataAccessInterface
{
    public function find(string $entityType, string $id, UserContext $actor): ?array;
    public function list(string $entityType, QueryCriteria $criteria, UserContext $actor): ResultCollection;
    public function create(string $entityType, array $data, UserContext $actor): string;
    public function update(string $entityType, string $id, array $changes, UserContext $actor): void;
    public function delete(string $entityType, string $id, UserContext $actor): void; // soft delete
    public function relate(string $sourceEntityType, string $sourceId, string $relationName,
                            QueryCriteria $criteria, UserContext $actor): ResultCollection;
}
```

**`find`/`list`:** igual que en la v1 — si `noAccess`, no se ejecuta ninguna consulta. El predicado de `ScopeResolver` se aplica siempre con `AND` sobre cualquier filtro adicional del llamador. Tras traer las filas, se aplica `FieldSecurity` fila por fila antes de devolver — los campos no legibles no aparecen en el array resultado.

**`create`:** ver §2.5 para `assigned_user_id`/`teams`. Además valida, contra `EntityMeta::allowedFields` y `FieldSecurity::editableFields`, que ningún otro campo del payload esté fuera de lo permitido — si lo está, rechaza toda la operación.

**`update`:** trae la fila (mismo camino que `find`), calcula `rolesWithAccessToThisRow`, valida `editableFields` contra las claves de `$changes` — todo o nada.

**`delete`:** igual que `update` pero valida `delete` en vez de `edit`, y ejecuta `UPDATE ... SET deleted = 1`, nunca `DELETE`.

**Vincular/desvincular relaciones (`account_contact`, `user_role`, `user_team`, `entity_team`) — upsert, no insert.** Detalle confirmado contra el dump real de EspoCRM (ver docs/02): el `UNIQUE` de estas tablas no incluye `deleted`, así que volver a vincular un par que estuvo vinculado y luego desvinculado exige actualizar la fila existente (`deleted = 0`), no insertar una nueva — insertar chocaría con la restricción `UNIQUE`. `DataAccess` implementa esto como `SELECT ... FOR UPDATE` + `UPDATE` si la fila ya existe (incluso borrada), o `INSERT` si no existe ninguna fila para ese par. Es responsabilidad exclusiva de esta capa; ningún llamador debería enterarse de esta distinción.

**`relate`:** re-evalúa el ACL completo de la entidad destino — nunca hereda el permiso del origen. Para una relación dedicada (Account→Contacts vía `account_contact`), agrega el `JOIN`/filtro contra esa tabla con `AND`, encima del predicado normal de `read` sobre Contact. Para el mecanismo genérico de Task (`parent_type`/`parent_id`), el "relacionar" en sentido inverso (Account→sus Tasks) filtra `task.parent_type = 'Account' AND task.parent_id = :accountId`, igual con `AND` sobre el predicado normal de `read` sobre Task — nunca reemplazándolo.

# 3. Elección de query builder: Doctrine DBAL (sin ORM)

Sin cambios respecto a la v1: Doctrine DBAL únicamente como query builder parametrizado sobre PDO, nunca Doctrine ORM ni ningún mapeo con lazy-loading — para que "todo pasa por `DataAccess`" sea estructuralmente cierto y no una convención que alguien puede romper escribiendo `$account->contacts`.

# 4. Credencial de servicio

`UserContext` no distingue código para `userType='service'` — el mismo pipeline de `DataAccess` aplica sin ramas especiales. La restricción "servicio → solo roles con `is_synthetic=1`, regular → nunca roles sintéticos" se valida en el único punto de escritura de `user_role` dentro de `DataAccess`, no en un trigger de base de datos.

# 5. Excepciones

```
AccessDeniedException     — noAccess=true en find/list/create/update/delete
FieldNotAllowedException  — create/update con un campo fuera de editableFields
TeamOutOfScopeException   — create/update con access_level='team' asignando un equipo ajeno
UnknownEntityException    — nombre de entidad fuera de entity_type
```

Todas subclases de `AccessException`, para que la futura capa HTTP las mapee a 403/422 sin que `DataAccess` sepa qué es HTTP.

# 6. Lo que este documento no resuelve todavía (a propósito)

No hay implementación de `ScopeResolver`/`FieldSecurity`/`DataAccess` en código ejecutable — solo contratos (`backend/core/Contract`) y el algoritmo en pseudocódigo de arriba. Construirla es el paso siguiente, después de que apruebes esto y las preguntas abiertas de docs/00 §4.
