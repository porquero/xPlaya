# CODEMAP — índice de símbolos del núcleo

> **Commit base:** `0176ad6` (rama `master`). Los números de línea son los de ese commit; si la base avanzó, regenerar o verificar antes de confiar en una línea.

Índice de las clases, interfaces y enums del motor (`packages/xplaya-core/src/`) y de la app (`backend/src/`), con archivo, línea de la declaración y una línea de descripción. Complementa a `docs/EXTENDING.md`.

## Cómo leerlo

- **★** marca la API pública (`@api` en el DocBlock). Un proyecto extensor puede depender de eso; del resto, no.
- La descripción sale de la primera frase del DocBlock de la declaración. Donde no hay DocBlock (o no describe), la frase la escribí a partir del código y lleva _(inferido)_.
- Las rutas y los nombres de comando salen de los atributos `#[Route]` y `#[AsCommand]`.
- 258 declaraciones: 39 en la API pública, 19 con descripción inferida.

## 1. API pública (`@api`)

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| ★ `DataAccessInterface` | interface | `packages/xplaya-core/src/Access/Contract/DataAccessInterface.php:23` | The single entry point to any read or write of the business entities. |
| ★ `DataPrivacyInterface` | interface | `packages/xplaya-core/src/Access/Contract/DataPrivacyInterface.php:20` | View and erase personal data. |
| ★ `EntityMetaProviderInterface` | interface | `packages/xplaya-core/src/Access/Contract/EntityMetaProviderInterface.php:22` | How the engine asks for an entity's metadata, without learning anything about where metadata comes from. |
| ★ `LabelResolverInterface` | interface | `packages/xplaya-core/src/Access/Contract/LabelResolverInterface.php:28` | Resolves one label key to display text. |
| ★ `AccessDeniedException` | final class | `packages/xplaya-core/src/Access/Exception/AccessDeniedException.php:16` | None of the actor's roles grant access to the entity/action/row in question (ScopePredicate::$noAccess === true). |
| ★ `AccessException` | abstract class | `packages/xplaya-core/src/Access/Exception/AccessException.php:10` | Base abstracta (`RuntimeException`) de las excepciones de acceso a datos; la API las traduce a 403/404/422 vía `ApiExceptionListener`. _(inferido)_ |
| ★ `AssignmentNotAllowedException` | final class | `packages/xplaya-core/src/Access/Exception/AssignmentNotAllowedException.php:16` | The actor tried to assign a record to another user beyond what their role-level Assignment permission allows. |
| ★ `DataPrivacyNotAllowedException` | final class | `packages/xplaya-core/src/Access/Exception/DataPrivacyNotAllowedException.php:15` | The actor lacks the `dataPrivacy` global permission for this entity type Separate from AccessDeniedException on purpose: this is not a row/field-scope denial, it is the role-level gate th... |
| ★ `FieldNotAllowedException` | final class | `packages/xplaya-core/src/Access/Exception/FieldNotAllowedException.php:14` | A create/update was attempted with a field outside editableFields() for every role the actor has with access to the row. |
| ★ `FormulaException` | final class | `packages/xplaya-core/src/Access/Exception/FormulaException.php:26` | A computed field's formula failed - either FormulaEvaluatorInterface:: validate() rejected it when an administrator saved it (bad syntax, a reference to a field that does not exist), or e... |
| ★ `InvalidEnumValueException` | final class | `packages/xplaya-core/src/Access/Exception/InvalidEnumValueException.php:20` | Un valor no está en el catálogo activo del campo Enum - tirada por RowMapper::toColumns(), la misma validación de FORMA que InvalidFieldFormatException (todo lo anterior en el motor era d... |
| ★ `InvalidFieldFormatException` | final class | `packages/xplaya-core/src/Access/Exception/InvalidFieldFormatException.php:27` | Un valor no calza con el FieldFormat declarado del campo (Teléfono/ Correo/Link) - tirada por RowMapper::toColumns(), la primera validación de FORMA que este motor aplica a un valor (todo... |
| ★ `InvalidFieldPatternException` | final class | `packages/xplaya-core/src/Access/Exception/InvalidFieldPatternException.php:24` | Un valor PRESENTE no cumple `FieldDefinition::$validationPattern` - tirada por RowMapper::toColumns(), igual criterio que InvalidFieldFormatException (a la que acompaña, no reemplaza: un... |
| ★ `RequiredFieldMissingException` | final class | `packages/xplaya-core/src/Access/Exception/RequiredFieldMissingException.php:21` | Un campo "Requerido" (regla de NEGOCIO, separada de nullable/NOT NULL en la base) llegó vacío o ausente y no tiene un valor de respaldo (requiredDefault) configurado - tirada por RowMappe... |
| ★ `TeamOutOfScopeException` | final class | `packages/xplaya-core/src/Access/Exception/TeamOutOfScopeException.php:13` | create/edit with access level 'team' trying to assign the record to a team the actor does not belong to. |
| ★ `UnknownEntityException` | final class | `packages/xplaya-core/src/Access/Exception/UnknownEntityException.php:10` | El nombre de entidad no existe; la API responde 404. _(inferido)_ |
| ★ `DatePrecision` | enum | `packages/xplaya-core/src/Access/Meta/DatePrecision.php:46` | Granularidad de un campo `FieldType::Date`. |
| ★ `DetailLayout` | final class | `packages/xplaya-core/src/Access/Meta/DetailLayout.php:32` | El árbol de filas/celdas que gobierna cómo se ven la vista de detalle y el formulario de alta/edición de una entidad - un layout COMPARTIDO entre ambos, nunca dos independientes (misma de... |
| ★ `DetailLayoutCell` | final class | `packages/xplaya-core/src/Access/Meta/DetailLayoutCell.php:28` | Una celda dentro de una fila de DetailLayout: un campo, un separador o un espaciador, con su ancho en doceavos (grid de 12 unidades, igual que las clases col-* de Bootstrap/Tabler) - nunc... |
| ★ `DetailLayoutRow` | final class | `packages/xplaya-core/src/Access/Meta/DetailLayoutRow.php:16` | Una fila de DetailLayout: sus celdas, en orden. |
| ★ `EntityMeta` | final class | `packages/xplaya-core/src/Access/Meta/EntityMeta.php:30` | Everything the engine knows about an entity - and the ONLY thing it knows. |
| ★ `FieldDefinition` | final class | `packages/xplaya-core/src/Access/Meta/FieldDefinition.php:23` | One field of an entity, and the ONE place the camelCase (logical) / snake_case (physical column) split lives - matching EspoCRM, where the ORM/API/metadata speak camelCase (`creditLimit`)... |
| ★ `FieldEnumOption` | final class | `packages/xplaya-core/src/Access/Meta/FieldEnumOption.php:29` | Un valor del catálogo de un campo `FieldType::Enum` administrado - $value es lo que efectivamente se guarda en la columna (el mismo VARCHAR de siempre, ver SchemaGateway::sqlTypeFor()), $... |
| ★ `FieldFormat` | enum | `packages/xplaya-core/src/Access/Meta/FieldFormat.php:41` | Pista de formato de entrada/salida para un campo `FieldType::String` - nunca aplica a otro tipo (validado en Admin\SchemaSynchronizer::addField()). |
| ★ `FieldType` | enum | `packages/xplaya-core/src/Access/Meta/FieldType.php:31` | Storage/serialization shape of a field, independent of both the SQL column type and any future frontend widget. |
| ★ `FieldVisibility` | enum | `packages/xplaya-core/src/Access/Meta/FieldVisibility.php:33` | How a field relates to the per-role field security mechanism (role_permission_field / FieldSecurityInterface). |
| ★ `Layout` | final class | `packages/xplaya-core/src/Access/Meta/Layout.php:30` | Which fields a list view and a detail view show, and in what order - the "Layout" quarter of Cristian's Clase/Modelo/Layout/i18n proposal. |
| ★ `LinkTemplate` | enum | `packages/xplaya-core/src/Access/Meta/LinkTemplate.php:36` | Cómo un campo `FieldFormat::Link` construye su link clickeable"). |
| ★ `RelationDefinition` | final class | `packages/xplaya-core/src/Access/Meta/RelationDefinition.php:10` | Relación declarada de una entidad: nombre, tipo, entidad destino, tabla puente y visibilidad de los botones del panel de relacionados. _(inferido)_ |
| ★ `RelationType` | enum | `packages/xplaya-core/src/Access/Meta/RelationType.php:17` | Shape of a relation, for documentation/tooling purposes (the future Entity Manager UI, mainly) - relate() in DataAccessInterface does not branch on this today, it is told the relation nam... |
| ★ `AccessLevel` | enum | `packages/xplaya-core/src/Access/Permission/AccessLevel.php:10` | Alcance de un permiso de entidad: `no`, `own`, `team` o `all`. _(inferido)_ |
| ★ `Action` | enum | `packages/xplaya-core/src/Access/Permission/Action.php:10` | Acción sobre una entidad: `create`, `read`, `edit` o `delete`. _(inferido)_ |
| ★ `GlobalPermission` | enum | `packages/xplaya-core/src/Access/Permission/GlobalPermission.php:27` | Role-level permissions: the ones that hang off no entity at all, taken from EspoCRM's own Role "Permissions" tab. |
| ★ `UserType` | enum | `packages/xplaya-core/src/Access/Permission/UserType.php:10` | Tipo de actor: `regular` (persona) o `service` (credencial de servicio). _(inferido)_ |
| ★ `QueryCriteria` | final class | `packages/xplaya-core/src/Access/Query/QueryCriteria.php:14` | Filters/order/pagination requested by the caller for list() or relate(). |
| ★ `ResultCollection` | final class | `packages/xplaya-core/src/Access/Query/ResultCollection.php:15` | Result of list()/relate(): rows with the field mask already applied (fields the actor cannot read simply do not appear in each row, they are never returned as null) plus the unpaginated t... |
| ★ `UserContext` | final class | `packages/xplaya-core/src/Access/UserContext.php:12` | El actor de toda operación del motor: `userId`, `roleIds`, `teamIds` y `userType`. _(inferido)_ |
| ★ `EntityDefinition` | abstract class | `packages/xplaya-core/src/Schema/EntityDefinition.php:34` | A SOURCE of entity metadata - Phase 1's source, to be precise: one hand-written PHP class per fixed entity, holding what EspoCRM spreads across entityDefs, clientDefs, scopes, recordDefs... |
| ★ `UserContextFactory` | final class | `packages/xplaya-core/src/Security/UserContextFactory.php:20` | Turns Symfony's authenticated token into the engine's UserContext. |

## 2. Access

### Access/Contract

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `AiCompletionInterface` | interface | `packages/xplaya-core/src/Access/Contract/AiCompletionInterface.php:15` | Pide una respuesta de texto a un modelo de lenguaje. |
| `AiProviderInfoInterface` | interface | `packages/xplaya-core/src/Access/Contract/AiProviderInfoInterface.php:12` | Dice con qué proveedor y modelo de IA se está trabajando, en una frase lista para mostrar en pantalla (por ejemplo "Claude · claude-sonnet-5-5"). |
| ★ `DataAccessInterface` | interface | `packages/xplaya-core/src/Access/Contract/DataAccessInterface.php:23` | The single entry point to any read or write of the business entities. |
| ★ `DataPrivacyInterface` | interface | `packages/xplaya-core/src/Access/Contract/DataPrivacyInterface.php:20` | View and erase personal data. |
| `DataPrivacyLogGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/DataPrivacyLogGatewayInterface.php:15` | The audit trail behind viewing/anonymizing personal data: who did what, on which record, to which fields, and when. |
| `DefaultRolePermissionGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/DefaultRolePermissionGatewayInterface.php:30` | Grants a Role automatic access to a newly created entity - the fix for the exact failure mode that hit "pqr": SchemaSynchronizer:: createEntity() used to leave a brand-new entity with zer... |
| `EntityDefinitionGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/EntityDefinitionGatewayInterface.php:20` | Read-only access to `entity_definition` / `field_definition` for whoever turns them into EntityMeta - Schema\DbEntityMetaProvider, and nothing else. |
| `EntityFormulaGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/EntityFormulaGatewayInterface.php:27` | Reads and writes xplaya_entity_formula - one script per entity, evaluated on BOTH create() and update() - independent of xplaya_entity_definition on purpose: a computed-field script only... |
| `EntityGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/EntityGatewayInterface.php:21` | The SQL half of DataAccess, behind a port so that the orchestration - ACL resolution, field masking, name translation, payload validation - can be read, reviewed and tested without a data... |
| ★ `EntityMetaProviderInterface` | interface | `packages/xplaya-core/src/Access/Contract/EntityMetaProviderInterface.php:22` | How the engine asks for an entity's metadata, without learning anything about where metadata comes from. |
| `ExecutedSetupPlanGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/ExecutedSetupPlanGatewayInterface.php:13` | Historial de los planes del Setup IA que terminaron de ejecutarse. |
| `FieldEnumValueGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/FieldEnumValueGatewayInterface.php:24` | Lee y escribe `xplaya_field_enum_value` - el catálogo de valores de un campo `FieldType::Enum` administrado, independiente de `xplaya_entity_definition` a propósito, mismo criterio que `E... |
| `FieldSecurityInterface` | interface | `packages/xplaya-core/src/Access/Contract/FieldSecurityInterface.php:7` | Decide qué campos de una entidad son legibles y cuáles editables, a partir de los roles que dan acceso a esa fila. _(inferido)_ |
| `FormulaEvaluatorInterface` | interface | `packages/xplaya-core/src/Access/Contract/FormulaEvaluatorInterface.php:38` | The seam into a real expression-language engine for computed fields - Infrastructure/Formula/SymfonyFormulaEvaluator wraps Symfony's ExpressionLanguage. |
| `HumanUserGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/HumanUserGatewayInterface.php:22` | The human half of `xplaya_user` (user_type = 'regular'), the counterpart to ServiceCredentialGatewayInterface's machine half - same split for the same reason: two different login mechanis... |
| `IdGeneratorInterface` | interface | `packages/xplaya-core/src/Access/Contract/IdGeneratorInterface.php:25` | De dónde sale el id de un registro nuevo. |
| `LabelAdminGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/LabelAdminGatewayInterface.php:20` | Puerto de ESCRITURA sobre xplaya_label - separado de LabelGatewayInterface (lectura, per-request, cacheado) a proposito, mismo patron que DefaultRolePermissionGatewayInterface separado de... |
| `LabelGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/LabelGatewayInterface.php:21` | Narrow read-only port onto xplaya_label - the same shape as PermissionGatewayInterface: a small, simply-keyed table, read whole per locale rather than row by row, so a plain PDO implement... |
| ★ `LabelResolverInterface` | interface | `packages/xplaya-core/src/Access/Contract/LabelResolverInterface.php:28` | Resolves one label key to display text. |
| `LayoutGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/LayoutGatewayInterface.php:31` | Lee y escribe xplaya_entity_layout - el árbol de filas/celdas de detalle/formulario, uno por entidad, independiente de xplaya_entity_definition a propósito (mismo criterio que EntityFormu... |
| `ListLayoutGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/ListLayoutGatewayInterface.php:43` | Lee y escribe xplaya_entity_list_layout - que campos muestra la vista LISTA de una entidad y en que orden, uno por entidad, independiente de xplaya_entity_layout (ese es el layout de DETA... |
| `MenuGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/MenuGatewayInterface.php:62` | Fuente del menu de navegacion: que aparece en el sidebar, en que orden, agrupado como que, visible u oculto - todo editable desde /admin/menu sin tocar _app_layout.html.twig ni redesplegar. |
| `PermissionGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/PermissionGatewayInterface.php:16` | Narrow read-only port onto the permission engine's own tables (role_permission, role_permission_field, entity_team) - the only thing ScopeResolver/FieldSecurity need. |
| `PhysicalTableCatalogInterface` | interface | `packages/xplaya-core/src/Access/Contract/PhysicalTableCatalogInterface.php:13` | Qué tablas existen de verdad en la base. |
| `RelationButtonLayoutGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/RelationButtonLayoutGatewayInterface.php:41` | Lee y escribe xplaya_relation_button_layout - a diferencia de SmallListLayoutGatewayInterface (un default GLOBAL por entidad HIJA, layout/small-list), esta tabla guarda una excepción punt... |
| `RelationGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/RelationGatewayInterface.php:23` | Reads and writes xplaya_relation_definition - one row per declared One-to-Many/Many-to-One relationship between two entities. |
| `RolePermissionAdminGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/RolePermissionAdminGatewayInterface.php:36` | Read/write port onto the permission engine's own administration tables: `xplaya_role`, `xplaya_role_permission`, `xplaya_role_permission_field`, `xplaya_role_permission_global`. |
| `SchemaGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/SchemaGatewayInterface.php:25` | What Admin\SchemaSynchronizer needs to create an entity, add an instant field, and change a field's type via expand-and-contract: write the definition tables, run the DDL, verify against... |
| `SchemaJobDispatcherInterface` | interface | `packages/xplaya-core/src/Access/Contract/SchemaJobDispatcherInterface.php:15` | The one seam through which Admin\SchemaSynchronizer reaches the async machinery without importing a single Symfony class (CLAUDE.md regla 13). |
| `SchemaLockInterface` | interface | `packages/xplaya-core/src/Access/Contract/SchemaLockInterface.php:16` | A short-lived, cross-process lock guarding schema operations on this instance ("concurrencia entre instancias" - bounded to *within* one instance, since deployment is one database per cli... |
| `ScopeResolverInterface` | interface | `packages/xplaya-core/src/Access/Contract/ScopeResolverInterface.php:11` | Convierte actor + entidad + acción en un `ScopePredicate` (qué filas alcanza) y calcula qué roles dan acceso a una fila concreta. _(inferido)_ |
| `ServiceCredentialGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/ServiceCredentialGatewayInterface.php:23` | Reads and provisions credentials of user_type='service' on `xplaya_user`. |
| `SmallDetailLayoutGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/SmallDetailLayoutGatewayInterface.php:39` | Lee y escribe xplaya_entity_small_detail_layout - el árbol de filas/celdas del formulario COMPACTO que se usa dentro del modal de crear/editar un hijo desde la vista de un padre (EntityCr... |
| `SmallListLayoutGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/SmallListLayoutGatewayInterface.php:39` | Lee y escribe xplaya_entity_small_list_layout - que campos muestra la tabla COMPACTA de una entidad cuando aparece como hijo en el panel de registros relacionados de un padre (EntityDetai... |
| `SystemSettingGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/SystemSettingGatewayInterface.php:25` | Lee y escribe xplaya_system_setting - valores GLOBALES del sistema, una fila unica (id fijo en 1), independiente de xplaya_entity_definition a proposito: esto no es una entidad, no tiene... |

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `DataAccess` | final class | `packages/xplaya-core/src/Access/DataAccess.php:61` | The single entry point to every read and write of the business entities. |
| `DataPrivacy` | final class | `packages/xplaya-core/src/Access/DataPrivacy.php:54` | View and erase (anonymize) personal data. |
| `FieldSecurity` | final class | `packages/xplaya-core/src/Access/FieldSecurity.php:41` | Plain read/edit boolean per role and field, matching EspoCRM. $rolesWithAccessToThisRow MUST already be the row-scoped result of ScopeResolverInterface::rolesWithAccessToRow() - this clas... |
| `GlobalPermissionResolver` | final class | `packages/xplaya-core/src/Access/GlobalPermissionResolver.php:30` | Resolves the role-level permissions of an actor. |
| `LabelResolver` | final class | `packages/xplaya-core/src/Access/LabelResolver.php:18` | See LabelResolverInterface's docblock for why this is not built on Symfony's Translation component. |
| `RowMapper` | final class | `packages/xplaya-core/src/Access/RowMapper.php:29` | The camelCase/snake_case boundary, and the place the field mask is actually applied to data. |
| `SchemaJob` | final class | `packages/xplaya-core/src/Access/SchemaJob.php:19` | The subject a Symfony\Component\Workflow\StateMachine transitions (Infrastructure/SchemaJobStateMachine) - plain PHP, no Symfony import, so it can be built and read from Admin/SchemaSynch... |
| `ScopeResolver` | final class | `packages/xplaya-core/src/Access/ScopeResolver.php:30` | First real implementation of the algorithm: a union of predicates, never a ranking of access levels. |
| ★ `UserContext` | final class | `packages/xplaya-core/src/Access/UserContext.php:12` | El actor de toda operación del motor: `userId`, `roleIds`, `teamIds` y `userType`. _(inferido)_ |

### Access/Exception

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| ★ `AccessDeniedException` | final class | `packages/xplaya-core/src/Access/Exception/AccessDeniedException.php:16` | None of the actor's roles grant access to the entity/action/row in question (ScopePredicate::$noAccess === true). |
| ★ `AccessException` | abstract class | `packages/xplaya-core/src/Access/Exception/AccessException.php:10` | Base abstracta (`RuntimeException`) de las excepciones de acceso a datos; la API las traduce a 403/404/422 vía `ApiExceptionListener`. _(inferido)_ |
| `AiUnavailableException` | final class | `packages/xplaya-core/src/Access/Exception/AiUnavailableException.php:12` | La IA no pudo responder: falta configurarla, el proveedor rechazó la llamada o la respuesta vino incompleta. |
| ★ `AssignmentNotAllowedException` | final class | `packages/xplaya-core/src/Access/Exception/AssignmentNotAllowedException.php:16` | The actor tried to assign a record to another user beyond what their role-level Assignment permission allows. |
| ★ `DataPrivacyNotAllowedException` | final class | `packages/xplaya-core/src/Access/Exception/DataPrivacyNotAllowedException.php:15` | The actor lacks the `dataPrivacy` global permission for this entity type Separate from AccessDeniedException on purpose: this is not a row/field-scope denial, it is the role-level gate th... |
| ★ `FieldNotAllowedException` | final class | `packages/xplaya-core/src/Access/Exception/FieldNotAllowedException.php:14` | A create/update was attempted with a field outside editableFields() for every role the actor has with access to the row. |
| ★ `FormulaException` | final class | `packages/xplaya-core/src/Access/Exception/FormulaException.php:26` | A computed field's formula failed - either FormulaEvaluatorInterface:: validate() rejected it when an administrator saved it (bad syntax, a reference to a field that does not exist), or e... |
| ★ `InvalidEnumValueException` | final class | `packages/xplaya-core/src/Access/Exception/InvalidEnumValueException.php:20` | Un valor no está en el catálogo activo del campo Enum - tirada por RowMapper::toColumns(), la misma validación de FORMA que InvalidFieldFormatException (todo lo anterior en el motor era d... |
| ★ `InvalidFieldFormatException` | final class | `packages/xplaya-core/src/Access/Exception/InvalidFieldFormatException.php:27` | Un valor no calza con el FieldFormat declarado del campo (Teléfono/ Correo/Link) - tirada por RowMapper::toColumns(), la primera validación de FORMA que este motor aplica a un valor (todo... |
| ★ `InvalidFieldPatternException` | final class | `packages/xplaya-core/src/Access/Exception/InvalidFieldPatternException.php:24` | Un valor PRESENTE no cumple `FieldDefinition::$validationPattern` - tirada por RowMapper::toColumns(), igual criterio que InvalidFieldFormatException (a la que acompaña, no reemplaza: un... |
| ★ `RequiredFieldMissingException` | final class | `packages/xplaya-core/src/Access/Exception/RequiredFieldMissingException.php:21` | Un campo "Requerido" (regla de NEGOCIO, separada de nullable/NOT NULL en la base) llegó vacío o ausente y no tiene un valor de respaldo (requiredDefault) configurado - tirada por RowMappe... |
| ★ `TeamOutOfScopeException` | final class | `packages/xplaya-core/src/Access/Exception/TeamOutOfScopeException.php:13` | create/edit with access level 'team' trying to assign the record to a team the actor does not belong to. |
| ★ `UnknownEntityException` | final class | `packages/xplaya-core/src/Access/Exception/UnknownEntityException.php:10` | El nombre de entidad no existe; la API responde 404. _(inferido)_ |

### Access/Meta

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `DateDisplayFormat` | enum | `packages/xplaya-core/src/Access/Meta/DateDisplayFormat.php:31` | Cómo se muestra un valor de fecha en listado/detalle - un valor GLOBAL del sistema (Admin\SystemSettingsAdministrator::getDateFormat(), `/admin/settings`), nunca por campo: aplica por igu... |
| ★ `DatePrecision` | enum | `packages/xplaya-core/src/Access/Meta/DatePrecision.php:46` | Granularidad de un campo `FieldType::Date`. |
| ★ `DetailLayout` | final class | `packages/xplaya-core/src/Access/Meta/DetailLayout.php:32` | El árbol de filas/celdas que gobierna cómo se ven la vista de detalle y el formulario de alta/edición de una entidad - un layout COMPARTIDO entre ambos, nunca dos independientes (misma de... |
| ★ `DetailLayoutCell` | final class | `packages/xplaya-core/src/Access/Meta/DetailLayoutCell.php:28` | Una celda dentro de una fila de DetailLayout: un campo, un separador o un espaciador, con su ancho en doceavos (grid de 12 unidades, igual que las clases col-* de Bootstrap/Tabler) - nunc... |
| ★ `DetailLayoutRow` | final class | `packages/xplaya-core/src/Access/Meta/DetailLayoutRow.php:16` | Una fila de DetailLayout: sus celdas, en orden. |
| ★ `EntityMeta` | final class | `packages/xplaya-core/src/Access/Meta/EntityMeta.php:30` | Everything the engine knows about an entity - and the ONLY thing it knows. |
| ★ `FieldDefinition` | final class | `packages/xplaya-core/src/Access/Meta/FieldDefinition.php:23` | One field of an entity, and the ONE place the camelCase (logical) / snake_case (physical column) split lives - matching EspoCRM, where the ORM/API/metadata speak camelCase (`creditLimit`)... |
| ★ `FieldEnumOption` | final class | `packages/xplaya-core/src/Access/Meta/FieldEnumOption.php:29` | Un valor del catálogo de un campo `FieldType::Enum` administrado - $value es lo que efectivamente se guarda en la columna (el mismo VARCHAR de siempre, ver SchemaGateway::sqlTypeFor()), $... |
| ★ `FieldFormat` | enum | `packages/xplaya-core/src/Access/Meta/FieldFormat.php:41` | Pista de formato de entrada/salida para un campo `FieldType::String` - nunca aplica a otro tipo (validado en Admin\SchemaSynchronizer::addField()). |
| ★ `FieldType` | enum | `packages/xplaya-core/src/Access/Meta/FieldType.php:31` | Storage/serialization shape of a field, independent of both the SQL column type and any future frontend widget. |
| ★ `FieldVisibility` | enum | `packages/xplaya-core/src/Access/Meta/FieldVisibility.php:33` | How a field relates to the per-role field security mechanism (role_permission_field / FieldSecurityInterface). |
| `JunctionNaming` | final class | `packages/xplaya-core/src/Access/Meta/JunctionNaming.php:26` | The one convention a dedicated junction table's two columns follow, everywhere this engine writes or reads one: the entity name in snake_case, plus `_id` - e.g. |
| ★ `Layout` | final class | `packages/xplaya-core/src/Access/Meta/Layout.php:30` | Which fields a list view and a detail view show, and in what order - the "Layout" quarter of Cristian's Clase/Modelo/Layout/i18n proposal. |
| ★ `LinkTemplate` | enum | `packages/xplaya-core/src/Access/Meta/LinkTemplate.php:36` | Cómo un campo `FieldFormat::Link` construye su link clickeable"). |
| ★ `RelationDefinition` | final class | `packages/xplaya-core/src/Access/Meta/RelationDefinition.php:10` | Relación declarada de una entidad: nombre, tipo, entidad destino, tabla puente y visibilidad de los botones del panel de relacionados. _(inferido)_ |
| ★ `RelationType` | enum | `packages/xplaya-core/src/Access/Meta/RelationType.php:17` | Shape of a relation, for documentation/tooling purposes (the future Entity Manager UI, mainly) - relate() in DataAccessInterface does not branch on this today, it is told the relation nam... |
| `SchemaJobStatus` | enum | `packages/xplaya-core/src/Access/Meta/SchemaJobStatus.php:25` | The state of an asynchronous schema operation. |
| `TableNaming` | final class | `packages/xplaya-core/src/Access/Meta/TableNaming.php:28` | Del nombre lógico de una tabla al nombre físico. |
| `TimeDisplayFormat` | enum | `packages/xplaya-core/src/Access/Meta/TimeDisplayFormat.php:19` | Cómo se muestra un valor de hora en listado/detalle - mismo criterio que DateDisplayFormat: un valor GLOBAL (`/admin/settings`, Admin\SystemSettingsAdministrator::getTimeFormat()), aplica... |

### Access/Permission

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| ★ `AccessLevel` | enum | `packages/xplaya-core/src/Access/Permission/AccessLevel.php:10` | Alcance de un permiso de entidad: `no`, `own`, `team` o `all`. _(inferido)_ |
| ★ `Action` | enum | `packages/xplaya-core/src/Access/Permission/Action.php:10` | Acción sobre una entidad: `create`, `read`, `edit` o `delete`. _(inferido)_ |
| `DataPrivacyAction` | enum | `packages/xplaya-core/src/Access/Permission/DataPrivacyAction.php:13` | The two operations the `dataPrivacy` global permission gates. |
| ★ `GlobalPermission` | enum | `packages/xplaya-core/src/Access/Permission/GlobalPermission.php:27` | Role-level permissions: the ones that hang off no entity at all, taken from EspoCRM's own Role "Permissions" tab. |
| `GlobalPermissionValue` | enum | `packages/xplaya-core/src/Access/Permission/GlobalPermissionValue.php:17` | The values a role-level permission can take, matching EspoCRM's own vocabulary: yes/no for the boolean ones, all/team/no for the scoped ones. |
| ★ `UserType` | enum | `packages/xplaya-core/src/Access/Permission/UserType.php:10` | Tipo de actor: `regular` (persona) o `service` (credencial de servicio). _(inferido)_ |

### Access/Query

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| ★ `QueryCriteria` | final class | `packages/xplaya-core/src/Access/Query/QueryCriteria.php:14` | Filters/order/pagination requested by the caller for list() or relate(). |
| `QueryFragment` | final class | `packages/xplaya-core/src/Access/Query/QueryFragment.php:7` | Fragmento SQL parametrizado (`sql` + `parameters`) que expresa una condición de alcance. _(inferido)_ |
| ★ `ResultCollection` | final class | `packages/xplaya-core/src/Access/Query/ResultCollection.php:15` | Result of list()/relate(): rows with the field mask already applied (fields the actor cannot read simply do not appear in each row, they are never returned as null) plus the unpaginated t... |
| `ScopePredicate` | final class | `packages/xplaya-core/src/Access/Query/ScopePredicate.php:7` | Resultado de resolver un alcance: acceso total, denegado, o condicional con un `QueryFragment` y los roles que contribuyen. _(inferido)_ |

## 3. Schema

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `CompositeEntityMetaProvider` | final class | `packages/xplaya-core/src/Schema/CompositeEntityMetaProvider.php:46` | Combines the two origins that resolved the bootstrapping cycle with: EntityRegistry (code - User, Team, Role, Account, Contact, Task, and always the system entities) and DbEntityMetaProvi... |
| `DbEntityMetaProvider` | final class | `packages/xplaya-core/src/Schema/DbEntityMetaProvider.php:38` | The Phase 2 half of EntityMetaProviderInterface promised in EntityRegistry's own docblock: this one builds EntityMeta from `entity_definition` / `field_definition` rows instead of hand-wr... |
| ★ `EntityDefinition` | abstract class | `packages/xplaya-core/src/Schema/EntityDefinition.php:34` | A SOURCE of entity metadata - Phase 1's source, to be precise: one hand-written PHP class per fixed entity, holding what EspoCRM spreads across entityDefs, clientDefs, scopes, recordDefs... |
| `EntityRegistry` | final class | `packages/xplaya-core/src/Schema/EntityRegistry.php:23` | Phase 1's implementation of the metadata registry: it collects whatever EntityDefinition services are registered - core's six fixed entities plus whatever a client bundle contributes by t... |

### Schema/Definition

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `AccountDefinition` | final class | `packages/xplaya-core/src/Schema/Definition/AccountDefinition.php:15` | Definición en código de Account. No está registrada como servicio: hoy Account vive en la base; la usa `AccessLayerTest` como fixture. _(inferido)_ |
| `ContactDefinition` | final class | `packages/xplaya-core/src/Schema/Definition/ContactDefinition.php:15` | Definición en código de Contact. No está registrada como servicio: hoy Contact vive en la base; la usa `AccessLayerTest` como fixture. _(inferido)_ |
| `LabelDefinition` | final class | `packages/xplaya-core/src/Schema/Definition/LabelDefinition.php:29` | Etiquetas administrables desde el CRUD generico, igual que Role: una entidad definida en codigo, sin relaciones, expuesta por las mismas pantallas List/Detail/New/Edit que cualquier entid... |
| `RoleDefinition` | final class | `packages/xplaya-core/src/Schema/Definition/RoleDefinition.php:15` | Definición en código de la entidad Role (campos, relaciones, layout). Registrada como servicio. _(inferido)_ |
| `TaskDefinition` | final class | `packages/xplaya-core/src/Schema/Definition/TaskDefinition.php:15` | Definición en código de la entidad Task (campos, relaciones, layout). Registrada como servicio. _(inferido)_ |
| `TeamDefinition` | final class | `packages/xplaya-core/src/Schema/Definition/TeamDefinition.php:15` | Definición en código de la entidad Team (campos, relaciones, layout). Registrada como servicio. _(inferido)_ |
| `UserDefinition` | final class | `packages/xplaya-core/src/Schema/Definition/UserDefinition.php:22` | User does not support own/team scope in Phase 1 (a regular user cannot be assigned to a business team via entity_team semantics, and "own" would mean "a user's own user record", which is... |

## 4. Admin

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `MenuAdministrator` | final class | `packages/xplaya-core/src/Admin/MenuAdministrator.php:37` | The business logic behind creating/editing/deleting/moving items on `/admin/menu` - what used to be handled as "SQL a mano": crear un grupo nuevo, editar la etiqueta/ícono/requiresAdmin d... |
| `PermissionAdministrator` | final class | `packages/xplaya-core/src/Admin/PermissionAdministrator.php:31` | The business logic behind `/admin/permissions`: the matrix of entity x action x scope per role, field-level exceptions, and the role-level ("global") permissions - the frontend left for a... |
| `SchemaSynchronizer` | final class | `packages/xplaya-core/src/Admin/SchemaSynchronizer.php:52` | The one authorized path from "an administrator wants this" to "the table matches". Covers: creating an entity, adding a field when the operation is instant, and changing a field's type vi... |
| `SystemSettingsAdministrator` | final class | `packages/xplaya-core/src/Admin/SystemSettingsAdministrator.php:41` | La logica de negocio detras de "/admin/settings": hoy solo la moneda base, mas adelante idioma/decimales/formato de moneda/zona horaria/separadores/formato de fecha - todo lo que Cristian... |

### Admin/SetupIa

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `AiPlanGenerator` | final class | `packages/xplaya-core/src/Admin/SetupIa/AiPlanGenerator.php:18` | Pide el plan a la IA y lo revisa con las mismas reglas de siempre (parser y validador). |
| `OperationCatalog` | final class | `packages/xplaya-core/src/Admin/SetupIa/OperationCatalog.php:16` | La lista cerrada de operaciones que un plan puede pedir, con el tipo de cada argumento. |
| `OperationResult` | final class | `packages/xplaya-core/src/Admin/SetupIa/OperationResult.php:11` | Lo que pasó al ejecutar una operación del plan. |
| `PlanCheckResult` | final class | `packages/xplaya-core/src/Admin/SetupIa/PlanCheckResult.php:8` | Resultado de revisar el texto de un plan: el plan (si se pudo leer) y todos los problemas encontrados. |
| `PlanGenerationResult` | final class | `packages/xplaya-core/src/Admin/SetupIa/PlanGenerationResult.php:13` | Lo que devuelve el generador: el texto del plan para el editor y los problemas que aún tiene. |
| `PlanGeneratorInterface` | interface | `packages/xplaya-core/src/Admin/SetupIa/PlanGeneratorInterface.php:10` | Convierte la instrucción de una persona en un plan listo para revisar. |
| `PlanIssue` | final class | `packages/xplaya-core/src/Admin/SetupIa/PlanIssue.php:14` | Un problema encontrado al validar un plan de Setup IA. `$operationId` es null cuando el problema es del plan completo (JSON mal formado, demasiadas operaciones) y no de una operación punt... |
| `PlanOperation` | final class | `packages/xplaya-core/src/Admin/SetupIa/PlanOperation.php:13` | Una operación del plan, ya con la forma mínima verificada por SetupPlanParser (id, nombre de operación conocido, motivo y args del tipo correcto). |
| `PlanParseResult` | final class | `packages/xplaya-core/src/Admin/SetupIa/PlanParseResult.php:14` | Resultado de SetupPlanParser::parse(): o hay un plan (y entonces `issues` está vacío), o no lo hay y `issues` explica por qué. Nunca un plan a medias: con un solo problema de forma, Setup... |
| `PlanRun` | final class | `packages/xplaya-core/src/Admin/SetupIa/PlanRun.php:19` | El avance de un plan: el plan mismo más el resultado de cada operación ya intentada. |
| `SchemaSnapshot` | final class | `packages/xplaya-core/src/Admin/SetupIa/SchemaSnapshot.php:26` | La "foto" del esquema que se le entrega a la IA y que el validador usa como punto de partida: solo estructura (entidades, campos, valores de Lista, relaciones, fórmula), jamás registros n... |
| `SchemaSnapshotBuilder` | final class | `packages/xplaya-core/src/Admin/SetupIa/SchemaSnapshotBuilder.php:29` | Arma la foto del esquema desde el mismo catálogo que xPlaya usa para funcionar (EntityMetaProviderInterface). |
| `SchemaSnapshotSource` | interface | `packages/xplaya-core/src/Admin/SetupIa/SchemaSnapshotSource.php:8` | De dónde sale la foto del esquema. |
| `SetupPlan` | final class | `packages/xplaya-core/src/Admin/SetupIa/SetupPlan.php:12` | El plan que devuelve la IA (o que el usuario edita): una lista ordenada de operaciones más las listas de supuestos y de lo que xPlaya no puede hacer. |
| `SetupPlanChecker` | final class | `packages/xplaya-core/src/Admin/SetupIa/SetupPlanChecker.php:13` | Revisa el texto de un plan de punta a punta, sin ejecutar nada: lo lee (V1-V4) y, si se pudo leer, lo valida contra el esquema real de este momento (V5-V15). |
| `SetupPlanExecutor` | final class | `packages/xplaya-core/src/Admin/SetupIa/SetupPlanExecutor.php:28` | Ejecuta un plan ya validado, UNA operación por llamada, traduciendo cada operación del catálogo al método público de SchemaSynchronizer que corresponde. |
| `SetupPlanParser` | final class | `packages/xplaya-core/src/Admin/SetupIa/SetupPlanParser.php:14` | Lee el JSON de un plan y verifica solo su FORMA (reglas V1 a V4 del contrato): JSON válido, claves presentes, operaciones del catálogo, argumentos completos y del tipo correcto, ids sin r... |
| `SetupPlanPrompt` | final class | `packages/xplaya-core/src/Admin/SetupIa/SetupPlanPrompt.php:14` | Arma lo que se le envía a la IA. Tres partes: el texto de sistema (qué es xPlaya y qué formato de plan se espera, ambos en Resources/setup_ia), la foto del esquema actual y la instrucción... |
| `SetupPlanValidator` | final class | `packages/xplaya-core/src/Admin/SetupIa/SetupPlanValidator.php:30` | Revisa un plan YA bien formado (SetupPlanParser cubrió V1-V4) contra la foto del esquema, sin tocar la base: recorre las operaciones en orden sobre un SimulatedSchema, de modo que cada un... |
| `SimulatedSchema` | final class | `packages/xplaya-core/src/Admin/SetupIa/SimulatedSchema.php:14` | El esquema "tal como quedaría" mientras SetupPlanValidator recorre un plan: arranca como copia de la foto (SchemaSnapshot) y cada operación sin errores le aplica su efecto, de modo que la... |

## 5. Infrastructure

### Infrastructure/Ai

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `AnthropicCompletion` | final class | `packages/xplaya-core/src/Infrastructure/Ai/AnthropicCompletion.php:26` | Messages API de Anthropic con el cliente HTTP de Symfony. |
| `ConfiguredAiCompletion` | final class | `packages/xplaya-core/src/Infrastructure/Ai/ConfiguredAiCompletion.php:22` | Elige el proveedor de IA según la variable de entorno AI_PROVIDER: |
| `OpenRouterCompletion` | final class | `packages/xplaya-core/src/Infrastructure/Ai/OpenRouterCompletion.php:23` | OpenRouter (openrouter.ai): una sola API compatible con la de OpenAI que da acceso a modelos de muchos proveedores. |

### Infrastructure/Formula

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `ComputedFieldFunctions` | final class | `packages/xplaya-core/src/Infrastructure/Formula/ComputedFieldFunctions.php:24` | The fixed, code-reviewed function catalogue computed fields can call - this IS the security boundary FormulaEvaluatorInterface's docblock describes, not a list checked at runtime against... |
| `SymfonyFormulaEvaluator` | final class | `packages/xplaya-core/src/Infrastructure/Formula/SymfonyFormulaEvaluator.php:74` | Real implementation of FormulaEvaluatorInterface, wrapping Symfony's ExpressionLanguage. |

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `IdGenerator` | final class | `packages/xplaya-core/src/Infrastructure/IdGenerator.php:26` | Generates application-side record ids, matching EspoCRM's own id shape: a short random string, generated in PHP before the INSERT, never an AUTO_INCREMENT column. |
| `SchemaJobStateMachine` | final class | `packages/xplaya-core/src/Infrastructure/SchemaJobStateMachine.php:26` | The real Symfony\Component\Workflow state machine behind a schema job's status. |
| `SymfonyLockAdapter` | final class | `packages/xplaya-core/src/Infrastructure/SymfonyLockAdapter.php:24` | Real Symfony Lock (CLAUDE.md regla 13 - this is the only class that imports Symfony\Component\Lock). |

### Infrastructure/Messenger

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `BackfillFieldBatchHandler` | final class | `packages/xplaya-core/src/Infrastructure/Messenger/BackfillFieldBatchHandler.php:29` | Processes one batch of a field type-change backfill and, if rows remain, dispatches the next one itself - this is the self-requeuing loop, not a single job holding a connection open for a... |
| `BackfillFieldBatchMessage` | final class | `packages/xplaya-core/src/Infrastructure/Messenger/BackfillFieldBatchMessage.php:14` | One batch of a field type-change backfill. |
| `MessengerSchemaJobDispatcher` | final class | `packages/xplaya-core/src/Infrastructure/Messenger/MessengerSchemaJobDispatcher.php:17` | The real Symfony Messenger dispatch behind SchemaJobDispatcherInterface. |

### Infrastructure/Persistence

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `DataPrivacyLogGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/DataPrivacyLogGateway.php:21` | Plain PDO, like PdoPermissionGateway and ServiceCredentialGateway: one small fixed-shape statement, no query builder needed. |
| `DbalEntityGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/DbalEntityGateway.php:22` | Doctrine DBAL as a parameterized query builder - never the ORM, never lazy-loaded associations. |
| `DefaultRolePermissionGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/DefaultRolePermissionGateway.php:17` | Plain PDO over xplaya_role and xplaya_role_permission, same reasoning as RelationGateway/EntityFormulaGateway/SchemaGateway: fixed, simply-keyed queries over the schema/permission catalog... |
| `EntityFormulaGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/EntityFormulaGateway.php:16` | Plain PDO over xplaya_entity_formula, same reasoning as SchemaGateway/PdoPermissionGateway: fixed, simply-keyed queries over the schema catalog's own tables, no need for Doctrine DBAL. |
| `HumanUserGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/HumanUserGateway.php:17` | Plain PDO, like ServiceCredentialGateway and for the same reason: small, fixed-shape queries. |
| `PdoExecutedSetupPlanGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoExecutedSetupPlanGateway.php:15` | PDO directo sobre xplaya_setup_plan_run, mismo criterio que PdoSystemSettingGateway: tabla chica, de forma fija, sin ACL de fila. |
| `PdoFactory` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoFactory.php:19` | The single point where the DBAL connection is unwrapped into a native PDO handle, so the permission gateway keeps its plain-PDO implementation while the app still has one connection, one... |
| `PdoFieldEnumValueGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoFieldEnumValueGateway.php:16` | Plain PDO sobre xplaya_field_enum_value, misma razón que PdoLayoutGateway/EntityFormulaGateway: tabla chica, de forma fija, sin necesidad de Doctrine DBAL. |
| `PdoLabelGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoLabelGateway.php:32` | Plain PDO implementation, same rationale as PdoPermissionGateway: a small, fixed-shape table with no need for Doctrine DBAL. |
| `PdoLayoutGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoLayoutGateway.php:16` | Plain PDO sobre xplaya_entity_layout, misma razón que EntityFormulaGateway: tabla chica, de forma fija, sin necesidad de Doctrine DBAL. |
| `PdoListLayoutGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoListLayoutGateway.php:22` | Plain PDO sobre xplaya_entity_list_layout, misma razon que PdoLayoutGateway: tabla chica, de forma fija, sin necesidad de Doctrine DBAL. |
| `PdoMenuGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoMenuGateway.php:23` | Plain PDO sobre xplaya_menu_item, mismo patron que PdoLabelGateway: tabla chica, de forma fija, sin necesidad de Doctrine DBAL. Memoiza todas las filas por instancia - misma garantia de v... |
| `PdoPermissionGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoPermissionGateway.php:17` | Plain PDO implementation - the permission engine's own tables are read with fixed, simply-keyed queries, so there is no need to bring in Doctrine DBAL here even before it is installed. |
| `PdoRelationButtonLayoutGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoRelationButtonLayoutGateway.php:16` | Plain PDO sobre xplaya_relation_button_layout, misma razón que PdoSmallListLayoutGateway: tabla chica, de forma fija, sin necesidad de Doctrine DBAL. |
| `PdoSmallDetailLayoutGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoSmallDetailLayoutGateway.php:16` | Plain PDO sobre xplaya_entity_small_detail_layout, misma razón que PdoLayoutGateway: tabla chica, de forma fija, sin necesidad de Doctrine DBAL. |
| `PdoSmallListLayoutGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoSmallListLayoutGateway.php:20` | Plain PDO sobre xplaya_entity_small_list_layout, misma razon que PdoListLayoutGateway: tabla chica, de forma fija, sin necesidad de Doctrine DBAL. |
| `PdoSystemSettingGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoSystemSettingGateway.php:19` | Plain PDO sobre xplaya_system_setting, misma razon que PdoLayoutGateway/PdoLabelGateway: tabla chica, de forma fija, sin necesidad de Doctrine DBAL. A diferencia de esas dos, esta tabla t... |
| `RelationGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/RelationGateway.php:16` | Plain PDO over xplaya_relation_definition, same reasoning as EntityFormulaGateway/SchemaGateway: fixed, simply-keyed queries over the schema catalog's own tables, no need for Doctrine DBAL. |
| `RolePermissionAdminGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/RolePermissionAdminGateway.php:23` | Plain PDO over xplaya_role (read-only here) and the three permission catalog tables - same reasoning as RelationGateway/EntityFormulaGateway/SchemaGateway/DefaultRolePermissionGateway: fi... |
| `SchemaGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/SchemaGateway.php:28` | Plain PDO, same reasoning as PdoPermissionGateway: the schema catalog's own tables are read and written with fixed, simply-keyed queries, so there is no need for Doctrine DBAL here. |
| `ServiceCredentialGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/ServiceCredentialGateway.php:18` | Plain PDO, like PdoPermissionGateway and for the same reason: every query here is small and fixed-shape, a query builder buys nothing. |

## 6. Security

### Security/Human

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `HumanUserProvider` | final class | `packages/xplaya-core/src/Security/Human/HumanUserProvider.php:23` | Resolves the `main` firewall's form login into an XplayaUser. |
| `XplayaUser` | final class | `packages/xplaya-core/src/Security/Human/XplayaUser.php:28` | The human counterpart to ServiceCredentialUser - the second real implementer of XplayaUserInterface. |

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `RecordReference` | final class | `packages/xplaya-core/src/Security/RecordReference.php:15` | What you hand to isGranted()/denyAccessUnlessGranted() when asking about one specific record: its entity type plus the raw row already fetched. |
| ★ `UserContextFactory` | final class | `packages/xplaya-core/src/Security/UserContextFactory.php:20` | Turns Symfony's authenticated token into the engine's UserContext. |
| `XplayaUserInterface` | interface | `packages/xplaya-core/src/Security/XplayaUserInterface.php:16` | What the engine needs from whatever the app calls "the logged-in user". Deliberately narrow: core does not own authentication, sessions, password hashing or the User entity's persistence... |
| `XplayaVoter` | final class | `packages/xplaya-core/src/Security/XplayaVoter.php:26` | Exposes the permission engine through Symfony's own security contract, so that #[IsGranted], denyAccessUnlessGranted() and is_granted() in Twig all answer from OUR role matrix. |

### Security/ServiceCredential

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `ApiTokenCodec` | final class | `packages/xplaya-core/src/Security/ServiceCredential/ApiTokenCodec.php:22` | Generates and verifies service-credential tokens as selector + verifier. |
| `ApiTokenHandler` | final class | `packages/xplaya-core/src/Security/ServiceCredential/ApiTokenHandler.php:25` | Resolves the bearer token on the `api` firewall into a UserBadge wrapping ServiceCredentialUser. |
| `GeneratedApiToken` | final class | `packages/xplaya-core/src/Security/ServiceCredential/GeneratedApiToken.php:14` | The one moment a service credential's secret exists in plaintext: right after generation, to be shown to whoever is provisioning it (a console command today). |
| `ServiceCredentialUser` | final class | `packages/xplaya-core/src/Security/ServiceCredential/ServiceCredentialUser.php:25` | The first real implementer of XplayaUserInterface (until now only the interface and its factory existed). |

## 7. Http

### Http/Controller

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `CreateEntityController` | final class | `packages/xplaya-core/src/Http/Controller/CreateEntityController.php:26` | POST /api/entities/{type}. The request body is passed to DataAccess::create() exactly as decoded - logical (camelCase) field names in, same names the payload was built from. |
| `DashboardController` | final class | `packages/xplaya-core/src/Http/Controller/DashboardController.php:23` | The welcome page behind login - deliberately empty of business data. |
| `DeleteEntityController` | final class | `packages/xplaya-core/src/Http/Controller/DeleteEntityController.php:19` | DELETE /api/entities/{type}/{id} - soft delete, per CLAUDE.md rule 9: never a real DELETE. |
| `EntityAssignController` | final class | `packages/xplaya-core/src/Http/Controller/EntityAssignController.php:37` | POST /entities/{type}/{id}/assign - reassigns "Usuario asignado" from the fixed audit strip on the detail view (EntityDetailPageController), without going through the full edit form. |
| `EntityBulkDeletePageController` | final class | `packages/xplaya-core/src/Http/Controller/EntityBulkDeletePageController.php:47` | POST /entities/{type}/bulk-delete - version masiva de EntityDeletePageController::__invoke(), misma logica de a un registro repetida N veces: cada id pasa por DataAccess::delete() por sep... |
| `EntityBulkRunFormulaPageController` | final class | `packages/xplaya-core/src/Http/Controller/EntityBulkRunFormulaPageController.php:58` | POST /entities/{type}/bulk-run-formula - segunda acción masiva de a pedido de Cristian: "agrega... la opción para ejecutar la fórmula de la entidad en los registros seleccionados". Vuelve... |
| `EntityCreatePageController` | final class | `packages/xplaya-core/src/Http/Controller/EntityCreatePageController.php:64` | GET/POST /entities/{type}/new - the human-facing twin of CreateEntityController. |
| `EntityDeletePageController` | final class | `packages/xplaya-core/src/Http/Controller/EntityDeletePageController.php:37` | POST /entities/{type}/{id}/delete - the human-facing twin of DeleteEntityController. |
| `EntityDetailPageController` | final class | `packages/xplaya-core/src/Http/Controller/EntityDetailPageController.php:44` | GET /entities/{type}/{id} - the human-facing twin of FindEntityController. |
| `EntityEditPageController` | final class | `packages/xplaya-core/src/Http/Controller/EntityEditPageController.php:92` | GET/POST /entities/{type}/{id}/edit - the human-facing twin of UpdateEntityController. |
| `EntityExportController` | final class | `packages/xplaya-core/src/Http/Controller/EntityExportController.php:66` | GET /entities/{type}/export - exporta a CSV el mismo conjunto de filas y columnas que EntityListPageController mostrarfa para esta busqueda ('q'), pero SIN el limite de pagina (MAX_LIMIT=... |
| `EntityListPageController` | final class | `packages/xplaya-core/src/Http/Controller/EntityListPageController.php:44` | GET /entities/{type} - the human-facing twin of ListEntitiesController, rendered as an HTML table instead of JSON. Same entity-agnostic shape: one controller, every registered entity, {ty... |
| `EntityPickerSearchController` | final class | `packages/xplaya-core/src/Http/Controller/EntityPickerSearchController.php:63` | GET /entities/{type}/picker?q=... - the JSON search this actor's own relation pickers call: a modal to choose one record for a BelongsTo field, or several for a HasMany table. |
| `EntityRelationAttachController` | final class | `packages/xplaya-core/src/Http/Controller/EntityRelationAttachController.php:49` | POST /entities/{type}/{id}/relations/{relationName}/attach - the "Seleccionar registros relacionados" button on a related-records table. |
| `EntityRelationDetachController` | final class | `packages/xplaya-core/src/Http/Controller/EntityRelationDetachController.php:42` | POST /entities/{type}/{id}/relations/{relationName}/detach - the "Quitar" button per row of a related-records table, the natural complement of EntityRelationAttachController - same two re... |
| `EntityTeamsController` | final class | `packages/xplaya-core/src/Http/Controller/EntityTeamsController.php:40` | POST /entities/{type}/{id}/teams - sets "Equipos" to exactly the submitted list from the fixed audit strip on the detail view (EntityDetailPageController). |
| `FindEntityController` | final class | `packages/xplaya-core/src/Http/Controller/FindEntityController.php:24` | GET /api/entities/{type}/{id}. find() returning null and the entity type not existing are both a 404 - deliberately not distinguished from one another, on the same logic DataAccess itself... |
| `ListEntitiesController` | final class | `packages/xplaya-core/src/Http/Controller/ListEntitiesController.php:30` | GET /api/entities/{type} - one controller, every registered entity. |
| `LocaleSwitchController` | final class | `packages/xplaya-core/src/Http/Controller/LocaleSwitchController.php:25` | Cambia el idioma activo de la sesion y vuelve a la pagina de origen - mismo espiritu que el toggle de tema claro/oscuro (backend/assets/app.js), pero del lado del servidor porque las etiq... |
| `LoginController` | final class | `packages/xplaya-core/src/Http/Controller/LoginController.php:26` | login_path and check_path are the SAME route on purpose, but the route itself must accept both GET and POST - restricting it to GET makes the router itself throw MethodNotAllowedHttpExcep... |
| `MenuAdminCreateGroupController` | final class | `packages/xplaya-core/src/Http/Controller/MenuAdminCreateGroupController.php:29` | POST /admin/menu/groups - crea un grupo de nivel superior nuevo (kind='group'), visible, al final. |
| `MenuAdminCreateLinkController` | final class | `packages/xplaya-core/src/Http/Controller/MenuAdminCreateLinkController.php:28` | POST /admin/menu/links - crea un link personalizado de nivel superior nuevo (kind='link'), visible, al final: una URL cualquiera (interna, empezando con "/", o externa, "http(s)://...") q... |
| `MenuAdminDeleteController` | final class | `packages/xplaya-core/src/Http/Controller/MenuAdminDeleteController.php:28` | POST /admin/menu/{id}/delete - borrado lógico (regla 9) de un item de menú, sea grupo, entidad o ruta. |
| `MenuAdminEditItemController` | final class | `packages/xplaya-core/src/Http/Controller/MenuAdminEditItemController.php:33` | GET/POST /admin/menu/{id}/edit - lo único que un item de menú ya creado puede seguir cambiando sin afectar su identidad (mismo criterio que regla 11 aplica a un campo de entidad): etiquet... |
| `MenuAdminListController` | final class | `packages/xplaya-core/src/Http/Controller/MenuAdminListController.php:29` | GET /admin/menu - la pantalla de administracion del menu: mostrar/ocultar cada item y arrastrar para reordenar (dentro de su misma lista - nivel superior, o los hijos de un grupo puntual,... |
| `MenuAdminMoveController` | final class | `packages/xplaya-core/src/Http/Controller/MenuAdminMoveController.php:31` | POST /admin/menu/{id}/move - mueve un item 'entity'/ 'route' hacia un grupo puntual, o de vuelta al nivel superior (group_id vacío). |
| `MenuAdminReorderController` | final class | `packages/xplaya-core/src/Http/Controller/MenuAdminReorderController.php:31` | POST /admin/menu/reorder - lo que dispara el JS de admin/menu/list.html.twig al soltar un item arrastrado (assets/app.js, SortableJS). |
| `MenuAdminToggleVisibleController` | final class | `packages/xplaya-core/src/Http/Controller/MenuAdminToggleVisibleController.php:28` | POST /admin/menu/{id}/toggle-visible - el interruptor mostrar/ocultar de una fila puntual, mismo patron POST+CSRF+redirect que SchemaToggleCustomizableController. |
| `PermissionFieldExceptionsPageController` | final class | `packages/xplaya-core/src/Http/Controller/PermissionFieldExceptionsPageController.php:38` | GET/POST /admin/permissions/roles/{role}/entities/{entity}/fields - las excepciones de campo: por defecto un campo se hereda del permiso de su entidad, y esta pantalla es donde se declara... |
| `PermissionGlobalSaveController` | final class | `packages/xplaya-core/src/Http/Controller/PermissionGlobalSaveController.php:34` | POST /admin/permissions/roles/{role}/global - guarda los 8 permisos globales del rol de una sola vez. |
| `PermissionMatrixSaveController` | final class | `packages/xplaya-core/src/Http/Controller/PermissionMatrixSaveController.php:29` | POST /admin/permissions/roles/{role}/matrix - guarda de una sola vez la matriz entidad x acción del rol (PermissionRolePageController la muestra). |
| `PermissionOverviewPageController` | final class | `packages/xplaya-core/src/Http/Controller/PermissionOverviewPageController.php:24` | GET /admin/permissions - el picker de roles: la puerta de entrada a la administración completa de permisos que quedaba pendiente (matriz entidad x acción x alcance, excepciones de campo,... |
| `PermissionRolePageController` | final class | `packages/xplaya-core/src/Http/Controller/PermissionRolePageController.php:35` | GET /admin/permissions/roles/{role} - la pantalla principal de un rol: la matriz entidad x acción x alcance y los 8 permisos globales, cada una su propio <form> y su propio controlador de... |
| `SchemaAddFieldPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaAddFieldPageController.php:36` | GET/POST /admin/schema/entities/{entity}/fields/new - el equivalente web de xplaya:schema:add-field, sobre el mismo SchemaSynchronizer::addField() que el comando de consola. |
| `SchemaAddRelationPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaAddRelationPageController.php:48` | GET/POST /admin/schema/entities/{entity}/relations/new - la administración de relaciones pedida, modelada en el estilo de EspoCRM's Entity Manager (https://docs.espocrm.com/administration... |
| `SchemaContractFieldTypePageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaContractFieldTypePageController.php:35` | POST /admin/schema/entities/{entity}/type-change-jobs/{job}/contract - el equivalente web de `xplaya:schema:contract-field-type`: deprecia el campo viejo de un cambio de tipo ya "applied"... |
| `SchemaCreateEntityPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaCreateEntityPageController.php:33` | GET/POST /admin/schema/entities/new - el equivalente web de xplaya:schema:create-entity, llamando al MISMO SchemaSynchronizer::createEntity() que el comando de consola, sin duplicar ningu... |
| `SchemaDeleteEntityController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaDeleteEntityController.php:38` | POST /admin/schema/entities/{entity}/delete - borrado lógico de una entidad creada por el Entity Manager (SchemaSynchronizer::deleteEntity(), CLAUDE.md regla 9). |
| `SchemaDeleteFieldController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaDeleteFieldController.php:29` | POST /admin/schema/entities/{entity}/fields/{field}/delete - borrado lógico de un campo (SchemaSynchronizer::deleteField(), regla 9). |
| `SchemaDeleteRelationController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaDeleteRelationController.php:39` | POST /admin/schema/entities/{entity}/relations/{relation}/delete - borrado lógico de una relación (SchemaSynchronizer::deleteRelation(), regla 9). |
| `SchemaEditFieldPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEditFieldPageController.php:44` | GET/POST /admin/schema/entities/{entity}/fields/{field}/edit - lo único que un administrador puede seguir cambiando de un campo ya creado (regla 11: nombre lógico y tipo, congelados para... |
| `SchemaEnableCustomizationController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEnableCustomizationController.php:31` | POST /admin/schema/entities/{entity}/customization/enable - el botón "Habilitar personalización" para una entidad de código (EntityRegistry: Account, Contact, Task, User, Team, Role) que... |
| `SchemaEntityDetailPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityDetailPageController.php:49` | GET /admin/schema/entities/{entity} - todos los campos de una entidad, incluidos los que el CRUD de registros nunca muestra: System (id, timestamps), Internal (User.passwordHash, User.isA... |
| `SchemaEntityFormulaPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityFormulaPageController.php:42` | GET/POST /admin/schema/entities/{entity}/formula - la pantalla "Fórmulas" del detalle de entidad, sobre SchemaSynchronizer::setEntityFormula(). |
| `SchemaEntityLayoutDetailPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityLayoutDetailPageController.php:36` | GET /admin/schema/entities/{entity}/layout/detail - la pantalla "Detalle" del hub "Layout" (SchemaEntityLayoutHubPageController): arrastrar campos para organizarlos en filas y columnas (g... |
| `SchemaEntityLayoutDetailSaveController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityLayoutDetailSaveController.php:31` | POST /admin/schema/entities/{entity}/layout/detail - lo que dispara el botón "Guardar" de entity_layout_detail.html.twig al leer el estado de GridStack (grid.save()). |
| `SchemaEntityLayoutListPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityLayoutListPageController.php:55` | GET/POST /admin/schema/entities/{entity}/layout/list - la pantalla "Lista" del hub "Layout" (SchemaEntityLayoutHubPageController, ): qué campos muestra la vista LISTA de esta entidad, y e... |
| `SchemaEntityLayoutRelationsPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityLayoutRelationsPageController.php:61` | GET/POST /admin/schema/entities/{entity}/layout/relations - a diferencia de "Lista compacta" (SchemaEntityLayoutSmallListPageController, layout/small-list), que fija el default GLOBAL de... |
| `SchemaEntityLayoutSmallDetailPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityLayoutSmallDetailPageController.php:34` | GET /admin/schema/entities/{entity}/layout/small-detail - arrastrar campos para organizar el formulario COMPACTO que se usa dentro del modal de crear/editar un hijo desde la vista de un p... |
| `SchemaEntityLayoutSmallDetailSaveController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityLayoutSmallDetailSaveController.php:25` | POST /admin/schema/entities/{entity}/layout/small-detail - copia deliberada de SchemaEntityLayoutDetailSaveController, apuntando a SchemaSynchronizer::setSmallDetailLayout() en vez de set... |
| `SchemaEntityLayoutSmallListPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityLayoutSmallListPageController.php:55` | GET/POST /admin/schema/entities/{entity}/layout/small-list - qué campos muestra la tabla COMPACTA de esta entidad cuando aparece como hijo en el panel de registros relacionados de un padr... |
| `SchemaFieldEnumSourceController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaFieldEnumSourceController.php:39` | POST /admin/schema/entities/{entity}/fields/{field}/enum-source - fija o borra la entidad fuente de un campo Lista), alternativa al catálogo manual de valores que ya administra SchemaFiel... |
| `SchemaFieldEnumValueDeleteController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaFieldEnumValueDeleteController.php:28` | POST /admin/schema/entities/{entity}/fields/{field}/enum-values/{valueId}/delete - borrado lógico (regla 9, SchemaSynchronizer::deleteEnumValue()). |
| `SchemaFieldEnumValuesPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaFieldEnumValuesPageController.php:41` | GET/POST /admin/schema/entities/{entity}/fields/{field}/enum-values - catálogo de valores de un campo "Lista"/enumValuesForField()). |
| `SchemaFieldTypeChangePageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaFieldTypeChangePageController.php:54` | GET/POST /admin/schema/entities/{entity}/fields/{field}/change-type - el equivalente web de `xplaya:schema:change-field-type`: arranca el expand-and-contract sobre SchemaSynchronizer::cha... |
| `SchemaOverviewPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaOverviewPageController.php:36` | GET /admin/schema/entities - el Entity Manager real, a diferencia del CRUD de registros: lista TODAS las entidades que EntityMetaProviderInterface::all() conoce hoy (escritas a mano via E... |
| `SchemaToggleCustomizableController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaToggleCustomizableController.php:30` | POST /admin/schema/entities/{entity}/customization/toggle - enciende o apaga is_customizable sobre una entidad YA administrada (creada de una con createEntity(), o abierta con enableCusto... |
| `SchemaToggleEditableByDefaultController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaToggleEditableByDefaultController.php:30` | POST /admin/schema/entities/{entity}/editable-by-default/toggle - enciende o apaga edit_by_default sobre una entidad YA administrada del Entity Manager (SchemaSynchronizer::setEditableByD... |
| `SchemaTypeChangeJobPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaTypeChangeJobPageController.php:31` | GET /admin/schema/entities/{entity}/type-change-jobs/{job} - el equivalente web de `xplaya:schema:job-status`: muestra en qué quedó el backfill de un cambio de tipo (SchemaJob, la misma f... |
| `SetupIaGenerateController` | final class | `packages/xplaya-core/src/Http/Controller/SetupIaGenerateController.php:26` | POST /admin/setup-ia/generate - paso 1: la IA propone un plan a partir de la instrucción. |
| `SetupIaPageController` | final class | `packages/xplaya-core/src/Http/Controller/SetupIaPageController.php:27` | GET /admin/setup-ia - la pantalla "Setup IA": instrucción, plan, aceptar/modificar y ejecutar. |
| `SetupIaResetController` | final class | `packages/xplaya-core/src/Http/Controller/SetupIaResetController.php:17` | POST /admin/setup-ia/reset - descarta el plan de la sesión ("Nuevo plan"). |
| `SetupIaResumeController` | final class | `packages/xplaya-core/src/Http/Controller/SetupIaResumeController.php:24` | POST /admin/setup-ia/resume - después de un fallo, el usuario corrige el plan y reanuda. |
| `SetupIaStartController` | final class | `packages/xplaya-core/src/Http/Controller/SetupIaStartController.php:25` | POST /admin/setup-ia/start - acepta un plan: lo vuelve a revisar con las mismas reglas que "Validar" y, si no tiene errores, lo deja en la sesión como un plan sin ejecutar. |
| `SetupIaStepController` | final class | `packages/xplaya-core/src/Http/Controller/SetupIaStepController.php:25` | POST /admin/setup-ia/step - ejecuta UNA operación del plan de la sesión (la siguiente pendiente, o reintenta la fallida) y devuelve el avance. |
| `SetupIaValidateController` | final class | `packages/xplaya-core/src/Http/Controller/SetupIaValidateController.php:22` | POST /admin/setup-ia/validate - revisa el texto de un plan contra el esquema real sin guardar ni ejecutar nada. |
| `SystemSettingsPageController` | final class | `packages/xplaya-core/src/Http/Controller/SystemSettingsPageController.php:62` | GET/POST /admin/settings - "Configuración general": hoy solo la moneda base, el primer valor GLOBAL del sistema. |
| `UpdateEntityController` | final class | `packages/xplaya-core/src/Http/Controller/UpdateEntityController.php:26` | PATCH /api/entities/{type}/{id}. DataAccess::update() throws AccessDeniedException identically whether the row does not exist or exists outside the actor's reach - this controller does no... |

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `EntityFormField` | final class | `packages/xplaya-core/src/Http/EntityFormField.php:14` | One input to render on an entity's create/edit form. |
| `EntityFormFields` | final class | `packages/xplaya-core/src/Http/EntityFormFields.php:41` | Turns an entity's detailFields into the list of inputs the create/edit templates render. |
| `Labels` | final class | `packages/xplaya-core/src/Http/Labels.php:21` | Punto unico de resolucion de etiquetas para la capa Http: controladores/EntityFormFields y Twig\LabelExtension pasan por aca en vez de hablarle directo a LabelResolverInterface, para no r... |
| `LocaleContext` | final class | `packages/xplaya-core/src/Http/LocaleContext.php:19` | El idioma activo para esta request: un valor de sesion, igual de simple que el toggle de tema claro/oscuro (backend/assets/app.js) pero del lado del servidor, porque las etiquetas se resu... |
| `MenuBuilder` | final class | `packages/xplaya-core/src/Http/MenuBuilder.php:37` | Arma el arbol que _app_layout.html.twig termina pintando, a partir de MenuGatewayInterface::findTree(). |

### Http/EventListener

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `ApiExceptionListener` | final class | `packages/xplaya-core/src/Http/EventListener/ApiExceptionListener.php:34` | Translates the engine's own exceptions into HTTP codes, in one place instead of a try/catch repeated in five controllers. |

### Http/Menu

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `MenuNode` | final class | `packages/xplaya-core/src/Http/Menu/MenuNode.php:14` | Un nodo ya resuelto del menu: etiqueta ya traducida, href ya armado, estado activo ya calculado - _app_layout.html.twig solo itera y pinta, no decide nada (mismo reparto de responsabilida... |

### Http/SetupIa

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `SetupIaPayload` | final class | `packages/xplaya-core/src/Http/SetupIa/SetupIaPayload.php:19` | Lee el cuerpo JSON de las solicitudes de la pantalla Setup IA y verifica su token CSRF (viaja dentro del JSON, igual que en SchemaEntityLayoutDetailSaveController). |
| `SetupIaPresenter` | final class | `packages/xplaya-core/src/Http/SetupIa/SetupIaPresenter.php:11` | Arma los arreglos que la pantalla Setup IA recibe como JSON. |
| `SetupIaRunStore` | final class | `packages/xplaya-core/src/Http/SetupIa/SetupIaRunStore.php:15` | El avance del plan en ejecución vive en la sesión del administrador: sin tabla nueva y sin historial (decisión del contrato del Setup IA). |

### Http/Twig

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `LabelExtension` | final class | `packages/xplaya-core/src/Http/Twig/LabelExtension.php:22` | Expone Http\Labels a las plantillas: `{{ label('Account') }}`, `{{ label('Account.plural', 'Cuentas') }}`, `{{ label('Account.' ~ field) }}`. |
| `MenuExtension` | final class | `packages/xplaya-core/src/Http/Twig/MenuExtension.php:17` | Expone Http\MenuBuilder a _app_layout.html.twig: un solo `main_menu()` que devuelve el arbol ya resuelto (Http\Menu\MenuNode[]), mismo criterio que Twig\LabelExtension - la plantilla no d... |

## 8. Command

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `AddFieldCommand` | final class | `packages/xplaya-core/src/Command/AddFieldCommand.php:26` | `xplaya:schema:add-field` - Adds a field to an entity, when the operation is instant |
| `ChangeFieldTypeCommand` | final class | `packages/xplaya-core/src/Command/ChangeFieldTypeCommand.php:30` | `xplaya:schema:change-field-type` - Changes a field's type via expand-and-contract (starts the backfill; does not deprecate the old field) |
| `ContractFieldTypeCommand` | final class | `packages/xplaya-core/src/Command/ContractFieldTypeCommand.php:25` | `xplaya:schema:contract-field-type` - Retires the old field of a completed type change (deprecates it - data and column stay) |
| `CreateApiCredentialCommand` | final class | `packages/xplaya-core/src/Command/CreateApiCredentialCommand.php:28` | `xplaya:api-credential:create` - Provisions a new service credential (user_type=service) and assigns it a role |
| `CreateEntityCommand` | final class | `packages/xplaya-core/src/Command/CreateEntityCommand.php:32` | `xplaya:schema:create-entity` - Creates a new entity: an empty table with system columns only |
| `SchemaJobStatusCommand` | final class | `packages/xplaya-core/src/Command/SchemaJobStatusCommand.php:24` | `xplaya:schema:job-status` - Shows the status of a schema job |
| `SetAdminCommand` | final class | `packages/xplaya-core/src/Command/SetAdminCommand.php:28` | `xplaya:user:set-admin` - Otorga o revoca el privilegio de administrador (User.isAdmin) a un usuario humano existente |
| `SetHumanPasswordCommand` | final class | `packages/xplaya-core/src/Command/SetHumanPasswordCommand.php:30` | `xplaya:user:set-password` - Sets the login password of an existing human user (user_type=regular) |

## 9. DependencyInjection

### DependencyInjection/CompilerPass

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `ConnectionIsolationPass` | final class | `packages/xplaya-core/src/DependencyInjection/CompilerPass/ConnectionIsolationPass.php:35` | Makes "every read and write goes through DataAccess" a compile-time fact instead of a rule in a document. |

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `Configuration` | final class | `packages/xplaya-core/src/DependencyInjection/Configuration.php:15` | Per-instance configuration of the engine (config/packages/xplaya_core.yaml in each client's app). |
| `XplayaCoreExtension` | final class | `packages/xplaya-core/src/DependencyInjection/XplayaCoreExtension.php:14` | Carga la configuración y `services.yaml` del motor y etiqueta como `xplaya.entity` toda subclase de `EntityDefinition`. _(inferido)_ |

## 10. Núcleo (raíz)

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `XplayaCoreBundle` | final class | `packages/xplaya-core/src/XplayaCoreBundle.php:17` | The base engine, shipped as its own Composer package so that "core is untouchable" is a packaging fact rather than a team convention. |

## 11. App (backend)

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `CustomBundle` | final class | `backend/src/Custom/CustomBundle.php:19` | Everything specific to this client/vertical: extra entities, extra services, and decorators that change core behaviour without editing core. |
| `CustomExtension` | final class | `backend/src/Custom/DependencyInjection/CustomExtension.php:12` | Carga el `services.yaml` del bundle Custom (alias `xplaya_custom`). _(inferido)_ |
| `Kernel` | final class | `backend/src/Kernel.php:10` | Kernel de la aplicación (`MicroKernelTrait`). _(inferido)_ |

## 12. Interfaz → implementación

Qué clase concreta responde cuando se inyecta una interfaz del núcleo. Derivado de `implements`; el cableado (alias) está en `packages/xplaya-core/src/Resources/config/services.yaml`.

| Interfaz | Implementaciones |
|---|---|
| `AiCompletionInterface` | `AnthropicCompletion`, `ConfiguredAiCompletion`, `OpenRouterCompletion` |
| `AiProviderInfoInterface` | `AnthropicCompletion`, `ConfiguredAiCompletion`, `OpenRouterCompletion` |
| ★ `DataAccessInterface` | `DataAccess` |
| ★ `DataPrivacyInterface` | `DataPrivacy` |
| `DataPrivacyLogGatewayInterface` | `DataPrivacyLogGateway` |
| `DefaultRolePermissionGatewayInterface` | `DefaultRolePermissionGateway` |
| `EntityDefinitionGatewayInterface` | `SchemaGateway` |
| `EntityFormulaGatewayInterface` | `EntityFormulaGateway` |
| `EntityGatewayInterface` | `DbalEntityGateway` |
| ★ `EntityMetaProviderInterface` | `CompositeEntityMetaProvider`, `DbEntityMetaProvider`, `EntityRegistry` |
| `ExecutedSetupPlanGatewayInterface` | `PdoExecutedSetupPlanGateway` |
| `FieldEnumValueGatewayInterface` | `PdoFieldEnumValueGateway` |
| `FieldSecurityInterface` | `FieldSecurity` |
| `FormulaEvaluatorInterface` | `SymfonyFormulaEvaluator` |
| `HumanUserGatewayInterface` | `HumanUserGateway` |
| `IdGeneratorInterface` | `IdGenerator` |
| `LabelAdminGatewayInterface` | `PdoLabelGateway` |
| `LabelGatewayInterface` | `PdoLabelGateway` |
| ★ `LabelResolverInterface` | `LabelResolver` |
| `LayoutGatewayInterface` | `PdoLayoutGateway` |
| `ListLayoutGatewayInterface` | `PdoListLayoutGateway` |
| `MenuGatewayInterface` | `PdoMenuGateway` |
| `PermissionGatewayInterface` | `PdoPermissionGateway` |
| `PhysicalTableCatalogInterface` | `SchemaGateway` |
| `PlanGeneratorInterface` | `AiPlanGenerator` |
| `RelationButtonLayoutGatewayInterface` | `PdoRelationButtonLayoutGateway` |
| `RelationGatewayInterface` | `RelationGateway` |
| `RolePermissionAdminGatewayInterface` | `RolePermissionAdminGateway` |
| `SchemaGatewayInterface` | `SchemaGateway` |
| `SchemaJobDispatcherInterface` | `MessengerSchemaJobDispatcher` |
| `SchemaLockInterface` | `SymfonyLockAdapter` |
| `SchemaSnapshotSource` | `SchemaSnapshotBuilder` |
| `ScopeResolverInterface` | `ScopeResolver` |
| `ServiceCredentialGatewayInterface` | `ServiceCredentialGateway` |
| `SmallDetailLayoutGatewayInterface` | `PdoSmallDetailLayoutGateway` |
| `SmallListLayoutGatewayInterface` | `PdoSmallListLayoutGateway` |
| `SystemSettingGatewayInterface` | `PdoSystemSettingGateway` |
| `XplayaUserInterface` | `ServiceCredentialUser`, `XplayaUser` |

## 13. Eventos y mensajes

El núcleo **no define eventos de dominio** (nada se dispara al crear, editar o borrar un registro). Lo que existe:

| Elemento | Tipo | Archivo:línea | Qué hace |
|---|---|---|---|
| `ApiExceptionListener` | Listener de `kernel.exception` | `packages/xplaya-core/src/Http/EventListener/ApiExceptionListener.php:34` | Traduce las excepciones de acceso a respuestas JSON 403/404/422/400 en rutas `/api/`. _(inferido)_ |
| `BackfillFieldBatchMessage` | Mensaje de Messenger | `packages/xplaya-core/src/Infrastructure/Messenger/BackfillFieldBatchMessage.php:14` | Pide procesar un lote del relleno de un cambio de tipo de campo. _(inferido)_ |
| `BackfillFieldBatchHandler` | Manejador de Messenger | `packages/xplaya-core/src/Infrastructure/Messenger/BackfillFieldBatchHandler.php:29` | Procesa un lote y, si quedan filas, se vuelve a despachar. _(inferido)_ |

Para reaccionar a una operación hay que decorar `DataAccessInterface` (ver `docs/EXTENDING.md` §Convenciones).
