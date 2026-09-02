# xPlaya — instrucciones para asistentes de IA

Motor CRM propio sobre Symfony 7.4 LTS, con un sistema de permisos granular.
Reemplaza la dependencia de EspoCRM (AGPL-3.0) en el producto Autofocus de
Playa SPA. Despliegue: una instancia por cliente.

Antes de proponer cambios de arquitectura, lee `docs/00-decisiones-y-contrapuntos.md`
y `docs/07-propuesta-symfony.md`. Muchas decisiones que parecen arbitrarias
están razonadas ahí, con sus contrapuntos y sus fuentes.

## Reglas que no se negocian

1. **Todo acceso a datos pasa por `DataAccess`.** Ningún servicio, comando,
   controlador, plugin ni herramienta de BI construye su propio SQL de
   negocio. No es una convención: `ConnectionIsolationPass` hace fallar la
   compilación del contenedor si alguien se inyecta la conexión fuera de la
   allowlist. Si crees necesitar una excepción, casi seguro no la necesitas.

2. **El enmascarado de campos se calcula SOLO sobre los roles que dan acceso
   a esa fila puntual** (`ScopeResolver::rolesWithAccessToRow()`), nunca sobre
   la lista completa de roles del actor. Pasar la lista completa filtra campos
   sensibles entre registros. Hay un test que lo demuestra
   (`tests/Integration/AccessLayerTest.php`).

3. **Varios roles se combinan por UNIÓN de predicados, jamás por "me quedo con
   el nivel más alto".** Quedarse con el mayor pierde registros `own` cuando el
   actor también tiene un rol `team` que no cubre ese registro.

4. **"Sin establecer" difiere a lo que lo contiene; si nada lo contiene,
   deniega.** Es la regla única de los tres ejes: un permiso global del rol
   sin declarar deniega (no tiene padre); una entidad+acción sin declarar
   deniega; un CAMPO sin declarar hereda del permiso de su entidad, porque
   ahí sí hay padre. `role_permission_field` guarda excepciones, no
   concesiones. Un usuario sin roles no accede a nada. Ojo con la unión:
   los roles se fusionan por lo más permisivo, así que para quitar algo hay
   que quitarlo en TODOS los roles del usuario — uno que calle lo devuelve.
   Ver docs/08 y docs/09.

5. **`isPersonalData` NO es un permiso.** Marca datos personales para las
   funciones de privacidad (ver/borrar), y es un eje independiente: no hace
   un campo más difícil de leer, y un campo legible puede ser personal o no.
   Nunca lo uses para decidir accesos. Ver docs/08.

6. **Nombres: camelCase para el nombre lógico, snake_case para la columna.**
   Todo lo que no sea la capa de persistencia habla camelCase — incluidos
   `role_permission_field.field` y las claves de i18n. La traducción ocurre
   solo en `EntityMeta::columnFor()` / `logicalNameFor()`. Nunca
   escribas un nombre de columna a mano fuera de `Infrastructure/`.

7. **Nada en `packages/xplaya-core/` puede depender de `backend/src/Custom/`.**
   La dependencia es de una sola vía, siempre. `deptrac.yaml` lo verifica.

8. **Sin llaves foráneas en el esquema**, a propósito (ver docs/02). La
   integridad referencial es responsabilidad de la capa de acceso. No agregues
   una FK "para estar seguros".

9. **Borrado lógico**: `deleted = 1`, nunca `DELETE`.

10. **El motor sólo ve `EntityMeta`.** `EntityDefinition::toMeta()` es el
    único puente, y es `final`. Nada en `Access/` importa de `Schema/`: el
    motor se tipa contra `EntityMetaProviderInterface`, y de dónde salen las
    definiciones (clases hoy, tabla `entity_definition` en la Fase 2) no es
    asunto suyo. `deptrac` rompe el build si alguien cruza. Ver docs/04 §1 y
    docs/11 §2.

11. **El nombre lógico y el tipo de un campo son inmutables.** Ni para el
    administrador ni para nadie. Renombrar corrompe en silencio
    `role_permission_field.field` y las claves de i18n; cambiar el tipo se
    hace con *expand and contract* y el campo viejo pasa a `Deprecated`, que
    conserva el dato y lo saca del motor. Ver docs/04 §2 y §3.

12. **Toda tabla se nombra con `TableNaming::physical()`.** El prefijo
    (`xplaya_` por defecto) se decide al instalar y no se cambia después.
    Nunca escribas un nombre de tabla literal en SQL — incluidas las tablas
    puente de las relaciones, que son las que se olvidan. Ver docs/11 §5.

13. **Ninguna clase fuera de `Security/`, `Http/` o `Infrastructure/` importa
    un símbolo de Symfony.** Son las únicas tres carpetas que `deptrac.yaml`
    deja tocar clases de Symfony, y no es arbitrario: son las que Symfony
    reordena entre versiones con más frecuencia que su propia lógica pública
    (pasó con `AccessTokenHandlerInterface` en docs/12). Mientras la frontera
    se sostenga, una migración de LTS futura audita esas tres carpetas y
    nada más — `Access/`, `Schema/` y `Admin/` quedan afuera del radio de
    impacto porque son PHP puro. Ver el checklist de subida de LTS en
    docs/06.

