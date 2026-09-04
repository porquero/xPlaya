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

13. **Ninguna clase fuera de `Security/`, `Http/`, `Infrastructure/` o
    `Command/` importa un símbolo de Symfony.** Son las únicas cuatro
    carpetas que `deptrac.yaml` deja tocar clases de Symfony, y no es
    arbitrario: son las que Symfony
    reordena entre versiones con más frecuencia que su propia lógica pública
    (pasó con `AccessTokenHandlerInterface` en docs/12). Mientras la frontera
    se sostenga, una migración de LTS futura audita esas cuatro carpetas y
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
| Autenticación humana (login/logout con sesión, docs/13) | `packages/xplaya-core/src/Security/Human/` |
| Vistas Twig del motor (`@XplayaCore/...`, docs/13) | `packages/xplaya-core/src/Resources/views/` |
| CSS/JS de esta instancia (AssetMapper, docs/13) | `backend/assets/` |
| Un comando de consola del motor | `packages/xplaya-core/src/Command/` |
| De definición guardada a tabla física (crear entidad, agregar campo) | `packages/xplaya-core/src/Admin/SchemaSynchronizer.php` (docs/10 §7) |
| Metadatos de una entidad creada por `SchemaSynchronizer` | `packages/xplaya-core/src/Schema/DbEntityMetaProvider.php` (coexiste con `EntityRegistry` vía `CompositeEntityMetaProvider`) |
| Cambio de tipo de un campo (docs/10 §8) | `packages/xplaya-core/src/Admin/SchemaSynchronizer.php::changeFieldType()`/`contractFieldTypeChange()` |
| Recursos reales de Symfony que el motor necesita (Messenger, Lock, Workflow) | `packages/xplaya-core/src/Infrastructure/` — nunca en `Access/`, `Schema/` o `Admin/` (regla 13) |
| Ver/anonimizar datos personales (docs/08 §2) | `packages/xplaya-core/src/Access/DataPrivacy.php` (interfaz `Access/Contract/DataPrivacyInterface`) |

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
comando de alta (`xplaya:api-credential:create`).

También implementado (docs/13): **UI decidida y autenticación humana** —
Symfony renderiza las vistas con Twig (monolito, sin SPA ni CORS); decisión
explícita de Cristian, no default mío. Login/logout con sesión sobre el
firewall `main` (`form_login` + CSRF, `HumanUserProvider` vía PDO puro
contra `xplaya_user` con `user_type='regular'`) y un dashboard de
bienvenida vacío detrás de `#[IsGranted('IS_AUTHENTICATED_FULLY')]`.
Alcance de esta pasada, también decisión explícita: **solo login** — nada
de pantallas de negocio, CRUD ni Entity Manager todavía. La contraseña de
un usuario existente se fija con `xplaya:user:set-password` (no hay UI de
gestión de usuarios). Converge en el mismo `UserContextFactory` que las
credenciales de servicio, sin tocarlo.

También implementado (docs/10 §7, alcance reducido — "solo el camino
instantáneo"): **`SchemaSynchronizer`** crea una entidad (tabla vacía, solo
columnas de sistema) y agrega un campo cuando la operación es instantánea
(`ADD COLUMN` nullable, o `NOT NULL` con default explícito), verificando
cada paso contra `information_schema` antes de marcar `is_ready`. Se opera
por consola (`xplaya:schema:create-entity`, `xplaya:schema:add-field`) — no
por la API genérica todavía, ver docs/10 §7. Las entidades que crea se
sirven a través de `DbEntityMetaProvider`, combinado con el `EntityRegistry`
de código vía `CompositeEntityMetaProvider` (que es ahora la implementación
real de `EntityMetaProviderInterface`).

