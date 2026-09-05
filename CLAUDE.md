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
| Administrar esquema por HTTP (crear entidad, agregar campo) | `packages/xplaya-core/src/Http/Controller/Schema*PageController.php` (docs/17, `#[IsGranted('ROLE_ADMIN')]`) |
| Campos calculados (docs/19) | `packages/xplaya-core/src/Access/Contract/FormulaEvaluatorInterface.php`, implementado en `Infrastructure/Formula/SymfonyFormulaEvaluator.php` |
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

También implementado (docs/14): **CRUD humano genérico de registros**
(no confundir con el Entity Manager real de administración de esquema,
docs/17) — CRUD completo (listar, ver, crear, editar, borrar) sobre `Account`,
`Contact` y `Task`, como cinco controladores `Http/Controller/Entity*`
que espejan uno a uno los cinco de la API JSON (docs/12 §4), genéricos
sobre `EntityMeta` — nada por entidad. Mismo `DataAccess`, mismo
enmascarado por fila/campo, sin una línea nueva en el motor: lo único
nuevo es la capa Twig. Decisión explícita de Cristian: CRUD completo de
una (no solo lectura), y `assignedUserId` como selector real de
usuarios en vez de una caja de texto con el id crudo. El lado de
lectura de los formularios es optimista a propósito — no repite en
Twig la decisión de editabilidad que `DataAccess` ya toma al escribir,
ver docs/14 §3. Afuera de esta ronda: relaciones (`teams`, `contacts`,
`tasks`) sin UI, botones de acción visibles aunque el actor no tenga el
permiso (se entera al enviar), `Enum` sin catálogo de valores en
ningún lado del motor todavía, sin i18n de etiquetas — ver docs/14 §6
para la lista completa.