## Dónde va cada cosa

| Quiero... | Va en |
|---|---|
| Una entidad nueva del sistema base | `packages/xplaya-core/src/Schema/Definition/` |
| Una entidad de un cliente concreto | `backend/src/Custom/Entity/` (se autoetiqueta) |
| Cambiar comportamiento del núcleo desde un cliente | decorar el servicio, nunca editar core |
| Lógica de permisos | `packages/xplaya-core/src/Access/` y en ningún otro lugar |
| Vocabulario que consume el motor (EntityMeta, FieldType, Action...) | `packages/xplaya-core/src/Access/{Meta,Permission,Query}/` |
| Una interfaz que el motor necesita que otro cumpla | `packages/xplaya-core/src/Access/Contract/` |
| Cómo se producen las definiciones de entidad | `packages/xplaya-core/src/Schema/` |
| SQL | `packages/xplaya-core/src/Infrastructure/Persistence/` y en ningún otro lugar |
| Etiquetas visibles para el usuario | `packages/xplaya-core/src/Resources/i18n/{locale}/` |
| Un endpoint HTTP del motor | `packages/xplaya-core/src/Http/Controller/` (controlador invocable, uno por caso de uso - docs/12) |
| Autenticación / credenciales de servicio | `packages/xplaya-core/src/Security/ServiceCredential/` |
| Un comando de consola del motor | `packages/xplaya-core/src/Command/` |
| De definición guardada a tabla física (crear entidad, agregar campo) | `packages/xplaya-core/src/Admin/SchemaSynchronizer.php` (docs/10 §7) |
| Metadatos de una entidad creada por `SchemaSynchronizer` | `packages/xplaya-core/src/Schema/DbEntityMetaProvider.php` (coexiste con `EntityRegistry` vía `CompositeEntityMetaProvider`) |

## Idiomas

Código, tablas, columnas, clases y comentarios de código: **inglés**, siempre.
Los documentos de `docs/` y este archivo: **español** (son para leer y decidir,
no para ejecutar).

## Estado actual

Implementado y verificado contra MariaDB real: esquema, motor de permisos
(`ScopeResolver`, `FieldSecurity`), definiciones de entidad, cableado de
Symfony, y **`DataAccess` completo** (find/list/create/update/delete/relate,
con enmascarado por fila, herencia de `createdBy`/`assignedUser`/`teams`,
relink por upsert y re-evaluación del ACL en cada salto de relación).

También implementado (docs/12): **autenticación de credenciales de servicio**
(`user_type='service'` en `xplaya_user`, token selector+verificador vía
`ApiTokenCodec`, firewall `api` con `AccessTokenHandlerInterface`) y una
**API HTTP genérica** sobre `EntityMeta`
(`GET/POST/PATCH/DELETE /api/entities/{type}[/{id}]`), con su propio
comando de alta (`xplaya:api-credential:create`). La autenticación humana
con sesión sigue sin existir — deliberadamente diferida hasta que haya una
UI real (docs/12 §5).

También implementado (docs/10 §7, alcance reducido — "solo el camino
instantáneo"): **`SchemaSynchronizer`** crea una entidad (tabla vacía, solo
columnas de sistema) y agrega un campo cuando la operación es instantánea
(`ADD COLUMN` nullable, o `NOT NULL` con default explícito), verificando
cada paso contra `information_schema` antes de marcar `is_ready`. Se opera
por consola (`xplaya:schema:create-entity`, `xplaya:schema:add-field`) — no
por la API genérica todavía, ver docs/10 §7. Las entidades que crea se
sirven a través de `DbEntityMetaProvider`, combinado con el `EntityRegistry`
de código vía `CompositeEntityMetaProvider` (que es ahora la implementación
real de `EntityMetaProviderInterface`). Sin cola, sin cambio de tipo, sin
rollback/concurrencia — eso sigue siendo solo diseño (docs/10 §1-§6).

La estructura es la de docs/11 §2 — `Access/` (motor), `Schema/` (productor
de metadatos), `Admin/` (`SchemaSynchronizer`, docs/10 §7) — más `Http/` y
`Command/` de docs/12, y `deptrac.yaml` la verifica en cada build.

**Falta**: UI, autenticación humana con sesión, el Entity Manager dinámico,
y el resto de `SchemaSynchronizer` más allá del camino instantáneo — cola de
Messenger, cambio de tipo con *expand and contract*, rollback y concurrencia
(diseñado en docs/10 §1-§6, sin una línea escrita). Tampoco existen las
operaciones de privacidad de datos ni los 7 permisos globales que no son
`assignment`. No inventes que existen.

Cuando toque subir la LTS de Symfony (todas las instancias suben juntas,
es política del proyecto, no algo a decidir por instancia), seguir el
checklist de docs/06 antes de dar la migración por cerrada.