También implementado (docs/10 §8): **cambio de tipo de un campo vía
*expand and contract*** — `SchemaSynchronizer::changeFieldType()` crea el
campo nuevo (siempre nullable), backfillea con `Symfony\Messenger` real
(transporte síncrono por defecto, sin worker que administrar), y
`contractFieldTypeChange()` marca el viejo `deprecated` una vez el job
llega a `applied`. Concurrencia entre operaciones de la misma instancia
resuelta con `Symfony\Lock` (`PdoStore` sobre `xplaya.pdo`); el estado del
job (`pending → running → applied|failed`, `failed` terminal) es un
`Symfony\Workflow\StateMachine` real y programático. Los tres son
dependencias nuevas en `packages/xplaya-core/composer.json`
(`symfony/messenger`, `symfony/lock`, `symfony/workflow`) — nada de esto es
un sistema de jobs o locking propio. `Admin/SchemaSynchronizer` sigue sin
importar Symfony (regla 13 abajo): solo ve `SchemaJobDispatcherInterface` y
`SchemaLockInterface` en `Access/Contract`. Consola:
`xplaya:schema:change-field-type`, `xplaya:schema:job-status`,
`xplaya:schema:contract-field-type`. Verificado contra MariaDB real en la
capa de SQL/negocio; el cableado real de Messenger/Lock/Workflow lo
verifica `backend/tests/Integration/FieldTypeChangeTest.php` (no se pudo
instalar esos tres paquetes en el entorno donde se escribió esto — ver
docs/06). Sin rollback más allá de `failed` terminal, sin concurrencia
entre instancias distintas, sin destino `NOT NULL` — eso sigue siendo solo
diseño o fuera de alcance (docs/10 §6, §8 "Lo que sigue sin resolver").

También implementado (docs/08 §2, docs/09): **ver y anonimizar datos
personales** — `Access\DataPrivacy` (`Access\Contract\DataPrivacyInterface`).
El permiso de rol `dataPrivacy` está ahora **enforced**
(`GlobalPermission::DataPrivacy->isEnforced()` es `true`). `viewPersonalData()`
se salta ACL de fila y de campo por completo — solo exige `dataPrivacy` — y
`anonymizePersonalData()` compone ese mismo permiso con el permiso de
edición ordinario por campo (un campo sin permiso de edición se omite, nunca
falla la operación entera). Decisiones de Cristian, no defaults míos: Ley
21.719 (Chile), anonimización y no eliminación real, con auditoría de quién
y cuándo en `xplaya_data_privacy_log` (tabla insert-only, sin `deleted`).
Falta decidir cómo se expone operativamente (consola, API, ninguna
todavía) — ver docs/08 §2, última sección.

La estructura es la de docs/11 §2 — `Access/` (motor), `Schema/` (productor
de metadatos), `Admin/` (`SchemaSynchronizer`, docs/10 §7) — más `Http/` y
`Command/` de docs/12, y `deptrac.yaml` la verifica en cada build.

**Falta**: toda pantalla de negocio (nada de CRUD ni de datos reales tiene
UI todavía, solo login/logout/dashboard vacío, docs/13), gestión de
usuarios (alta, roles, equipos) desde una UI, y el Entity Manager dinámico.
De `SchemaSynchronizer` (docs/10 §6, §8): concurrencia entre instancias
distintas (el lock de docs/10 §8 es de una sola instancia contra sí misma),
rollback más allá de que `failed` sea terminal, un destino `NOT NULL` en
cambio de tipo, y conversión desde/hacia tipos de texto libre hacia
`Int`/`Decimal`/`DateTime`. Tampoco existen los 6 permisos globales que no son
`assignment` ni `dataPrivacy` (`user`, `export`, `massUpdate`,
`groupEmailAccount`, `followerManagement`, `message`), ni una forma de
exponer `DataPrivacy` fuera de PHP directo (docs/08 §2, última sección). No
inventes que existen.

Cuando toque subir la LTS de Symfony (todas las instancias suben juntas,
es política del proyecto, no algo a decidir por instancia), seguir el
checklist de docs/06 antes de dar la migración por cerrada.