También implementado (docs/15): **plantilla visual Tabler** (MIT,
https://tabler.io) sobre todas las pantallas — login, dashboard y el
CRUD humano de registros de docs/14. Traída sin Node vía `bin/console
importmap:require` (AssetMapper baja los archivos ya compilados de
`@tabler/core` y `@tabler/icons-webfont` desde jsDelivr, PHP/Composer
solamente); su JS trae Bootstrap 5 compilado adentro, nunca se carga
aparte. Decisión de Cristian frente a otras opciones gratis (CoreUI,
AdminLTE, Sneat, Volt, Material Dashboard, SB Admin 2, Argon) y pagas
(Metronic, Materio, Berry) — la mayoría de las gratis exige un build
de Node para llegar a un CSS usable, lo que hubiera chocado con la
decisión de docs/13. `EasyAdminBundle` se miró solo como referencia de
UI/UX de un admin Symfony maduro, no se adoptó (genera y controla su
propia sección de admin sobre Doctrine, incompatible con el motor sin
ORM de este proyecto). Cero cambios de PHP en esta ronda — es
puramente Twig/CSS/JS sobre las mismas variables que ya pasaban los
controladores.

También implementado (docs/16): **toggle de tema claro/oscuro**, sobre
`data-bs-theme` (Bootstrap 5.3, nativo de Tabler — sin librería nueva).
Botón en la topbar de `_app_layout.html.twig`; valor inicial fijado por
un script inline en `base.html.twig` antes de que cargue el CSS (evita
flash), con `localStorage` como persistencia (no hay preferencia de
usuario en base de datos todavía). El sidebar sigue siempre oscuro por
diseño (variante "vertical-dark" de Tabler, independiente del tema del
cuerpo); el login respeta el tema guardado aunque no tiene el botón.
Cero cambios de PHP.

También implementado (docs/17): **Entity Manager real** — administración
de esquema por HTTP (`/admin/schema/entities`), no de registros: crear
entidad y agregar campo, llamando a los mismos dos métodos de
`SchemaSynchronizer` que ya usaban los comandos de consola (docs/10 §7),
sin duplicar ninguna validación. Gateado por `User.isAdmin` (campo nuevo,
`FieldVisibility::Internal` como `passwordHash` — nunca editable por el
CRUD genérico, solo por `xplaya:user:set-admin`), mapeado a `ROLE_ADMIN`
de Symfony — un eje aparte del motor de permisos por fila/campo, elegido
sobre un `GlobalPermission` nuevo porque ese catálogo está calcado de
EspoCRM y ahí tampoco la administración de esquema es un permiso de Rol.
`deptrac.yaml` ahora deja que `Http` dependa de `Admin` (mismo salto que
ya tenía `Command`) — `Admin/SchemaSynchronizer` sigue sin importar
Symfony. Cambio de tipo de campo (docs/10 §8) queda fuera de esta ronda,
sigue por consola.

También implementado (docs/18): **`isCustomizable`** — habilita agregar
campos a una entidad de código (`Account`, `Contact`, `Task`, `User`,
`Team`, `Role`), no solo a las creadas desde cero por el Entity Manager.
`SchemaSynchronizer::enableCustomization()` le da a la entidad una fila de
extensión en `xplaya_entity_definition` (tabla y alcance leídos del propio
`EntityMeta`, sin `CREATE TABLE` ni reinsertar en `entity_type`, que ya la
trae seedeada); `setCustomizable()` prende/apaga el booleano sin tocar los
campos ya agregados. Requirió tocar un invariante documentado:
`CompositeEntityMetaProvider::all()` ya no lanza `\LogicException` ante un
nombre reclamado por `EntityRegistry` y por `entity_definition` a la vez
— ahora fusiona (`DbEntityMetaProvider::findExtraFieldsFor()`, solo los
campos extra, nunca columnas de sistema duplicadas) — garantizado seguro
porque `createEntity()` ahora rechaza de entrada un nombre que
`EntityRegistry` ya reclama, así que la superposición sólo puede venir de
`enableCustomization()`, nunca de un accidente.

También implementado (docs/19): **campos calculados** — un script por
entidad por evento (crear y/o actualizar), no uno por campo: cada línea
es `campo: expresión`, evaluadas en orden por una expresión restringida
(`Symfony\Component\ExpressionLanguage`, no PHP libre — se descartó
explícitamente por RCE), aplicadas por `DataAccess::create()`/`update()`
antes de escribir. La implementación real vive en
`Infrastructure/Formula/SymfonyFormulaEvaluator` detrás de
`Access/Contract/FormulaEvaluatorInterface` (regla 13: `Access`/`Schema`/
`Admin` no importan Symfony). `related(relationName)` lee una relación
`belongsTo`/`linkParent` con acceso elevado, deliberado y documentado
(mismo tipo de bypass acotado que `DataPrivacy::viewPersonalData()`,
docs/08 §2) — el resultado de un campo calculado no depende de quién
dispara el evento. Los scripts se guardan por entidad en la tabla nueva
`xplaya_entity_formula` (independiente de `field_definition` — alcanza a
cualquier entidad, gestionada o no por el Entity Manager), vía
`SchemaSynchronizer::setEntityFormulas()`, configurable desde
`/admin/schema/entities/{entity}/formula`. Requiere
`composer require symfony/expression-language` y el
`CREATE TABLE xplaya_entity_formula` de docs/19 §2.1 en una base ya
existente.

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

**Falta**: gestión de usuarios (alta, roles, equipos) desde una UI —
sigue siendo solo consola (`xplaya:user:set-password`,
`xplaya:user:set-admin`). El CRUD humano de registros (docs/14) cubre
Account/Contact/Task pero sin UI de relaciones, sin ocultar acciones que
el rol no tiene permitidas, y sin el sistema de i18n de etiquetas de
docs/04 §7 (sigue sin construirse). El Entity Manager real (docs/17)
cubre crear entidad y agregar campo; falta editar/borrar una entidad o
campo ya creado, catálogo de valores para `Enum`, y la UI de cambio de
tipo de campo (docs/10 §8, sigue por consola).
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
