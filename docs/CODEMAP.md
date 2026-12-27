# CODEMAP — índice de símbolos del núcleo

> **Commit base:** `5b02d9b` (rama `master`). Los números de línea son los de ese commit; si la base avanzó, regenerar con `php scripts/generar-codemap.php`.

Índice de las clases, interfaces y enums del motor (`packages/xplaya-core/src/`) y de la app (`backend/src/`), con archivo, línea de la declaración y una línea de descripción. Complementa a `docs/EXTENDING.md`. **No se edita a mano.**

## Cómo leerlo

- **★** marca la API pública (`@api` en el DocBlock). Un proyecto extensor puede depender de eso; del resto, no.
- La descripción es la primera frase del DocBlock. _(inferido)_ marca las escritas a partir del código.
- 651 declaraciones: 85 en la API pública.

## API pública (`@api`)

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| ★ `ActivityEntry` | final class | `packages/xplaya-core/src/Access/ActivityEntry.php:13` | Una línea del historial de un registro, ya sin nada de la tabla: los campos que cambió un 'updated' llegan como lista de nombres lógicos. |
| ★ `DataAccessInterface` | interface | `packages/xplaya-core/src/Access/Contract/DataAccessInterface.php:25` | The single entry point to any read or write of the business entities. |
| ★ `DataPrivacyInterface` | interface | `packages/xplaya-core/src/Access/Contract/DataPrivacyInterface.php:20` | View and erase personal data. |
| ★ `EntityMetaProviderInterface` | interface | `packages/xplaya-core/src/Access/Contract/EntityMetaProviderInterface.php:22` | How the engine asks for an entity's metadata, without learning anything about where metadata comes from. |
| ★ `FieldSequenceGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/FieldSequenceGatewayInterface.php:18` | The counters behind the autonumber fields: one per entity and field, with its prefix, its zero padding and the number the next record gets. |
| ★ `LabelResolverInterface` | interface | `packages/xplaya-core/src/Access/Contract/LabelResolverInterface.php:28` | Resolves one label key to display text. |
| ★ `MailSenderInterface` | interface | `packages/xplaya-core/src/Access/Contract/MailSenderInterface.php:12` | Sends one plain e-mail. |
| ★ `NotificationGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/NotificationGatewayInterface.php:17` | Storage of notices and of the e-mails that follow them. |
| ★ `ChartType` | enum | `packages/xplaya-core/src/Access/Dashboard/ChartType.php:13` | How a report is drawn. |
| ★ `Dashboard` | final class | `packages/xplaya-core/src/Access/Dashboard/Dashboard.php:15` | A tab of the home screen. |
| ★ `DashboardLayout` | final class | `packages/xplaya-core/src/Access/Dashboard/DashboardLayout.php:14` | Where each panel of a dashboard sits on the 12-column grid. |
| ★ `DashboardPanel` | final class | `packages/xplaya-core/src/Access/Dashboard/DashboardPanel.php:14` | One block of a dashboard. |
| ★ `DashboardPeriod` | enum | `packages/xplaya-core/src/Access/Dashboard/DashboardPeriod.php:13` | The period a person picks on a dashboard. |
| ★ `PanelKind` | interface | `packages/xplaya-core/src/Access/Dashboard/PanelKind.php:21` | A type of panel a dashboard can hold. |
| ★ `PanelRequest` | final class | `packages/xplaya-core/src/Access/Dashboard/PanelRequest.php:14` | What the viewer asked of a panel besides "show me": the period of the dashboard (both ends included, 'Y-m-d') and, in a breakdown, the groups already chosen. |
| ★ `ReportDefinition` | final class | `packages/xplaya-core/src/Access/Dashboard/ReportDefinition.php:20` | What a report shows, stored as JSON. |
| ★ `ReportLevel` | final class | `packages/xplaya-core/src/Access/Dashboard/ReportLevel.php:15` | One step down in a report's breakdown: the field the groups of that step are made of, cut by a granularity when it is a date. |
| ★ `ReportPlacement` | final class | `packages/xplaya-core/src/Access/Dashboard/ReportPlacement.php:14` | Where a report is shown outside a dashboard: in a strip above the detail of the records of an entity, in a column to the right of that detail, or above the list of that entity. |
| ★ `AccessDeniedException` | final class | `packages/xplaya-core/src/Access/Exception/AccessDeniedException.php:16` | None of the actor's roles grant access to the entity/action/row in question (ScopePredicate::$noAccess === true). |
| ★ `AccessException` | abstract class | `packages/xplaya-core/src/Access/Exception/AccessException.php:10` | Base abstracta (`RuntimeException`) de las excepciones de acceso a datos; la API las traduce a 403/404/422 vía `ApiExceptionListener`. _(inferido)_ |
| ★ `AssignmentNotAllowedException` | final class | `packages/xplaya-core/src/Access/Exception/AssignmentNotAllowedException.php:16` | The actor tried to assign a record to another user beyond what their role-level Assignment permission allows. |
| ★ `ConditionalRequiredFieldException` | final class | `packages/xplaya-core/src/Access/Exception/ConditionalRequiredFieldException.php:18` | Un campo que una dependencia vuelve obligatorio llegó vacío. |
| ★ `DataPrivacyNotAllowedException` | final class | `packages/xplaya-core/src/Access/Exception/DataPrivacyNotAllowedException.php:15` | The actor lacks the `dataPrivacy` global permission for this entity type Separate from AccessDeniedException on purpose: this is not a row/field-scope denial, it is the role-level gate that view/anonymize personal-data operations require... |
| ★ `DuplicateAutonumberException` | final class | `packages/xplaya-core/src/Access/Exception/DuplicateAutonumberException.php:14` | An autonumber value that arrived with the record (an import, the API) is already in use by another one. |
| ★ `FieldNotAllowedException` | final class | `packages/xplaya-core/src/Access/Exception/FieldNotAllowedException.php:14` | A create/update was attempted with a field outside editableFields() for every role the actor has with access to the row. |
| ★ `FieldValueException` | abstract class | `packages/xplaya-core/src/Access/Exception/FieldValueException.php:15` | Un valor de un campo no pasa una validación de forma. |
| ★ `FormulaException` | final class | `packages/xplaya-core/src/Access/Exception/FormulaException.php:26` | A computed field's formula failed - either FormulaEvaluatorInterface:: validate() rejected it when an administrator saved it (bad syntax, a reference to a field that does not exist), or evaluate() failed while DataAccess::create()/update... |
| ★ `InvalidActionResponseException` | final class | `packages/xplaya-core/src/Access/Exception/InvalidActionResponseException.php:15` | La respuesta a un registro con botones de acción no es válida: ya había sido respondido y la respuesta no se cambia. |
| ★ `InvalidEnumValueException` | final class | `packages/xplaya-core/src/Access/Exception/InvalidEnumValueException.php:20` | Un valor no está en el catálogo activo del campo Enum (B007) - tirada por RowMapper::toColumns(), la misma validación de FORMA que InvalidFieldFormatException (todo lo anterior en el motor era de permiso, no de forma). |
| ★ `InvalidFieldFormatException` | final class | `packages/xplaya-core/src/Access/Exception/InvalidFieldFormatException.php:27` | Un valor no calza con el FieldFormat declarado del campo (Teléfono/ Correo/Link) - tirada por RowMapper::toColumns(), la primera validación de FORMA que este motor aplica a un valor (todo lo anterior era permiso, no forma). |
| ★ `InvalidFieldPatternException` | final class | `packages/xplaya-core/src/Access/Exception/InvalidFieldPatternException.php:24` | Un valor PRESENTE no cumple `FieldDefinition::$validationPattern` - tirada por RowMapper::toColumns(), igual criterio que InvalidFieldFormatException (a la que acompaña, no reemplaza: un campo puede tener $format y $validationPattern a l... |
| ★ `InvalidFieldValueException` | final class | `packages/xplaya-core/src/Access/Exception/InvalidFieldValueException.php:14` | A value that does not fit the field's type or size (text in a number, a date that does not exist). |
| ★ `InvalidFileException` | final class | `packages/xplaya-core/src/Access/Exception/InvalidFileException.php:14` | A file field was given something it cannot take: a file that is too big or of a type that is not allowed, or an id that is not a file this person uploaded for that field. |
| ★ `InvalidMatrixValueException` | final class | `packages/xplaya-core/src/Access/Exception/InvalidMatrixValueException.php:14` | The value of a matrix field is not a list of rows of the shape the field declares. |
| ★ `PasswordRequiredException` | final class | `packages/xplaya-core/src/Access/Exception/PasswordRequiredException.php:14` | Un usuario de tipo Regular se crea sin contraseña: quedaría activo pero sin forma de iniciar sesión. |
| ★ `RecordLockedException` | final class | `packages/xplaya-core/src/Access/Exception/RecordLockedException.php:15` | A person tried to edit or delete a record that is locked. |
| ★ `RelationLinkNotAppliedException` | final class | `packages/xplaya-core/src/Access/Exception/RelationLinkNotAppliedException.php:14` | Linking a record through a relation changed nothing: the field that holds the link is hidden for that record by a field dependency, so the save dropped it. |
| ★ `RelationLockedException` | final class | `packages/xplaya-core/src/Access/Exception/RelationLockedException.php:18` | Se intentó agregar, seleccionar, quitar o modificar los registros de una relación que una dependencia deja de solo lectura según el estado actual del registro padre. |
| ★ `RequiredFieldMissingException` | final class | `packages/xplaya-core/src/Access/Exception/RequiredFieldMissingException.php:21` | Un campo "Requerido" (regla de NEGOCIO, separada de nullable/NOT NULL en la base) llegó vacío o ausente y no tiene un valor de respaldo (requiredDefault) configurado - tirada por RowMapper::toColumns(), mismo lugar donde ya viven las val... |
| ★ `SelectionRuleException` | final class | `packages/xplaya-core/src/Access/Exception/SelectionRuleException.php:14` | A record chosen to link does not meet the selection rule of that relation. |
| ★ `TeamOutOfScopeException` | final class | `packages/xplaya-core/src/Access/Exception/TeamOutOfScopeException.php:13` | create/edit with access level 'team' trying to assign the record to a team the actor does not belong to. |
| ★ `UnknownEntityException` | final class | `packages/xplaya-core/src/Access/Exception/UnknownEntityException.php:10` | El nombre de entidad no existe; la API responde 404. _(inferido)_ |
| ★ `CsvImporter` | final class | `packages/xplaya-core/src/Access/Import/CsvImporter.php:44` | Loads records from a CSV file through DataAccess, one row at a time, as the person importing: the same permissions, validation, formulas and rules as typing each record by hand. |
| ★ `ImportReport` | final class | `packages/xplaya-core/src/Access/Import/ImportReport.php:13` | What an import did, row by row. |
| ★ `Autonumber` | final class | `packages/xplaya-core/src/Access/Meta/Autonumber.php:14` | How the text of a FieldFormat::Autonumber field is built from its settings: a fixed prefix followed by the sequence number padded with zeros to a minimum width. |
| ★ `DatePrecision` | enum | `packages/xplaya-core/src/Access/Meta/DatePrecision.php:46` | Granularidad de un campo `FieldType::Date` (B045, pedido de Cristian: "en desarrollos anteriores he tenido que implementar diferentes tipos de formatos para fecha... |
| ★ `DetailLayout` | final class | `packages/xplaya-core/src/Access/Meta/DetailLayout.php:32` | El árbol de filas/celdas que gobierna cómo se ven la vista de detalle y el formulario de alta/edición de una entidad - un layout COMPARTIDO entre ambos, nunca dos independientes (misma decisión que ya vale para Layout::$detailFields, que... |
| ★ `DetailLayoutCell` | final class | `packages/xplaya-core/src/Access/Meta/DetailLayoutCell.php:31` | Una celda dentro de una fila de DetailLayout: un campo, un separador o un espaciador, con su ancho en doceavos (grid de 12 unidades, igual que las clases col-* de Bootstrap/Tabler) - nunca celdas de ancho fijo, para que un checkbox angos... |
| ★ `DetailLayoutRow` | final class | `packages/xplaya-core/src/Access/Meta/DetailLayoutRow.php:16` | Una fila de DetailLayout: sus celdas, en orden. |
| ★ `EntityMeta` | final class | `packages/xplaya-core/src/Access/Meta/EntityMeta.php:30` | Everything the engine knows about an entity - and the ONLY thing it knows. |
| ★ `EnumColor` | final class | `packages/xplaya-core/src/Access/Meta/EnumColor.php:13` | Color opcional de un valor de Lista: uno de cinco predefinidos o uno personalizado en hexadecimal '#RRGGBB'. |
| ★ `FieldDefinition` | final class | `packages/xplaya-core/src/Access/Meta/FieldDefinition.php:23` | One field of an entity, and the ONE place the camelCase (logical) / snake_case (physical column) split lives - matching EspoCRM, where the ORM/API/metadata speak camelCase (`creditLimit`) and the database column stays snake_case (`credit... |
| ★ `FieldDependency` | final class | `packages/xplaya-core/src/Access/Meta/FieldDependency.php:17` | Una regla de dependencia entre dos campos de la misma entidad: el campo afectado cambia de comportamiento (se muestra, o es obligatorio) solo cuando el campo de referencia cumple la condición. |
| ★ `FieldEnumOption` | final class | `packages/xplaya-core/src/Access/Meta/FieldEnumOption.php:29` | Un valor del catálogo de un campo `FieldType::Enum` administrado (B007) - $value es lo que efectivamente se guarda en la columna (el mismo VARCHAR de siempre, ver SchemaGateway::sqlTypeFor()), $label es lo que ve el administrador/usuario... |
| ★ `FieldFormat` | enum | `packages/xplaya-core/src/Access/Meta/FieldFormat.php:41` | Pista de formato de entrada/salida para un campo `FieldType::String` - nunca aplica a otro tipo (validado en Admin\SchemaSynchronizer::addField()). |
| ★ `FieldType` | enum | `packages/xplaya-core/src/Access/Meta/FieldType.php:31` | Storage/serialization shape of a field, independent of both the SQL column type and any future frontend widget. |
| ★ `FieldVisibility` | enum | `packages/xplaya-core/src/Access/Meta/FieldVisibility.php:33` | How a field relates to the per-role field security mechanism (role_permission_field / FieldSecurityInterface). |
| ★ `Layout` | final class | `packages/xplaya-core/src/Access/Meta/Layout.php:30` | Which fields a list view and a detail view show, and in what order - the "Layout" quarter of Cristian's Clase/Modelo/Layout/i18n proposal. |
| ★ `LinkTemplate` | enum | `packages/xplaya-core/src/Access/Meta/LinkTemplate.php:36` | Cómo un campo `FieldFormat::Link` construye su link clickeable (B035, pedido verbatim de Cristian: "renombrar a Link, con plantillas seleccionables: mailto:, tel:, https://DOMINIO, WhatsApp (https://wa.me/DOMINIO)"). |
| ★ `MatrixColumn` | final class | `packages/xplaya-core/src/Access/Meta/MatrixColumn.php:13` | One column of a matrix field: the name a row uses as key (camelCase, like a logical field name), the label people read, and what it holds. |
| ★ `MatrixColumnType` | enum | `packages/xplaya-core/src/Access/Meta/MatrixColumnType.php:13` | What a column of a matrix field holds. |
| ★ `RelationDefinition` | final class | `packages/xplaya-core/src/Access/Meta/RelationDefinition.php:10` | Relación declarada de una entidad: nombre, tipo, entidad destino, tabla puente y visibilidad de los botones del panel de relacionados. _(inferido)_ |
| ★ `RelationType` | enum | `packages/xplaya-core/src/Access/Meta/RelationType.php:17` | Shape of a relation, for documentation/tooling purposes (the future Entity Manager UI, mainly) - relate() in DataAccessInterface does not branch on this today, it is told the relation name and re-derives the join itself. |
| ★ `EmailDispatcher` | final class | `packages/xplaya-core/src/Access/Notification/EmailDispatcher.php:17` | Sends the e-mail of notices that asked for one. |
| ★ `NotificationRow` | final class | `packages/xplaya-core/src/Access/Notification/NotificationRow.php:12` | One notice in a person's inbox. |
| ★ `Notifier` | final class | `packages/xplaya-core/src/Access/Notification/Notifier.php:21` | Puts a notice in the inbox of each recipient, and queues their e-mail when asked. |
| ★ `PendingEmail` | final class | `packages/xplaya-core/src/Access/Notification/PendingEmail.php:12` | A notice whose e-mail is due to go out, with where it goes. |
| ★ `AccessLevel` | enum | `packages/xplaya-core/src/Access/Permission/AccessLevel.php:10` | Alcance de un permiso de entidad: `no`, `own`, `team` o `all`. _(inferido)_ |
| ★ `Action` | enum | `packages/xplaya-core/src/Access/Permission/Action.php:10` | Acción sobre una entidad: `create`, `read`, `edit` o `delete`. _(inferido)_ |
| ★ `GlobalPermission` | enum | `packages/xplaya-core/src/Access/Permission/GlobalPermission.php:27` | Role-level permissions: the ones that hang off no entity at all, taken from EspoCRM's own Role "Permissions" tab. |
| ★ `UserType` | enum | `packages/xplaya-core/src/Access/Permission/UserType.php:10` | Tipo de actor: `regular` (persona) o `service` (credencial de servicio). _(inferido)_ |
| ★ `AggregateBucket` | final class | `packages/xplaya-core/src/Access/Query/AggregateBucket.php:14` | One group of an aggregate chosen to look inside it: the records whose `$field`, cut by `$granularity` when it is a date, falls in the bucket named `$value` (the same key aggregate() returns for that group). |
| ★ `AggregateCriteria` | final class | `packages/xplaya-core/src/Access/Query/AggregateCriteria.php:14` | What DataAccess::aggregate() should compute. |
| ★ `AggregateMeasure` | final class | `packages/xplaya-core/src/Access/Query/AggregateMeasure.php:16` | One number an aggregate computes per group. |
| ★ `AggregateResult` | final class | `packages/xplaya-core/src/Access/Query/AggregateResult.php:10` | Resultado de `aggregate()`: filas agrupadas y totales de cada medida. _(inferido)_ |
| ★ `AggregateRow` | final class | `packages/xplaya-core/src/Access/Query/AggregateRow.php:10` | Una fila agregada: grupo, serie y valor de cada medida. _(inferido)_ |
| ★ `DateGranularity` | enum | `packages/xplaya-core/src/Access/Query/DateGranularity.php:12` | How a date field is bucketed when it is used to group an aggregate. |
| ★ `MeasureFunction` | enum | `packages/xplaya-core/src/Access/Query/MeasureFunction.php:10` | Función de una medida: `count`, `sum`, `avg`, `avgMinutes` o `ratio`. _(inferido)_ |
| ★ `QueryCriteria` | final class | `packages/xplaya-core/src/Access/Query/QueryCriteria.php:14` | Filters/order/pagination requested by the caller for list() or relate(). |
| ★ `ResultCollection` | final class | `packages/xplaya-core/src/Access/Query/ResultCollection.php:15` | Result of list()/relate(): rows with the field mask already applied (fields the actor cannot read simply do not appear in each row, they are never returned as null) plus the unpaginated total, for list UI. |
| ★ `DateOps` | final class | `packages/xplaya-core/src/Access/Text/DateOps.php:17` | Date arithmetic for formulas and rules: adding time to a date and measuring the time between two. |
| ★ `UserContext` | final class | `packages/xplaya-core/src/Access/UserContext.php:12` | El actor de toda operación del motor: `userId`, `roleIds`, `teamIds` y `userType`. _(inferido)_ |
| ★ `SystemRequirements` | final class | `packages/xplaya-core/src/Admin/SystemRequirements.php:20` | Revisa que el servidor cumpla lo que xPlaya necesita para funcionar bien: versión de PHP, extensiones, límites de tiempo, memoria y subida de archivos, y carpetas con permiso de escritura. |
| ★ `EntityDefinition` | abstract class | `packages/xplaya-core/src/Schema/EntityDefinition.php:34` | A SOURCE of entity metadata - Phase 1's source, to be precise: one hand-written PHP class per fixed entity, holding what EspoCRM spreads across entityDefs, clientDefs, scopes, recordDefs and a layouts file per view. |
| ★ `UserContextFactory` | final class | `packages/xplaya-core/src/Security/UserContextFactory.php:20` | Turns Symfony's authenticated token into the engine's UserContext. |

## (raíz del motor)

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `XplayaCoreBundle` | final class | `packages/xplaya-core/src/XplayaCoreBundle.php:17` | The base engine, shipped as its own Composer package so that "core is untouchable" is a packaging fact rather than a team convention. |

## Access

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `ActionAudience` | final class | `packages/xplaya-core/src/Access/ActionAudience.php:20` | Who may answer one action button. |
| ★ `ActivityEntry` | final class | `packages/xplaya-core/src/Access/ActivityEntry.php:13` | Una línea del historial de un registro, ya sin nada de la tabla: los campos que cambió un 'updated' llegan como lista de nombres lógicos. |
| `ActivityLog` | final class | `packages/xplaya-core/src/Access/ActivityLog.php:28` | Historial de actividad de un registro: qué le pasó y quién lo hizo. |
| `DataAccess` | final class | `packages/xplaya-core/src/Access/DataAccess.php:93` | The single entry point to every read and write of the business entities. |
| `DataPrivacy` | final class | `packages/xplaya-core/src/Access/DataPrivacy.php:55` | View and erase (anonymize) personal data. |
| `DependencyState` | final class | `packages/xplaya-core/src/Access/DependencyState.php:11` | Resultado de evaluar las dependencias de una entidad contra un registro: qué campos quedan ocultos y cuáles son obligatorios por dependencia. |
| `FieldDependencyEvaluator` | final class | `packages/xplaya-core/src/Access/FieldDependencyEvaluator.php:24` | Decide, para un registro, qué campos quedan ocultos y cuáles son obligatorios según las dependencias de su entidad. |
| `FieldSecurity` | final class | `packages/xplaya-core/src/Access/FieldSecurity.php:41` | Plain read/edit boolean per role and field, matching EspoCRM. |
| `FileReferenceGuard` | final class | `packages/xplaya-core/src/Access/FileReferenceGuard.php:20` | Keeps a file field honest. |
| `FileUploads` | final class | `packages/xplaya-core/src/Access/FileUploads.php:24` | Receives a file for a file field: checks that the person may write that field, that the file is of an allowed type and not too big, keeps its bytes in the configured storage and leaves it waiting to be attached when the record is saved. |
| `GlobalPermissionResolver` | final class | `packages/xplaya-core/src/Access/GlobalPermissionResolver.php:30` | Resolves the role-level permissions of an actor. |
| `LabelResolver` | final class | `packages/xplaya-core/src/Access/LabelResolver.php:18` | See LabelResolverInterface's docblock for why this is not built on Symfony's Translation component. |
| `MatrixValue` | final class | `packages/xplaya-core/src/Access/MatrixValue.php:19` | The value of a matrix field: a list of rows, each a map from column name to a scalar. |
| `ReadOnlyEntities` | final class | `packages/xplaya-core/src/Access/ReadOnlyEntities.php:13` | Entities the engine writes by itself and nobody may create, change or delete through DataAccess: not a role, not a platform administrator, not an automation. |
| `RelatedPath` | final class | `packages/xplaya-core/src/Access/RelatedPath.php:28` | Una ruta hacia un campo de un registro relacionado, escrita como "relacion.relacion.campo" (por ejemplo "productoProveedor.proveedor.name" desde un ítem de cotización): cada segmento salvo el último es una relación "pertenece a" de la en... |
| `RowMapper` | final class | `packages/xplaya-core/src/Access/RowMapper.php:34` | The camelCase/snake_case boundary, and the place the field mask is actually applied to data. |
| `SchemaJob` | final class | `packages/xplaya-core/src/Access/SchemaJob.php:19` | The subject a Symfony\Component\Workflow\StateMachine transitions (Infrastructure/SchemaJobStateMachine) - plain PHP, no Symfony import, so it can be built and read from Admin/SchemaSynchronizer too. |
| `ScopeResolver` | final class | `packages/xplaya-core/src/Access/ScopeResolver.php:30` | First real implementation of the algorithm: a union of predicates, never a ranking of access levels. |
| `SystemRecords` | final class | `packages/xplaya-core/src/Access/SystemRecords.php:15` | The records the automation engine stands on: the "Sistema" user and its role. |
| ★ `UserContext` | final class | `packages/xplaya-core/src/Access/UserContext.php:12` | El actor de toda operación del motor: `userId`, `roleIds`, `teamIds` y `userType`. _(inferido)_ |

## Access/Automation

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `ActionRunner` | final class | `packages/xplaya-core/src/Access/Automation/ActionRunner.php:40` | Executes the actions of a rule, one at a time, through DataAccess as the system actor. |
| `ActionType` | enum | `packages/xplaya-core/src/Access/Automation/ActionType.php:18` | The closed catalogue of things a rule can do. |
| `ActiveRule` | final class | `packages/xplaya-core/src/Access/Automation/ActiveRule.php:15` | Which automation rule is executing right now, if any. |
| `Assignment` | final class | `packages/xplaya-core/src/Access/Automation/Assignment.php:12` | One "field = value" of a createRecord or updateRecord action. |
| `AutomationEngine` | final class | `packages/xplaya-core/src/Access/Automation/AutomationEngine.php:36` | Runs the automation rules a save triggers. |
| `AutomationMode` | enum | `packages/xplaya-core/src/Access/Automation/AutomationMode.php:16` | When a rule runs relative to the save that triggered it. |
| `AutomationRule` | final class | `packages/xplaya-core/src/Access/Automation/AutomationRule.php:8` | A rule as the engine runs it: parsed, with its conditions and actions as typed objects. |
| `AutomationRuleParser` | final class | `packages/xplaya-core/src/Access/Automation/AutomationRuleParser.php:52` | Turns the JSON a rule is stored as into typed conditions and actions, and rejects anything that is not exactly the documented shape. |
| `AutomationRuleValidator` | final class | `packages/xplaya-core/src/Access/Automation/AutomationRuleValidator.php:33` | Checks a rule against the entities it talks about: that the entity, its fields and its relations exist, that formulas parse, and that the mode and event make sense together. |
| `ChangeKind` | enum | `packages/xplaya-core/src/Access/Automation/ChangeKind.php:15` | What just happened to a record: the three things a save can be. |
| `ConditionEvaluator` | final class | `packages/xplaya-core/src/Access/Automation/ConditionEvaluator.php:19` | Decides whether a change satisfies every condition of a rule. |
| `ConditionOperator` | enum | `packages/xplaya-core/src/Access/Automation/ConditionOperator.php:16` | What a rule condition checks. |
| `ExecutionContext` | final class | `packages/xplaya-core/src/Access/Automation/ExecutionContext.php:16` | What one run of one rule carries from action to action: who it acts as, the change that triggered it, the records its actions have created so far, and how many actions it has executed (to enforce the cap). |
| `InvalidAutomationRuleException` | final class | `packages/xplaya-core/src/Access/Automation/InvalidAutomationRuleException.php:15` | A rule definition does not have the required shape. |
| `RecordChange` | final class | `packages/xplaya-core/src/Access/Automation/RecordChange.php:22` | One save of one record, as the automation engine sees it. |
| `RecordLookup` | final class | `packages/xplaya-core/src/Access/Automation/RecordLookup.php:27` | The lookup('Entity', {field: value}[, 'other']) function of an expression. |
| `RuleAction` | final class | `packages/xplaya-core/src/Access/Automation/RuleAction.php:22` | One parsed action of a rule. |
| `RuleCondition` | final class | `packages/xplaya-core/src/Access/Automation/RuleCondition.php:8` | One parsed condition of a rule. |
| `RuleRejectedException` | final class | `packages/xplaya-core/src/Access/Automation/RuleRejectedException.php:11` | A rule's "reject" action ran: the save is refused on purpose, and the message is meant to be read by the person who saved. |
| `RuleResult` | final class | `packages/xplaya-core/src/Access/Automation/RuleResult.php:8` | What happened to one rule during one run of the engine. |
| `ScheduledRuleRunner` | final class | `packages/xplaya-core/src/Access/Automation/ScheduledRuleRunner.php:24` | Runs the scheduled rules that are due. |
| `Scope` | final class | `packages/xplaya-core/src/Access/Automation/Scope.php:14` | The record an action is "standing on": at first the record that triggered the rule, and inside a forEachRelated each related record in turn. |
| `ValueComparator` | final class | `packages/xplaya-core/src/Access/Automation/ValueComparator.php:16` | How a rule compares what a record holds with what the rule says. |

## Access/Channel

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `AgentConfig` | final class | `packages/xplaya-core/src/Access/Channel/AgentConfig.php:8` | How the automatic agent answers the messages. |
| `AgentPrompt` | final class | `packages/xplaya-core/src/Access/Channel/AgentPrompt.php:15` | What the model is told, the shape it has to answer with, and how its data goes to fields. |
| `AgentReply` | final class | `packages/xplaya-core/src/Access/Channel/AgentReply.php:8` | What the model answered, only if it has exactly the shape that was asked for. |
| `ChannelActor` | final class | `packages/xplaya-core/src/Access/Channel/ChannelActor.php:13` | The service credential the records are written with: its roles say what the channels may touch. |
| `ChannelEvent` | final class | `packages/xplaya-core/src/Access/Channel/ChannelEvent.php:8` | A queued event claimed by one run to be processed. |
| `ChannelEventFailedException` | final class | `packages/xplaya-core/src/Access/Channel/ChannelEventFailedException.php:12` | An event could not be processed. |
| `ChannelEventHandlerInterface` | interface | `packages/xplaya-core/src/Access/Channel/ChannelEventHandlerInterface.php:11` | Processes one kind of event. |
| `ChannelEventProcessor` | final class | `packages/xplaya-core/src/Access/Channel/ChannelEventProcessor.php:14` | Takes the due events from the queue and hands each one to the handler of its kind, retrying with a growing delay. |
| `ChannelEventRow` | final class | `packages/xplaya-core/src/Access/Channel/ChannelEventRow.php:8` | An event as the administration screen lists it. |
| `ChannelInbox` | final class | `packages/xplaya-core/src/Access/Channel/ChannelInbox.php:12` | The webhook side of the module: verification, signature and queueing. |
| `ChannelSettings` | final class | `packages/xplaya-core/src/Access/Channel/ChannelSettings.php:8` | What the administrator saved. |
| `Conversation` | final class | `packages/xplaya-core/src/Access/Channel/Conversation.php:8` | The exchange with one person on one platform. |
| `GraphClient` | final class | `packages/xplaya-core/src/Access/Channel/GraphClient.php:12` | Calls to Meta's Graph API. |
| `IncomingEvent` | final class | `packages/xplaya-core/src/Access/Channel/IncomingEvent.php:8` | One thing Meta told us about, ready to be queued. |
| `LeadConfig` | final class | `packages/xplaya-core/src/Access/Channel/LeadConfig.php:8` | Where the received data goes: the entity, the fields and the values the administrator chose. |
| `LeadFields` | final class | `packages/xplaya-core/src/Access/Channel/LeadFields.php:14` | Which fields can receive channel data, and how a received text fits one. |
| `LeadImporter` | final class | `packages/xplaya-core/src/Access/Channel/LeadImporter.php:12` | Brings one lead into the destination entity: from Meta, or from a sample to try the settings. |
| `LeadMapper` | final class | `packages/xplaya-core/src/Access/Channel/LeadMapper.php:11` | Turns the answers of a form into the fields of the destination entity. |
| `LeadResult` | final class | `packages/xplaya-core/src/Access/Channel/LeadResult.php:8` | What was saved, or what would be in a dry run. |
| `LeadStore` | final class | `packages/xplaya-core/src/Access/Channel/LeadStore.php:16` | Creates or updates a record by its external identifier. |
| `LeadgenHandler` | final class | `packages/xplaya-core/src/Access/Channel/LeadgenHandler.php:8` | Saves the forms of the lead ads. |
| `MessageHandler` | final class | `packages/xplaya-core/src/Access/Channel/MessageHandler.php:20` | Answers one message: saves it, asks the agent, updates the person's record and sends the answer. |
| `MetaEventParser` | final class | `packages/xplaya-core/src/Access/Channel/MetaEventParser.php:12` | Reads a webhook body and keeps what has to be processed: new leads and text messages written by a person. |
| `MetaSignature` | final class | `packages/xplaya-core/src/Access/Channel/MetaSignature.php:8` | Checks X-Hub-Signature-256: HMAC SHA-256 of the raw body with the app secret. |
| `PhoneNumber` | final class | `packages/xplaya-core/src/Access/Channel/PhoneNumber.php:8` | Writes a phone with its country code, "+56912345678". |
| `Reply` | final class | `packages/xplaya-core/src/Access/Channel/Reply.php:8` | An answer already written for one incoming message. |

## Access/Connector

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `Connector` | final class | `packages/xplaya-core/src/Access/Connector/Connector.php:11` | An external system xPlaya can talk to. |
| `ConnectorAuthType` | enum | `packages/xplaya-core/src/Access/Connector/ConnectorAuthType.php:13` | How a connector identifies itself to the external system. |
| `ConnectorNetwork` | enum | `packages/xplaya-core/src/Access/Connector/ConnectorNetwork.php:14` | Where the external system lives. |
| `ConnectorOperation` | final class | `packages/xplaya-core/src/Access/Connector/ConnectorOperation.php:17` | One named thing a connector can do: a method and a path on the connector's address, with `{marker}`s that a rule fills in. |
| `ConnectorOutbox` | final class | `packages/xplaya-core/src/Access/Connector/ConnectorOutbox.php:17` | Puts a call to an external system in the outgoing queue. |
| `InvalidConnectorException` | final class | `packages/xplaya-core/src/Access/Connector/InvalidConnectorException.php:8` | A connector or one of its operations was refused. |
| `OperationParam` | final class | `packages/xplaya-core/src/Access/Connector/OperationParam.php:8` | One value an operation accepts from the rule that calls it. |
| `OperationRenderer` | final class | `packages/xplaya-core/src/Access/Connector/OperationRenderer.php:13` | Builds the call of an operation from the values a rule gives it: address, query, JSON body and the headers (static ones and the connector's login). |
| `OutboundCall` | final class | `packages/xplaya-core/src/Access/Connector/OutboundCall.php:12` | One call waiting in the outgoing queue (or already finished), with everything needed to send it again without recomputing anything. |
| `OutboundCallRow` | final class | `packages/xplaya-core/src/Access/Connector/OutboundCallRow.php:8` | One line of the outgoing queue as the administration screen shows it, with its outcome. |
| `OutboundDispatcher` | final class | `packages/xplaya-core/src/Access/Connector/OutboundDispatcher.php:34` | Sends what the outgoing queue holds: claims the calls that are due, makes each one, and records how it went. |
| `OutboundRequest` | final class | `packages/xplaya-core/src/Access/Connector/OutboundRequest.php:8` | A call already built, ready to send. |
| `OutboundResponse` | final class | `packages/xplaya-core/src/Access/Connector/OutboundResponse.php:11` | What came back. |
| `PullConfig` | final class | `packages/xplaya-core/src/Access/Connector/PullConfig.php:16` | How a scheduled read from another system becomes records here: when it runs, where the list of items is inside the answer, which entity receives them, which field holds the other system's id (so a second pass updates instead of duplicati... |
| `PullReport` | final class | `packages/xplaya-core/src/Access/Connector/PullReport.php:8` | What one run of a scheduled read did, as numbers an administrator can read. |
| `PullRunner` | final class | `packages/xplaya-core/src/Access/Connector/PullRunner.php:27` | Runs the scheduled reads that are due: asks the other system, and creates or updates a local record for each item it returns. |

## Access/Contract

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `ActivityGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/ActivityGatewayInterface.php:12` | Lectura del historial de actividad de un registro. |
| `ActivityRecorderInterface` | interface | `packages/xplaya-core/src/Access/Contract/ActivityRecorderInterface.php:18` | Lo que DataAccess le pide al historial de actividad al escribir un registro. |
| `AgentCompletionInterface` | interface | `packages/xplaya-core/src/Access/Contract/AgentCompletionInterface.php:10` | Asks the configured AI provider for a JSON answer, with a model and effort of the caller's choice. |
| `AiCompletionInterface` | interface | `packages/xplaya-core/src/Access/Contract/AiCompletionInterface.php:15` | Pide una respuesta de texto a un modelo de lenguaje. |
| `AiConfigurationInterface` | interface | `packages/xplaya-core/src/Access/Contract/AiConfigurationInterface.php:12` | The AI provider, model and key an administrator saved in the settings screen. |
| `AiProviderInfoInterface` | interface | `packages/xplaya-core/src/Access/Contract/AiProviderInfoInterface.php:12` | Dice con qué proveedor y modelo de IA se está trabajando, en una frase lista para mostrar en pantalla (por ejemplo "Claude · claude-sonnet-5-5"). |
| `AutomationEngineInterface` | interface | `packages/xplaya-core/src/Access/Contract/AutomationEngineInterface.php:17` | Runs the automation rules a save triggers. |
| `AutomationRuleGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/AutomationRuleGatewayInterface.php:24` | Persistence of automation rules: for one entity and one event, which conditions are evaluated and which actions run. |
| `AutomationRunGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/AutomationRunGatewayInterface.php:29` | Persistence of the automation run log: one row per (rule, record, trigger key). |
| `ChannelGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/ChannelGatewayInterface.php:13` | Settings and event queue of the Meta channels. |
| `ConnectorGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/ConnectorGatewayInterface.php:18` | Storage of the connectors to external systems and their operations (xplaya_connector, xplaya_connector_operation). |
| `ConversationGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/ConversationGatewayInterface.php:11` | Conversations of the channels and their messages. |
| `DashboardGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/DashboardGatewayInterface.php:16` | Storage of dashboards, the roles that see them and their panels (xplaya_dashboard, xplaya_dashboard_role, xplaya_dashboard_panel). |
| ★ `DataAccessInterface` | interface | `packages/xplaya-core/src/Access/Contract/DataAccessInterface.php:25` | The single entry point to any read or write of the business entities. |
| ★ `DataPrivacyInterface` | interface | `packages/xplaya-core/src/Access/Contract/DataPrivacyInterface.php:20` | View and erase personal data. |
| `DataPrivacyLogGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/DataPrivacyLogGatewayInterface.php:15` | The audit trail behind viewing/anonymizing personal data: who did what, on which record, to which fields, and when. |
| `DefaultRolePermissionGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/DefaultRolePermissionGatewayInterface.php:30` | Grants a Role automatic access to a newly created entity - the fix for the exact failure mode that hit "pqr": SchemaSynchronizer:: createEntity() used to leave a brand-new entity with zero rows in xplaya_role_permission, so no Role - not... |
| `EntityDefinitionGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/EntityDefinitionGatewayInterface.php:20` | Read-only access to `entity_definition` / `field_definition` for whoever turns them into EntityMeta - Schema\DbEntityMetaProvider, and nothing else. |
| `EntityFormulaGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/EntityFormulaGatewayInterface.php:27` | Reads and writes xplaya_entity_formula - one script per entity, evaluated on BOTH create() and update() (B032) - independent of xplaya_entity_definition on purpose: a computed-field script only ever touches fields that already exist, so ... |
| `EntityGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/EntityGatewayInterface.php:21` | The SQL half of DataAccess, behind a port so that the orchestration - ACL resolution, field masking, name translation, payload validation - can be read, reviewed and tested without a database in the room. |
| ★ `EntityMetaProviderInterface` | interface | `packages/xplaya-core/src/Access/Contract/EntityMetaProviderInterface.php:22` | How the engine asks for an entity's metadata, without learning anything about where metadata comes from. |
| `ExecutedSetupPlanGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/ExecutedSetupPlanGatewayInterface.php:13` | Historial de los planes del Setup IA que terminaron de ejecutarse. |
| `ExpressionEvaluatorInterface` | interface | `packages/xplaya-core/src/Access/Contract/ExpressionEvaluatorInterface.php:46` | Evaluates ONE expression and returns its value. |
| `FieldDependencyGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/FieldDependencyGatewayInterface.php:18` | Lee y escribe xplaya_field_dependency: las reglas "este campo solo se muestra / es obligatorio cuando aquel campo tiene tal valor". |
| `FieldEnumValueGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/FieldEnumValueGatewayInterface.php:24` | Lee y escribe `xplaya_field_enum_value` - el catálogo de valores de un campo `FieldType::Enum` administrado (B007), independiente de `xplaya_entity_definition` a propósito, mismo criterio que `EntityFormulaGatewayInterface`/`LayoutGatewa... |
| `FieldSecurityInterface` | interface | `packages/xplaya-core/src/Access/Contract/FieldSecurityInterface.php:7` | Decide qué campos de una entidad son legibles y cuáles editables, a partir de los roles que dan acceso a esa fila. _(inferido)_ |
| ★ `FieldSequenceGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/FieldSequenceGatewayInterface.php:18` | The counters behind the autonumber fields: one per entity and field, with its prefix, its zero padding and the number the next record gets. |
| `FileGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/FileGatewayInterface.php:8` | The metadata of uploaded files (the table behind every file field). |
| `FileStorageInterface` | interface | `packages/xplaya-core/src/Access/Contract/FileStorageInterface.php:11` | Where the bytes of uploaded files live: the server's disk or an S3 bucket, chosen in the settings screen. |
| `FormulaEvaluatorInterface` | interface | `packages/xplaya-core/src/Access/Contract/FormulaEvaluatorInterface.php:38` | The seam into a real expression-language engine for computed fields - Infrastructure/Formula/SymfonyFormulaEvaluator wraps Symfony's ExpressionLanguage. |
| `HelpGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/HelpGatewayInterface.php:14` | Storage of help entries (xplaya_help and xplaya_help_context). |
| `HelpYamlCodecInterface` | interface | `packages/xplaya-core/src/Access/Contract/HelpYamlCodecInterface.php:13` | Reads and writes the YAML form of help entries. |
| `HttpCallerInterface` | interface | `packages/xplaya-core/src/Access/Contract/HttpCallerInterface.php:20` | Makes one call to the outside. |
| `HumanUserGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/HumanUserGatewayInterface.php:22` | The human half of `xplaya_user` (user_type = 'regular'), the counterpart to ServiceCredentialGatewayInterface's machine half - same split for the same reason: two different login mechanisms over one physical table. |
| `IdGeneratorInterface` | interface | `packages/xplaya-core/src/Access/Contract/IdGeneratorInterface.php:25` | De dónde sale el id de un registro nuevo. |
| `InstallConfigWriterInterface` | interface | `packages/xplaya-core/src/Access/Contract/InstallConfigWriterInterface.php:10` | Leaves the instance configured (.env.local). |
| `InstallDatabaseInterface` | interface | `packages/xplaya-core/src/Access/Contract/InstallDatabaseInterface.php:11` | The database being installed. |
| `LabelAdminGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/LabelAdminGatewayInterface.php:20` | Puerto de ESCRITURA sobre xplaya_label - separado de LabelGatewayInterface (lectura, per-request, cacheado) a proposito, mismo patron que DefaultRolePermissionGatewayInterface separado del lado de lectura de permisos: quien solo necesita... |
| `LabelGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/LabelGatewayInterface.php:21` | Narrow read-only port onto xplaya_label - the same shape as PermissionGatewayInterface: a small, simply-keyed table, read whole per locale rather than row by row, so a plain PDO implementation is enough and Doctrine DBAL buys nothing her... |
| ★ `LabelResolverInterface` | interface | `packages/xplaya-core/src/Access/Contract/LabelResolverInterface.php:28` | Resolves one label key to display text. |
| `LayoutGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/LayoutGatewayInterface.php:31` | Lee y escribe xplaya_entity_layout - el árbol de filas/celdas de detalle/formulario, uno por entidad, independiente de xplaya_entity_definition a propósito (mismo criterio que EntityFormulaGatewayInterface): alcanza por igual a una entid... |
| `ListLayoutGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/ListLayoutGatewayInterface.php:43` | Lee y escribe xplaya_entity_list_layout - que campos muestra la vista LISTA de una entidad y en que orden, uno por entidad, independiente de xplaya_entity_layout (ese es el layout de DETALLE/formulario, un grid de filas/celdas con ancho;... |
| ★ `MailSenderInterface` | interface | `packages/xplaya-core/src/Access/Contract/MailSenderInterface.php:12` | Sends one plain e-mail. |
| `MenuGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/MenuGatewayInterface.php:62` | Fuente del menu de navegacion: que aparece en el sidebar, en que orden, agrupado como que, visible u oculto - todo editable desde /admin/menu sin tocar _app_layout.html.twig ni redesplegar. |
| `MigrationGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/MigrationGatewayInterface.php:12` | The control table of the schema migrations (which .sql files of database/migraciones/ this instance already ran) and the one door through which their statements reach the database. |
| ★ `NotificationGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/NotificationGatewayInterface.php:17` | Storage of notices and of the e-mails that follow them. |
| `NumericAdjusterInterface` | interface | `packages/xplaya-core/src/Access/Contract/NumericAdjusterInterface.php:21` | Adds to (or subtracts from) a numeric field of one record, in a single statement the database evaluates. |
| `OutboundCallGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/OutboundCallGatewayInterface.php:18` | Storage of the outgoing call queue (xplaya_outbound_call). |
| `PdfRendererInterface` | interface | `packages/xplaya-core/src/Access/Contract/PdfRendererInterface.php:9` | Convierte el HTML de una plantilla en un archivo PDF. _(inferido)_ |
| `PermissionGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/PermissionGatewayInterface.php:16` | Narrow read-only port onto the permission engine's own tables (role_permission, role_permission_field, entity_team) - the only thing ScopeResolver/FieldSecurity need. |
| `PhysicalTableCatalogInterface` | interface | `packages/xplaya-core/src/Access/Contract/PhysicalTableCatalogInterface.php:13` | Qué tablas existen de verdad en la base. |
| `PostInstallInterface` | interface | `packages/xplaya-core/src/Access/Contract/PostInstallInterface.php:11` | What needs the application already configured (help texts, compiled assets). |
| `PrintTemplateGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/PrintTemplateGatewayInterface.php:14` | Storage of print templates (xplaya_print_template). |
| `PrintTemplateRendererInterface` | interface | `packages/xplaya-core/src/Access/Contract/PrintTemplateRendererInterface.php:16` | Turns the Twig/HTML parts of a template into a document, inside a closed sandbox: only the tags, filters and properties the print templates are documented to use exist. |
| `PullGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/PullGatewayInterface.php:14` | Storage of the timetable, the cursor and the history of the scheduled reads (xplaya_connector_pull_state and xplaya_connector_pull_run). |
| `RecordLockGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/RecordLockGatewayInterface.php:13` | The "locked" state of a record: while it is on, the record cannot be edited or deleted by a person. |
| `RelationButtonLayoutGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/RelationButtonLayoutGatewayInterface.php:41` | Lee y escribe xplaya_relation_button_layout (B048, pedido de Cristian: "los botones ... |
| `RelationGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/RelationGatewayInterface.php:23` | Reads and writes xplaya_relation_definition - one row per declared One-to-Many/Many-to-One relationship between two entities. |
| `ReportGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/ReportGatewayInterface.php:13` | Storage of reports (xplaya_report). |
| `ReportPlacementGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/ReportPlacementGatewayInterface.php:13` | Storage of where a report is shown outside a dashboard (xplaya_report_placement). |
| `RolePermissionAdminGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/RolePermissionAdminGatewayInterface.php:36` | Read/write port onto the permission engine's own administration tables (B002): `xplaya_role`, `xplaya_role_permission`, `xplaya_role_permission_field`, `xplaya_role_permission_global`. |
| `ScheduleCalculatorInterface` | interface | `packages/xplaya-core/src/Access/Contract/ScheduleCalculatorInterface.php:8` | Reads cron expressions (five fields) and says when they fire next. |
| `SchemaGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/SchemaGatewayInterface.php:26` | What Admin\SchemaSynchronizer needs to create an entity, add an instant field, and change a field's type via expand-and-contract: write the definition tables, run the DDL, verify against information_schema, and track the async backfill job. |
| `SchemaJobDispatcherInterface` | interface | `packages/xplaya-core/src/Access/Contract/SchemaJobDispatcherInterface.php:15` | The one seam through which Admin\SchemaSynchronizer reaches the async machinery without importing a single Symfony class (CLAUDE.md regla 13). |
| `SchemaLockInterface` | interface | `packages/xplaya-core/src/Access/Contract/SchemaLockInterface.php:16` | A short-lived, cross-process lock guarding schema operations on this instance ("concurrencia entre instancias" - bounded to *within* one instance, since deployment is one database per client, so nothing distributed is needed). |
| `ScopeResolverInterface` | interface | `packages/xplaya-core/src/Access/Contract/ScopeResolverInterface.php:11` | Convierte actor + entidad + acción en un `ScopePredicate` (qué filas alcanza) y calcula qué roles dan acceso a una fila concreta. _(inferido)_ |
| `SearchLayoutGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/SearchLayoutGatewayInterface.php:18` | Lee y escribe xplaya_entity_search_layout - qué campos recorre el cuadro de búsqueda del listado de una entidad, uno por entidad. |
| `SecretCipherInterface` | interface | `packages/xplaya-core/src/Access/Contract/SecretCipherInterface.php:11` | Encrypts a secret (such as an API key) before it is stored, and reads it back. |
| `SelectionRuleGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/SelectionRuleGatewayInterface.php:14` | Reads and writes the selection rules of every entity and the per-relation choice of which one applies (inherit the entity's default, none, or a specific rule). |
| `ServiceCredentialGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/ServiceCredentialGatewayInterface.php:23` | Reads and provisions credentials of user_type='service' on `xplaya_user`. |
| `SessionTimeZoneInterface` | interface | `packages/xplaya-core/src/Access/Contract/SessionTimeZoneInterface.php:14` | Pone en vigor la zona horaria del sistema para lo que queda de la ejecución: la zona por defecto de PHP y la de la sesión de la base de datos, de modo que toda fecha y hora que el sistema genera (creación y modificación de un registro, N... |
| `SmallDetailLayoutGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/SmallDetailLayoutGatewayInterface.php:39` | Lee y escribe xplaya_entity_small_detail_layout (B041, pedido de Cristian: "Agrega otra configuración para layout/smallDetail. |
| `SmallListLayoutGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/SmallListLayoutGatewayInterface.php:39` | Lee y escribe xplaya_entity_small_list_layout (B041, pedido de Cristian: "Agrega otra configuración para layout/smallList. |
| `StorageConfigurationInterface` | interface | `packages/xplaya-core/src/Access/Contract/StorageConfigurationInterface.php:8` | Where and how files are stored, as saved in the settings screen. |
| `SystemActorProviderInterface` | interface | `packages/xplaya-core/src/Access/Contract/SystemActorProviderInterface.php:23` | Who the automation engine acts as. |
| `SystemSettingGatewayInterface` | interface | `packages/xplaya-core/src/Access/Contract/SystemSettingGatewayInterface.php:25` | Lee y escribe xplaya_system_setting - valores GLOBALES del sistema, una fila unica (id fijo en 1), independiente de xplaya_entity_definition a proposito: esto no es una entidad, no tiene ACL propia, no aparece en /admin/schema. |
| `TimeZoneProviderInterface` | interface | `packages/xplaya-core/src/Access/Contract/TimeZoneProviderInterface.php:8` | The time zone the instance works in (the one chosen in the settings screen). |
| `TransactionRunnerInterface` | interface | `packages/xplaya-core/src/Access/Contract/TransactionRunnerInterface.php:12` | Runs a piece of work as one transaction: all of its writes are confirmed together, or none is. |

## Access/Dashboard

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| ★ `ChartType` | enum | `packages/xplaya-core/src/Access/Dashboard/ChartType.php:13` | How a report is drawn. |
| ★ `Dashboard` | final class | `packages/xplaya-core/src/Access/Dashboard/Dashboard.php:15` | A tab of the home screen. |
| ★ `DashboardLayout` | final class | `packages/xplaya-core/src/Access/Dashboard/DashboardLayout.php:14` | Where each panel of a dashboard sits on the 12-column grid. |
| ★ `DashboardPanel` | final class | `packages/xplaya-core/src/Access/Dashboard/DashboardPanel.php:14` | One block of a dashboard. |
| ★ `DashboardPeriod` | enum | `packages/xplaya-core/src/Access/Dashboard/DashboardPeriod.php:13` | The period a person picks on a dashboard. |
| `InvalidReportingConfigException` | final class | `packages/xplaya-core/src/Access/Dashboard/InvalidReportingConfigException.php:8` | A report, dashboard or panel that cannot be saved; lists every problem found at once. |
| ★ `PanelKind` | interface | `packages/xplaya-core/src/Access/Dashboard/PanelKind.php:21` | A type of panel a dashboard can hold. |
| `PanelKindRegistry` | final class | `packages/xplaya-core/src/Access/Dashboard/PanelKindRegistry.php:8` | The panel kinds this installation knows, by their `kind`. |
| ★ `PanelRequest` | final class | `packages/xplaya-core/src/Access/Dashboard/PanelRequest.php:14` | What the viewer asked of a panel besides "show me": the period of the dashboard (both ends included, 'Y-m-d') and, in a breakdown, the groups already chosen. |
| `Report` | final class | `packages/xplaya-core/src/Access/Dashboard/Report.php:8` | Un informe guardado: id, nombre, entidad y definición. _(inferido)_ |
| ★ `ReportDefinition` | final class | `packages/xplaya-core/src/Access/Dashboard/ReportDefinition.php:20` | What a report shows, stored as JSON. |
| ★ `ReportLevel` | final class | `packages/xplaya-core/src/Access/Dashboard/ReportLevel.php:15` | One step down in a report's breakdown: the field the groups of that step are made of, cut by a granularity when it is a date. |
| `ReportPanelKind` | final class | `packages/xplaya-core/src/Access/Dashboard/ReportPanelKind.php:14` | The panel that shows one report. |
| ★ `ReportPlacement` | final class | `packages/xplaya-core/src/Access/Dashboard/ReportPlacement.php:14` | Where a report is shown outside a dashboard: in a strip above the detail of the records of an entity, in a column to the right of that detail, or above the list of that entity. |
| `ReportRunner` | final class | `packages/xplaya-core/src/Access/Dashboard/ReportRunner.php:18` | Runs a report for an actor and returns plain data a template or a JSON endpoint can use. |

## Access/Exception

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| ★ `AccessDeniedException` | final class | `packages/xplaya-core/src/Access/Exception/AccessDeniedException.php:16` | None of the actor's roles grant access to the entity/action/row in question (ScopePredicate::$noAccess === true). |
| ★ `AccessException` | abstract class | `packages/xplaya-core/src/Access/Exception/AccessException.php:10` | Base abstracta (`RuntimeException`) de las excepciones de acceso a datos; la API las traduce a 403/404/422 vía `ApiExceptionListener`. _(inferido)_ |
| `AiUnavailableException` | final class | `packages/xplaya-core/src/Access/Exception/AiUnavailableException.php:12` | La IA no pudo responder: falta configurarla, el proveedor rechazó la llamada o la respuesta vino incompleta. |
| ★ `AssignmentNotAllowedException` | final class | `packages/xplaya-core/src/Access/Exception/AssignmentNotAllowedException.php:16` | The actor tried to assign a record to another user beyond what their role-level Assignment permission allows. |
| `AutomationRuleException` | final class | `packages/xplaya-core/src/Access/Exception/AutomationRuleException.php:15` | An automation rule failed while running. |
| ★ `ConditionalRequiredFieldException` | final class | `packages/xplaya-core/src/Access/Exception/ConditionalRequiredFieldException.php:18` | Un campo que una dependencia vuelve obligatorio llegó vacío. |
| ★ `DataPrivacyNotAllowedException` | final class | `packages/xplaya-core/src/Access/Exception/DataPrivacyNotAllowedException.php:15` | The actor lacks the `dataPrivacy` global permission for this entity type Separate from AccessDeniedException on purpose: this is not a row/field-scope denial, it is the role-level gate that view/anonymize personal-data operations require... |
| ★ `DuplicateAutonumberException` | final class | `packages/xplaya-core/src/Access/Exception/DuplicateAutonumberException.php:14` | An autonumber value that arrived with the record (an import, the API) is already in use by another one. |
| ★ `FieldNotAllowedException` | final class | `packages/xplaya-core/src/Access/Exception/FieldNotAllowedException.php:14` | A create/update was attempted with a field outside editableFields() for every role the actor has with access to the row. |
| ★ `FieldValueException` | abstract class | `packages/xplaya-core/src/Access/Exception/FieldValueException.php:15` | Un valor de un campo no pasa una validación de forma. |
| ★ `FormulaException` | final class | `packages/xplaya-core/src/Access/Exception/FormulaException.php:26` | A computed field's formula failed - either FormulaEvaluatorInterface:: validate() rejected it when an administrator saved it (bad syntax, a reference to a field that does not exist), or evaluate() failed while DataAccess::create()/update... |
| ★ `InvalidActionResponseException` | final class | `packages/xplaya-core/src/Access/Exception/InvalidActionResponseException.php:15` | La respuesta a un registro con botones de acción no es válida: ya había sido respondido y la respuesta no se cambia. |
| ★ `InvalidEnumValueException` | final class | `packages/xplaya-core/src/Access/Exception/InvalidEnumValueException.php:20` | Un valor no está en el catálogo activo del campo Enum (B007) - tirada por RowMapper::toColumns(), la misma validación de FORMA que InvalidFieldFormatException (todo lo anterior en el motor era de permiso, no de forma). |
| ★ `InvalidFieldFormatException` | final class | `packages/xplaya-core/src/Access/Exception/InvalidFieldFormatException.php:27` | Un valor no calza con el FieldFormat declarado del campo (Teléfono/ Correo/Link) - tirada por RowMapper::toColumns(), la primera validación de FORMA que este motor aplica a un valor (todo lo anterior era permiso, no forma). |
| ★ `InvalidFieldPatternException` | final class | `packages/xplaya-core/src/Access/Exception/InvalidFieldPatternException.php:24` | Un valor PRESENTE no cumple `FieldDefinition::$validationPattern` - tirada por RowMapper::toColumns(), igual criterio que InvalidFieldFormatException (a la que acompaña, no reemplaza: un campo puede tener $format y $validationPattern a l... |
| ★ `InvalidFieldValueException` | final class | `packages/xplaya-core/src/Access/Exception/InvalidFieldValueException.php:14` | A value that does not fit the field's type or size (text in a number, a date that does not exist). |
| ★ `InvalidFileException` | final class | `packages/xplaya-core/src/Access/Exception/InvalidFileException.php:14` | A file field was given something it cannot take: a file that is too big or of a type that is not allowed, or an id that is not a file this person uploaded for that field. |
| ★ `InvalidMatrixValueException` | final class | `packages/xplaya-core/src/Access/Exception/InvalidMatrixValueException.php:14` | The value of a matrix field is not a list of rows of the shape the field declares. |
| ★ `PasswordRequiredException` | final class | `packages/xplaya-core/src/Access/Exception/PasswordRequiredException.php:14` | Un usuario de tipo Regular se crea sin contraseña: quedaría activo pero sin forma de iniciar sesión. |
| `ProtectedRecordException` | final class | `packages/xplaya-core/src/Access/Exception/ProtectedRecordException.php:8` | A change was attempted on a record the system itself relies on (see SystemRecords). |
| ★ `RecordLockedException` | final class | `packages/xplaya-core/src/Access/Exception/RecordLockedException.php:15` | A person tried to edit or delete a record that is locked. |
| ★ `RelationLinkNotAppliedException` | final class | `packages/xplaya-core/src/Access/Exception/RelationLinkNotAppliedException.php:14` | Linking a record through a relation changed nothing: the field that holds the link is hidden for that record by a field dependency, so the save dropped it. |
| ★ `RelationLockedException` | final class | `packages/xplaya-core/src/Access/Exception/RelationLockedException.php:18` | Se intentó agregar, seleccionar, quitar o modificar los registros de una relación que una dependencia deja de solo lectura según el estado actual del registro padre. |
| ★ `RequiredFieldMissingException` | final class | `packages/xplaya-core/src/Access/Exception/RequiredFieldMissingException.php:21` | Un campo "Requerido" (regla de NEGOCIO, separada de nullable/NOT NULL en la base) llegó vacío o ausente y no tiene un valor de respaldo (requiredDefault) configurado - tirada por RowMapper::toColumns(), mismo lugar donde ya viven las val... |
| ★ `SelectionRuleException` | final class | `packages/xplaya-core/src/Access/Exception/SelectionRuleException.php:14` | A record chosen to link does not meet the selection rule of that relation. |
| `StorageUnavailableException` | final class | `packages/xplaya-core/src/Access/Exception/StorageUnavailableException.php:8` | The file storage (disk or S3) is not configured or did not answer. |
| ★ `TeamOutOfScopeException` | final class | `packages/xplaya-core/src/Access/Exception/TeamOutOfScopeException.php:13` | create/edit with access level 'team' trying to assign the record to a team the actor does not belong to. |
| ★ `UnknownEntityException` | final class | `packages/xplaya-core/src/Access/Exception/UnknownEntityException.php:10` | El nombre de entidad no existe; la API responde 404. _(inferido)_ |

## Access/Help

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `AdminHelpContexts` | final class | `packages/xplaya-core/src/Access/Help/AdminHelpContexts.php:13` | The help contexts of the administration screens. |
| `HelpContextKey` | final class | `packages/xplaya-core/src/Access/Help/HelpContextKey.php:15` | The name of a screen, as help refers to it: "<Entity>.<view>" with view list, edit or detail ("Entity.*" covers all three), or one of the special contexts that belong to no entity ("Dashboard.home"). |
| `HelpContextResolver` | final class | `packages/xplaya-core/src/Access/Help/HelpContextResolver.php:19` | Which help entries a screen offers. |
| `HelpEntry` | final class | `packages/xplaya-core/src/Access/Help/HelpEntry.php:14` | A help entry: a short guide for one process, shown in the side panel. |
| `HelpEntryValidator` | final class | `packages/xplaya-core/src/Access/Help/HelpEntryValidator.php:19` | The one set of rules for help content, shared by the editing screen and the seed importer so a file and a screen can never disagree about what is valid. |
| `HelpStep` | final class | `packages/xplaya-core/src/Access/Help/HelpStep.php:8` | One step of a help entry: a sentence in minimal Markdown and, optionally, the screen where it is done. |
| `HelpText` | final class | `packages/xplaya-core/src/Access/Help/HelpText.php:13` | The text of a step as HTML. |
| `InvalidHelpException` | final class | `packages/xplaya-core/src/Access/Help/InvalidHelpException.php:8` | Help content that cannot be saved or imported; lists every problem found at once, each one on its own. |
| `ValidatedHelp` | final class | `packages/xplaya-core/src/Access/Help/ValidatedHelp.php:8` | What the validator found in one entry: the content when it is sound, and every problem when it is not. |

## Access/Import

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `CsvCell` | final class | `packages/xplaya-core/src/Access/Import/CsvCell.php:13` | A spreadsheet runs a cell that starts with =, +, - or @ as a formula, so a value typed by anyone could run in the spreadsheet of whoever opens an export. |
| ★ `CsvImporter` | final class | `packages/xplaya-core/src/Access/Import/CsvImporter.php:44` | Loads records from a CSV file through DataAccess, one row at a time, as the person importing: the same permissions, validation, formulas and rules as typing each record by hand. |
| ★ `ImportReport` | final class | `packages/xplaya-core/src/Access/Import/ImportReport.php:13` | What an import did, row by row. |

## Access/Install

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `InstallException` | final class | `packages/xplaya-core/src/Access/Install/InstallException.php:11` | The installation could not go on. |
| `InstallInput` | final class | `packages/xplaya-core/src/Access/Install/InstallInput.php:11` | What a person has to tell the installer. |
| `InstallState` | final class | `packages/xplaya-core/src/Access/Install/InstallState.php:13` | Decides whether this instance is already installed, without touching the database: a database that is down must never bring the installer back. |

## Access/Meta

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| ★ `Autonumber` | final class | `packages/xplaya-core/src/Access/Meta/Autonumber.php:14` | How the text of a FieldFormat::Autonumber field is built from its settings: a fixed prefix followed by the sequence number padded with zeros to a minimum width. |
| `BoolIcon` | enum | `packages/xplaya-core/src/Access/Meta/BoolIcon.php:11` | Icon that stands for a yes/no field on screen (off / on) instead of the checkbox. |
| `DateDisplayFormat` | enum | `packages/xplaya-core/src/Access/Meta/DateDisplayFormat.php:31` | Cómo se muestra un valor de fecha en listado/detalle (B045) - un valor GLOBAL del sistema (Admin\SystemSettingsAdministrator::getDateFormat(), `/admin/settings`), nunca por campo: aplica por igual a todo `FieldType::Date`/`DateTime` de c... |
| ★ `DatePrecision` | enum | `packages/xplaya-core/src/Access/Meta/DatePrecision.php:46` | Granularidad de un campo `FieldType::Date` (B045, pedido de Cristian: "en desarrollos anteriores he tenido que implementar diferentes tipos de formatos para fecha... |
| `DependencyEffect` | enum | `packages/xplaya-core/src/Access/Meta/DependencyEffect.php:12` | Qué le pasa a un campo cuando se cumple la condición de una dependencia. |
| `DependencyOperator` | enum | `packages/xplaya-core/src/Access/Meta/DependencyOperator.php:12` | Cómo se compara el valor del campo de referencia con los valores de la regla. |
| ★ `DetailLayout` | final class | `packages/xplaya-core/src/Access/Meta/DetailLayout.php:32` | El árbol de filas/celdas que gobierna cómo se ven la vista de detalle y el formulario de alta/edición de una entidad - un layout COMPARTIDO entre ambos, nunca dos independientes (misma decisión que ya vale para Layout::$detailFields, que... |
| ★ `DetailLayoutCell` | final class | `packages/xplaya-core/src/Access/Meta/DetailLayoutCell.php:31` | Una celda dentro de una fila de DetailLayout: un campo, un separador o un espaciador, con su ancho en doceavos (grid de 12 unidades, igual que las clases col-* de Bootstrap/Tabler) - nunca celdas de ancho fijo, para que un checkbox angos... |
| ★ `DetailLayoutRow` | final class | `packages/xplaya-core/src/Access/Meta/DetailLayoutRow.php:16` | Una fila de DetailLayout: sus celdas, en orden. |
| ★ `EntityMeta` | final class | `packages/xplaya-core/src/Access/Meta/EntityMeta.php:30` | Everything the engine knows about an entity - and the ONLY thing it knows. |
| ★ `EnumColor` | final class | `packages/xplaya-core/src/Access/Meta/EnumColor.php:13` | Color opcional de un valor de Lista: uno de cinco predefinidos o uno personalizado en hexadecimal '#RRGGBB'. |
| ★ `FieldDefinition` | final class | `packages/xplaya-core/src/Access/Meta/FieldDefinition.php:23` | One field of an entity, and the ONE place the camelCase (logical) / snake_case (physical column) split lives - matching EspoCRM, where the ORM/API/metadata speak camelCase (`creditLimit`) and the database column stays snake_case (`credit... |
| ★ `FieldDependency` | final class | `packages/xplaya-core/src/Access/Meta/FieldDependency.php:17` | Una regla de dependencia entre dos campos de la misma entidad: el campo afectado cambia de comportamiento (se muestra, o es obligatorio) solo cuando el campo de referencia cumple la condición. |
| ★ `FieldEnumOption` | final class | `packages/xplaya-core/src/Access/Meta/FieldEnumOption.php:29` | Un valor del catálogo de un campo `FieldType::Enum` administrado (B007) - $value es lo que efectivamente se guarda en la columna (el mismo VARCHAR de siempre, ver SchemaGateway::sqlTypeFor()), $label es lo que ve el administrador/usuario... |
| ★ `FieldFormat` | enum | `packages/xplaya-core/src/Access/Meta/FieldFormat.php:41` | Pista de formato de entrada/salida para un campo `FieldType::String` - nunca aplica a otro tipo (validado en Admin\SchemaSynchronizer::addField()). |
| ★ `FieldType` | enum | `packages/xplaya-core/src/Access/Meta/FieldType.php:31` | Storage/serialization shape of a field, independent of both the SQL column type and any future frontend widget. |
| ★ `FieldVisibility` | enum | `packages/xplaya-core/src/Access/Meta/FieldVisibility.php:33` | How a field relates to the per-role field security mechanism (role_permission_field / FieldSecurityInterface). |
| `FileList` | final class | `packages/xplaya-core/src/Access/Meta/FileList.php:12` | The value of a multiple-files field: the ids of its files, in the order they were added, kept in one text column separated by commas (ids never contain one). |
| `JunctionNaming` | final class | `packages/xplaya-core/src/Access/Meta/JunctionNaming.php:26` | The one convention a dedicated junction table's two columns follow, everywhere this engine writes or reads one: the entity name in snake_case, plus `_id` - e.g. 'Account' -> 'account_id'. |
| ★ `Layout` | final class | `packages/xplaya-core/src/Access/Meta/Layout.php:30` | Which fields a list view and a detail view show, and in what order - the "Layout" quarter of Cristian's Clase/Modelo/Layout/i18n proposal. |
| ★ `LinkTemplate` | enum | `packages/xplaya-core/src/Access/Meta/LinkTemplate.php:36` | Cómo un campo `FieldFormat::Link` construye su link clickeable (B035, pedido verbatim de Cristian: "renombrar a Link, con plantillas seleccionables: mailto:, tel:, https://DOMINIO, WhatsApp (https://wa.me/DOMINIO)"). |
| ★ `MatrixColumn` | final class | `packages/xplaya-core/src/Access/Meta/MatrixColumn.php:13` | One column of a matrix field: the name a row uses as key (camelCase, like a logical field name), the label people read, and what it holds. |
| ★ `MatrixColumnType` | enum | `packages/xplaya-core/src/Access/Meta/MatrixColumnType.php:13` | What a column of a matrix field holds. |
| ★ `RelationDefinition` | final class | `packages/xplaya-core/src/Access/Meta/RelationDefinition.php:10` | Relación declarada de una entidad: nombre, tipo, entidad destino, tabla puente y visibilidad de los botones del panel de relacionados. _(inferido)_ |
| ★ `RelationType` | enum | `packages/xplaya-core/src/Access/Meta/RelationType.php:17` | Shape of a relation, for documentation/tooling purposes (the future Entity Manager UI, mainly) - relate() in DataAccessInterface does not branch on this today, it is told the relation name and re-derives the join itself. |
| `SchemaJobStatus` | enum | `packages/xplaya-core/src/Access/Meta/SchemaJobStatus.php:25` | The state of an asynchronous schema operation. |
| `TableNaming` | final class | `packages/xplaya-core/src/Access/Meta/TableNaming.php:28` | Del nombre lógico de una tabla al nombre físico. |
| `TimeDisplayFormat` | enum | `packages/xplaya-core/src/Access/Meta/TimeDisplayFormat.php:19` | Cómo se muestra un valor de hora en listado/detalle (B045) - mismo criterio que DateDisplayFormat: un valor GLOBAL (`/admin/settings`, Admin\SystemSettingsAdministrator::getTimeFormat()), aplica a todo `FieldType::Time`/`DateTime` de cua... |

## Access/Migration

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `ExpectedEffects` | final class | `packages/xplaya-core/src/Access/Migration/ExpectedEffects.php:17` | What a set of migration files leaves behind in the schema, read from their statements: the tables they create and the columns they add. |
| `MigrationFailedException` | final class | `packages/xplaya-core/src/Access/Migration/MigrationFailedException.php:12` | A migration could not be run. |
| `MigrationFile` | final class | `packages/xplaya-core/src/Access/Migration/MigrationFile.php:8` | One .sql file of the migrations folder, already read and split. |
| `MigrationFolder` | final class | `packages/xplaya-core/src/Access/Migration/MigrationFolder.php:8` | The .sql files of the migrations folder, in the order they are applied. |
| `SqlStatementSplitter` | final class | `packages/xplaya-core/src/Access/Migration/SqlStatementSplitter.php:15` | Splits the text of a .sql file into the statements it holds, so each one can be run (and reported) on its own. |

## Access/Notification

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| ★ `EmailDispatcher` | final class | `packages/xplaya-core/src/Access/Notification/EmailDispatcher.php:17` | Sends the e-mail of notices that asked for one. |
| ★ `NotificationRow` | final class | `packages/xplaya-core/src/Access/Notification/NotificationRow.php:12` | One notice in a person's inbox. |
| ★ `Notifier` | final class | `packages/xplaya-core/src/Access/Notification/Notifier.php:21` | Puts a notice in the inbox of each recipient, and queues their e-mail when asked. |
| ★ `PendingEmail` | final class | `packages/xplaya-core/src/Access/Notification/PendingEmail.php:12` | A notice whose e-mail is due to go out, with where it goes. |

## Access/Permission

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| ★ `AccessLevel` | enum | `packages/xplaya-core/src/Access/Permission/AccessLevel.php:10` | Alcance de un permiso de entidad: `no`, `own`, `team` o `all`. _(inferido)_ |
| ★ `Action` | enum | `packages/xplaya-core/src/Access/Permission/Action.php:10` | Acción sobre una entidad: `create`, `read`, `edit` o `delete`. _(inferido)_ |
| `DataPrivacyAction` | enum | `packages/xplaya-core/src/Access/Permission/DataPrivacyAction.php:13` | The two operations the `dataPrivacy` global permission gates. |
| ★ `GlobalPermission` | enum | `packages/xplaya-core/src/Access/Permission/GlobalPermission.php:27` | Role-level permissions: the ones that hang off no entity at all, taken from EspoCRM's own Role "Permissions" tab. |
| `GlobalPermissionValue` | enum | `packages/xplaya-core/src/Access/Permission/GlobalPermissionValue.php:17` | The values a role-level permission can take, matching EspoCRM's own vocabulary: yes/no for the boolean ones, all/team/no for the scoped ones. |
| ★ `UserType` | enum | `packages/xplaya-core/src/Access/Permission/UserType.php:10` | Tipo de actor: `regular` (persona) o `service` (credencial de servicio). _(inferido)_ |

## Access/Print

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `InvalidPrintTemplateException` | final class | `packages/xplaya-core/src/Access/Print/InvalidPrintTemplateException.php:8` | A template that cannot be saved; lists every problem found at once. |
| `PrintCollection` | final class | `packages/xplaya-core/src/Access/Print/PrintCollection.php:13` | The records of a "many" relation, for `{% for linea in registro.lineas %}`. |
| `PrintContext` | final class | `packages/xplaya-core/src/Access/Print/PrintContext.php:27` | What one printout shares between all its records: who is printing, how far a template may reach and what it has already loaded. |
| `PrintException` | class | `packages/xplaya-core/src/Access/Print/PrintException.php:8` | Base of everything that can go wrong while printing; the message is meant to be shown to the person who asked. |
| `PrintFormatter` | final class | `packages/xplaya-core/src/Access/Print/PrintFormatter.php:14` | Number, money and date formatting for print templates. |
| `PrintHtml` | final class | `packages/xplaya-core/src/Access/Print/PrintHtml.php:15` | Puts the three rendered parts of a template into one HTML document ready for the PDF engine: the header and the footer are fixed blocks that repeat on every page, inside margins that reserve exactly the height the template declares; the ... |
| `PrintLimitExceededException` | final class | `packages/xplaya-core/src/Access/Print/PrintLimitExceededException.php:8` | A template reached further than the limits allow (depth or number of related rows); never prints an incomplete document. |
| `PrintNameChecker` | final class | `packages/xplaya-core/src/Access/Print/PrintNameChecker.php:17` | Looks in the text of a template for names that do not exist: a typo such as `registro.totl` prints empty without any error, so the person editing the template would never find out. |
| `PrintRecord` | final class | `packages/xplaya-core/src/Access/Print/PrintRecord.php:23` | A record as a print template sees it: `registro.campo` for a field, `registro.cliente` for a "one" relation (another PrintRecord) and `registro.lineas` for a "many" relation (a PrintCollection to loop over). |
| `PrintRenderException` | final class | `packages/xplaya-core/src/Access/Print/PrintRenderException.php:8` | The template could not be turned into a document (syntax error, forbidden construct, engine failure). |
| `PrintTemplate` | final class | `packages/xplaya-core/src/Access/Print/PrintTemplate.php:12` | One print template of an entity: three Twig/HTML parts (header and footer repeat on every page, the body flows) plus the paper they are printed on. |
| `PrintTemplateNotFoundException` | final class | `packages/xplaya-core/src/Access/Print/PrintTemplateNotFoundException.php:8` | There is no active template with that id for that entity, or no record the actor can read. |
| `PrintedDocument` | final class | `packages/xplaya-core/src/Access/Print/PrintedDocument.php:7` | El PDF generado y su nombre de archivo seguro. _(inferido)_ |
| `RecordPrinter` | final class | `packages/xplaya-core/src/Access/Print/RecordPrinter.php:25` | Prints one record with one template: reads the record as the actor (so a record or field out of reach is simply not there), renders the template and hands the HTML to the PDF engine. |

## Access/Query

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| ★ `AggregateBucket` | final class | `packages/xplaya-core/src/Access/Query/AggregateBucket.php:14` | One group of an aggregate chosen to look inside it: the records whose `$field`, cut by `$granularity` when it is a date, falls in the bucket named `$value` (the same key aggregate() returns for that group). |
| ★ `AggregateCriteria` | final class | `packages/xplaya-core/src/Access/Query/AggregateCriteria.php:14` | What DataAccess::aggregate() should compute. |
| ★ `AggregateMeasure` | final class | `packages/xplaya-core/src/Access/Query/AggregateMeasure.php:16` | One number an aggregate computes per group. |
| ★ `AggregateResult` | final class | `packages/xplaya-core/src/Access/Query/AggregateResult.php:10` | Resultado de `aggregate()`: filas agrupadas y totales de cada medida. _(inferido)_ |
| ★ `AggregateRow` | final class | `packages/xplaya-core/src/Access/Query/AggregateRow.php:10` | Una fila agregada: grupo, serie y valor de cada medida. _(inferido)_ |
| ★ `DateGranularity` | enum | `packages/xplaya-core/src/Access/Query/DateGranularity.php:12` | How a date field is bucketed when it is used to group an aggregate. |
| ★ `MeasureFunction` | enum | `packages/xplaya-core/src/Access/Query/MeasureFunction.php:10` | Función de una medida: `count`, `sum`, `avg`, `avgMinutes` o `ratio`. _(inferido)_ |
| ★ `QueryCriteria` | final class | `packages/xplaya-core/src/Access/Query/QueryCriteria.php:14` | Filters/order/pagination requested by the caller for list() or relate(). |
| `QueryFragment` | final class | `packages/xplaya-core/src/Access/Query/QueryFragment.php:7` | Fragmento SQL parametrizado (`sql` + `parameters`) que expresa una condición de alcance. _(inferido)_ |
| ★ `ResultCollection` | final class | `packages/xplaya-core/src/Access/Query/ResultCollection.php:15` | Result of list()/relate(): rows with the field mask already applied (fields the actor cannot read simply do not appear in each row, they are never returned as null) plus the unpaginated total, for list UI. |
| `ScopePredicate` | final class | `packages/xplaya-core/src/Access/Query/ScopePredicate.php:7` | Resultado de resolver un alcance: acceso total, denegado, o condicional con un `QueryFragment` y los roles que contribuyen. _(inferido)_ |

## Access/Selection

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `SelectionCondition` | final class | `packages/xplaya-core/src/Access/Selection/SelectionCondition.php:8` | One comparison of a selection rule: a field, an operator and its values (always strings). |
| `SelectionGroup` | final class | `packages/xplaya-core/src/Access/Selection/SelectionGroup.php:8` | A set of conditions and sub-groups joined by "and" (all) or "or" (any). |
| `SelectionOperator` | enum | `packages/xplaya-core/src/Access/Selection/SelectionOperator.php:10` | How one condition of a selection rule compares a field with its values. |
| `SelectionRule` | final class | `packages/xplaya-core/src/Access/Selection/SelectionRule.php:13` | A named rule saying which records of an entity may be chosen when linking them from another record. |
| `SelectionRuleCompiler` | final class | `packages/xplaya-core/src/Access/Selection/SelectionRuleCompiler.php:16` | Turns a rule into the SQL predicate the picker and the save-time check both use, so what the picker offers and what a save accepts can never disagree. |
| `SelectionRules` | final class | `packages/xplaya-core/src/Access/Selection/SelectionRules.php:12` | Answers "which selection rule governs choosing a record through this relation", once per request. |

## Access/Text

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| ★ `DateOps` | final class | `packages/xplaya-core/src/Access/Text/DateOps.php:17` | Date arithmetic for formulas and rules: adding time to a date and measuring the time between two. |
| `TextOps` | final class | `packages/xplaya-core/src/Access/Text/TextOps.php:14` | Pure text operations shared by the formula functions and the print template filters, so both behave exactly the same. |

## Admin

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `AgentAdministrator` | final class | `packages/xplaya-core/src/Admin/AgentAdministrator.php:19` | The automatic agent: its settings, a trial without sending anything, and the conversations. |
| `AutomationAdministrator` | final class | `packages/xplaya-core/src/Admin/AutomationAdministrator.php:32` | The only way a rule gets saved: the administration screen and the Setup IA operation both come through here, so nobody writes rules by another path and a rule that could never work never reaches the table. |
| `BrandingAdministrator` | final class | `packages/xplaya-core/src/Admin/BrandingAdministrator.php:18` | The images that brand the application: the logo for light backgrounds, the logo for dark backgrounds (the sidebar is always dark) and the favicon. |
| `ChannelAdministrator` | final class | `packages/xplaya-core/src/Admin/ChannelAdministrator.php:13` | Saves and checks the settings of the Meta channels. |
| `ChannelPrivacyAdministrator` | final class | `packages/xplaya-core/src/Admin/ChannelPrivacyAdministrator.php:24` | What a person can ask about the data the channels keep: forget it, and purge it with time. |
| `ConnectorAdministrator` | final class | `packages/xplaya-core/src/Admin/ConnectorAdministrator.php:40` | The only way a connector or one of its operations gets saved. |
| `DashboardAdministrator` | final class | `packages/xplaya-core/src/Admin/DashboardAdministrator.php:22` | The only way a dashboard, its roles and its panels get saved. |
| `HelpAdministrator` | final class | `packages/xplaya-core/src/Admin/HelpAdministrator.php:23` | The only way a help entry gets saved by hand. |
| `LeadConfigAdministrator` | final class | `packages/xplaya-core/src/Admin/LeadConfigAdministrator.php:26` | Where the forms of the lead ads are saved: validated against the real fields and permissions, and tried out. |
| `LeadSetup` | final class | `packages/xplaya-core/src/Admin/LeadSetup.php:28` | Leaves the channels ready to save records in one step: the Lead entity with its fields and list values, the service credential with its role, and the mapping. |
| `MenuAdministrator` | final class | `packages/xplaya-core/src/Admin/MenuAdministrator.php:37` | The business logic behind creating/editing/deleting/moving items on `/admin/menu` (B010) - what used to be handled as "SQL a mano": crear un grupo nuevo, editar la etiqueta/ícono/requiresAdmin de cualquier item, borrar un item, y mover u... |
| `MigrationRunner` | final class | `packages/xplaya-core/src/Admin/MigrationRunner.php:26` | Brings an existing database up to date with the .sql files of the migrations folder: runs, in order, the ones this instance has not run yet, and remembers which ones it ran (with a checksum, so a file edited after the fact is noticed ins... |
| `OutboundCallAdministrator` | final class | `packages/xplaya-core/src/Admin/OutboundCallAdministrator.php:19` | What an administrator can do with the outgoing queue: look at it, send a failed or dropped call again, give up one that is still waiting, and empty the content of old finished calls. |
| `PermissionAdministrator` | final class | `packages/xplaya-core/src/Admin/PermissionAdministrator.php:33` | The business logic behind `/admin/permissions` (B002): the matrix of entity x action x scope per role, field-level exceptions, and the role-level ("global") permissions - the frontend left for a later round, over the same three tables th... |
| `PrintTemplateAdministrator` | final class | `packages/xplaya-core/src/Admin/PrintTemplateAdministrator.php:25` | The only way a print template gets saved. |
| `ReportAdministrator` | final class | `packages/xplaya-core/src/Admin/ReportAdministrator.php:34` | The only way a report gets saved. |
| `ReportPlacementAdministrator` | final class | `packages/xplaya-core/src/Admin/ReportPlacementAdministrator.php:22` | The only way a report gets placed above a detail, to the right of it, or above a list. |
| `SchemaSynchronizer` | final class | `packages/xplaya-core/src/Admin/SchemaSynchronizer.php:68` | The one authorized path from "an administrator wants this" to "the table matches". |
| `SelectionRuleAdministrator` | final class | `packages/xplaya-core/src/Admin/SelectionRuleAdministrator.php:24` | Validates and stores the selection rules of an entity and the choice each relation makes about them. |
| ★ `SystemRequirements` | final class | `packages/xplaya-core/src/Admin/SystemRequirements.php:20` | Revisa que el servidor cumpla lo que xPlaya necesita para funcionar bien: versión de PHP, extensiones, límites de tiempo, memoria y subida de archivos, y carpetas con permiso de escritura. |
| `SystemSettingsAdministrator` | final class | `packages/xplaya-core/src/Admin/SystemSettingsAdministrator.php:45` | La logica de negocio detras de "/admin/settings" (B036): hoy solo la moneda base, mas adelante idioma/decimales/formato de moneda/zona horaria/separadores/formato de fecha - todo lo que Cristian ya mencionó para ir sumando incrementalmente. |

## Admin/Help

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `HelpImportReport` | final class | `packages/xplaya-core/src/Admin/Help/HelpImportReport.php:8` | What an import did (or, in a dry run, would do), entry by entry and in total. |
| `HelpImporter` | final class | `packages/xplaya-core/src/Admin/Help/HelpImporter.php:33` | Loads a seed file of help entries that a vertical ships. |

## Admin/Install

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `InstallService` | final class | `packages/xplaya-core/src/Admin/Install/InstallService.php:21` | Installs an instance: schema, the data every installation needs, the first administrator, the regional settings and the configuration file. |

## Admin/SetupIa

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `AiPlanGenerator` | final class | `packages/xplaya-core/src/Admin/SetupIa/AiPlanGenerator.php:18` | Pide el plan a la IA y lo revisa con las mismas reglas de siempre (parser y validador). |
| `OperationCatalog` | final class | `packages/xplaya-core/src/Admin/SetupIa/OperationCatalog.php:16` | La lista cerrada de operaciones que un plan puede pedir, con el tipo de cada argumento. |
| `OperationResult` | final class | `packages/xplaya-core/src/Admin/SetupIa/OperationResult.php:11` | Lo que pasó al ejecutar una operación del plan. |
| `PlanCheckResult` | final class | `packages/xplaya-core/src/Admin/SetupIa/PlanCheckResult.php:8` | Resultado de revisar el texto de un plan: el plan (si se pudo leer) y todos los problemas encontrados. |
| `PlanGenerationResult` | final class | `packages/xplaya-core/src/Admin/SetupIa/PlanGenerationResult.php:13` | Lo que devuelve el generador: el texto del plan para el editor y los problemas que aún tiene. |
| `PlanGeneratorInterface` | interface | `packages/xplaya-core/src/Admin/SetupIa/PlanGeneratorInterface.php:10` | Convierte la instrucción de una persona en un plan listo para revisar. |
| `PlanIssue` | final class | `packages/xplaya-core/src/Admin/SetupIa/PlanIssue.php:14` | Un problema encontrado al validar un plan de Setup IA. |
| `PlanOperation` | final class | `packages/xplaya-core/src/Admin/SetupIa/PlanOperation.php:13` | Una operación del plan, ya con la forma mínima verificada por SetupPlanParser (id, nombre de operación conocido, motivo y args del tipo correcto). |
| `PlanParseResult` | final class | `packages/xplaya-core/src/Admin/SetupIa/PlanParseResult.php:14` | Resultado de SetupPlanParser::parse(): o hay un plan (y entonces `issues` está vacío), o no lo hay y `issues` explica por qué. |
| `PlanRun` | final class | `packages/xplaya-core/src/Admin/SetupIa/PlanRun.php:19` | El avance de un plan: el plan mismo más el resultado de cada operación ya intentada. |
| `SchemaSnapshot` | final class | `packages/xplaya-core/src/Admin/SetupIa/SchemaSnapshot.php:26` | La "foto" del esquema que se le entrega a la IA y que el validador usa como punto de partida: solo estructura (entidades, campos, valores de Lista, relaciones, fórmula), jamás registros ni campos internos. |
| `SchemaSnapshotBuilder` | final class | `packages/xplaya-core/src/Admin/SetupIa/SchemaSnapshotBuilder.php:29` | Arma la foto del esquema desde el mismo catálogo que xPlaya usa para funcionar (EntityMetaProviderInterface). |
| `SchemaSnapshotSource` | interface | `packages/xplaya-core/src/Admin/SetupIa/SchemaSnapshotSource.php:8` | De dónde sale la foto del esquema. |
| `SetupPlan` | final class | `packages/xplaya-core/src/Admin/SetupIa/SetupPlan.php:12` | El plan que devuelve la IA (o que el usuario edita): una lista ordenada de operaciones más las listas de supuestos y de lo que xPlaya no puede hacer. |
| `SetupPlanChecker` | final class | `packages/xplaya-core/src/Admin/SetupIa/SetupPlanChecker.php:13` | Revisa el texto de un plan de punta a punta, sin ejecutar nada: lo lee (V1-V4) y, si se pudo leer, lo valida contra el esquema real de este momento (V5-V15). |
| `SetupPlanExecutor` | final class | `packages/xplaya-core/src/Admin/SetupIa/SetupPlanExecutor.php:39` | Ejecuta un plan ya validado, UNA operación por llamada, traduciendo cada operación del catálogo al método público de SchemaSynchronizer que corresponde. |
| `SetupPlanParser` | final class | `packages/xplaya-core/src/Admin/SetupIa/SetupPlanParser.php:14` | Lee el JSON de un plan y verifica solo su FORMA (reglas V1 a V4 del contrato): JSON válido, claves presentes, operaciones del catálogo, argumentos completos y del tipo correcto, ids sin repetir. |
| `SetupPlanPrompt` | final class | `packages/xplaya-core/src/Admin/SetupIa/SetupPlanPrompt.php:14` | Arma lo que se le envía a la IA. |
| `SetupPlanValidator` | final class | `packages/xplaya-core/src/Admin/SetupIa/SetupPlanValidator.php:47` | Revisa un plan YA bien formado (SetupPlanParser cubrió V1-V4) contra la foto del esquema, sin tocar la base: recorre las operaciones en orden sobre un SimulatedSchema, de modo que cada una se valide contra lo que las anteriores habrían c... |
| `SimulatedSchema` | final class | `packages/xplaya-core/src/Admin/SetupIa/SimulatedSchema.php:14` | El esquema "tal como quedaría" mientras SetupPlanValidator recorre un plan: arranca como copia de la foto (SchemaSnapshot) y cada operación sin errores le aplica su efecto, de modo que la operación siguiente se valide contra lo que las a... |

## Command

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `AddFieldCommand` | final class | `packages/xplaya-core/src/Command/AddFieldCommand.php:26` | `xplaya:schema:add-field` - Adds a field to an entity, when the operation is instant |
| `ChangeFieldTypeCommand` | final class | `packages/xplaya-core/src/Command/ChangeFieldTypeCommand.php:30` | `xplaya:schema:change-field-type` - Changes a field's type via expand-and-contract (starts the backfill; does not deprecate the old field) |
| `ContractFieldTypeCommand` | final class | `packages/xplaya-core/src/Command/ContractFieldTypeCommand.php:25` | `xplaya:schema:contract-field-type` - Retires the old field of a completed type change (deprecates it - data and column stay) |
| `CreateApiCredentialCommand` | final class | `packages/xplaya-core/src/Command/CreateApiCredentialCommand.php:28` | `xplaya:api-credential:create` - Provisions a new service credential (user_type=service) and assigns it a role |
| `CreateEntityCommand` | final class | `packages/xplaya-core/src/Command/CreateEntityCommand.php:32` | `xplaya:schema:create-entity` - Creates a new entity: an empty table with system columns only |
| `DispatchConnectorCallsCommand` | final class | `packages/xplaya-core/src/Command/DispatchConnectorCallsCommand.php:24` | `xplaya:connector:dispatch` - Envía las llamadas a sistemas externos que están en cola y reintenta las que fallaron (para el cron, una vez por minuto) |
| `ImportHelpCommand` | final class | `packages/xplaya-core/src/Command/ImportHelpCommand.php:27` | `xplaya:help:import` - Importa ayudas contextuales desde un archivo YAML (todo o nada) |
| `InstallCommand` | final class | `packages/xplaya-core/src/Command/InstallCommand.php:25` | `xplaya:install` - Instala una instancia nueva: esquema, datos base, primer administrador y .env.local |
| `MigrateCommand` | final class | `packages/xplaya-core/src/Command/MigrateCommand.php:24` | `xplaya:migrate` - Aplica las migraciones .sql pendientes de esta instancia (--status las lista sin ejecutar; --baseline marca como aplicadas las que la base ya tiene) |
| `ProcessChannelEventsCommand` | final class | `packages/xplaya-core/src/Command/ProcessChannelEventsCommand.php:22` | `xplaya:channel:process` - Procesa los eventos de los canales de Meta que están en cola (para el cron, una vez por minuto) |
| `PullConnectorsCommand` | final class | `packages/xplaya-core/src/Command/PullConnectorsCommand.php:23` | `xplaya:connector:pull` - Trae desde los sistemas externos los datos de las lecturas programadas que ya tocan (para el cron, una vez por minuto) |
| `PurgeChannelDataCommand` | final class | `packages/xplaya-core/src/Command/PurgeChannelDataCommand.php:17` | `xplaya:channel:purge` - Vacía eventos y conversaciones antiguas de los canales de Meta |
| `PurgeConnectorCallsCommand` | final class | `packages/xplaya-core/src/Command/PurgeConnectorCallsCommand.php:24` | `xplaya:connector:purge` - Vacía el contenido de las llamadas a sistemas externos ya terminadas hace más de N días (para el cron, una vez al día) |
| `PurgeFilesCommand` | final class | `packages/xplaya-core/src/Command/PurgeFilesCommand.php:25` | `xplaya:files:purge` - Borra del almacenamiento los archivos reemplazados o que nunca se asociaron a un registro |
| `RunScheduledRulesCommand` | final class | `packages/xplaya-core/src/Command/RunScheduledRulesCommand.php:24` | `xplaya:automation:run-scheduled` - Ejecuta las reglas automáticas programadas que ya les toca (para el cron, una vez por minuto) |
| `SchemaJobStatusCommand` | final class | `packages/xplaya-core/src/Command/SchemaJobStatusCommand.php:24` | `xplaya:schema:job-status` - Shows the status of a schema job |
| `SendNotificationEmailsCommand` | final class | `packages/xplaya-core/src/Command/SendNotificationEmailsCommand.php:25` | `xplaya:notification:send` - Envía los correos de los avisos pendientes y limpia los avisos leídos antiguos (para el cron, una vez por minuto) |
| `SetAdminCommand` | final class | `packages/xplaya-core/src/Command/SetAdminCommand.php:28` | `xplaya:user:set-admin` - Otorga o revoca el privilegio de administrador (User.isAdmin) a un usuario humano existente |
| `SetHumanPasswordCommand` | final class | `packages/xplaya-core/src/Command/SetHumanPasswordCommand.php:30` | `xplaya:user:set-password` - Sets the login password of an existing human user (user_type=regular) |

## DependencyInjection

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `Configuration` | final class | `packages/xplaya-core/src/DependencyInjection/Configuration.php:15` | Per-instance configuration of the engine (config/packages/xplaya_core.yaml in each client's app). |
| `XplayaCoreExtension` | final class | `packages/xplaya-core/src/DependencyInjection/XplayaCoreExtension.php:15` | Carga la configuración y `services.yaml` del motor y etiqueta como `xplaya.entity` toda subclase de `EntityDefinition`. _(inferido)_ |

## DependencyInjection/CompilerPass

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `ConnectionIsolationPass` | final class | `packages/xplaya-core/src/DependencyInjection/CompilerPass/ConnectionIsolationPass.php:35` | Makes "every read and write goes through DataAccess" a compile-time fact instead of a rule in a document. |

## Http

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `ActivityFeed` | final class | `packages/xplaya-core/src/Http/ActivityFeed.php:22` | El historial de un registro tal como lo muestra la columna de la derecha, compartido por el detalle y por la edición de una entidad que abre directo en edición. |
| `AutomationDiagram` | final class | `packages/xplaya-core/src/Http/AutomationDiagram.php:24` | The process a rule belongs to, as BPMN 2.0: every active rule that runs at the same moment as it (same entity, same kind of change), in execution order, and the rules of other records that its actions start. |
| `AutomationFieldPalette` | final class | `packages/xplaya-core/src/Http/AutomationFieldPalette.php:17` | The fields and relations of every entity, as the rule editor offers them to build actions from. |
| `ColumnLinks` | final class | `packages/xplaya-core/src/Http/ColumnLinks.php:15` | Which list columns carry a link. |
| `CurrencySymbols` | final class | `packages/xplaya-core/src/Http/CurrencySymbols.php:18` | El símbolo y el código de la moneda con que se muestra cada monto en modo vista. |
| `EntityFormField` | final class | `packages/xplaya-core/src/Http/EntityFormField.php:14` | One input to render on an entity's create/edit form. |
| `EntityFormFields` | final class | `packages/xplaya-core/src/Http/EntityFormFields.php:43` | Turns an entity's detailFields into the list of inputs the create/edit templates render. |
| `FormDependencyRules` | final class | `packages/xplaya-core/src/Http/FormDependencyRules.php:16` | Las dependencias de una entidad en la forma que el formulario necesita para mostrar y ocultar campos al vuelo. |
| `FormulaTargets` | final class | `packages/xplaya-core/src/Http/FormulaTargets.php:12` | Nombres de los campos que escribe el script de fórmula de una entidad (una línea "campo: expresión" por campo), para avisar en administración que un campo de solo lectura lo llena esa fórmula. |
| `HelpAccess` | final class | `packages/xplaya-core/src/Http/HelpAccess.php:19` | Who may manage the help: an administrator, or a role with the global `helpManage` permission. |
| `HelpPanel` | final class | `packages/xplaya-core/src/Http/HelpPanel.php:27` | What the help panel of a page needs, worked out on the server when the page is rendered: which entries this screen offers, the whole list of what the person may read (so the panel can open any of them without asking again), and where the... |
| `Labels` | final class | `packages/xplaya-core/src/Http/Labels.php:23` | Punto unico de resolucion de etiquetas para la capa Http: controladores/EntityFormFields y Twig\LabelExtension pasan por aca en vez de hablarle directo a LabelResolverInterface, para no repetir en cada llamador "que locale, que default" ... |
| `ListSort` | final class | `packages/xplaya-core/src/Http/ListSort.php:11` | El orden de un listado: el fijado en el layout (hasta tres columnas) y la columna que cada persona elige, recordada en su navegador. |
| `LocaleContext` | final class | `packages/xplaya-core/src/Http/LocaleContext.php:19` | El idioma activo para esta request: un valor de sesion, igual de simple que el toggle de tema claro/oscuro (backend/assets/app.js) pero del lado del servidor, porque las etiquetas se resuelven al renderizar Twig, no en el navegador. |
| `MenuBuilder` | final class | `packages/xplaya-core/src/Http/MenuBuilder.php:38` | Arma el arbol que _app_layout.html.twig termina pintando, a partir de MenuGatewayInterface::findTree(). |
| `NumberFields` | final class | `packages/xplaya-core/src/Http/NumberFields.php:20` | Cómo se muestran los campos Decimal en modo vista (listado, detalle y paneles de registros relacionados): con separador de miles y sin ceros de relleno. |
| `PrintMenu` | final class | `packages/xplaya-core/src/Http/PrintMenu.php:19` | The templates a person can print a record with, for the "Imprimir" button of the record screens (detail and edit). |
| `RecordLabel` | final class | `packages/xplaya-core/src/Http/RecordLabel.php:17` | The text that stands for a record wherever it is shown as the target of a relation (picker, selected value, detail). |
| `RecordLockAccess` | final class | `packages/xplaya-core/src/Http/RecordLockAccess.php:18` | Who may lock and unlock records by hand: an administrator, or a role with the global `lockRecord` permission. |
| `RelatedBlocks` | final class | `packages/xplaya-core/src/Http/RelatedBlocks.php:29` | Arma los bloques de relaciones de un registro (campos Uno a Uno y paneles de registros relacionados) que se muestran debajo del detalle y, cuando la entidad es editable por defecto, también debajo del formulario de edición. |
| `RelatedGridPayload` | final class | `packages/xplaya-core/src/Http/RelatedGridPayload.php:17` | Convierte lo que manda la grilla editable de registros hijos (texto de cada celda) en los valores que espera el guardado: mismas conversiones que el formulario del registro, solo para los campos que se pueden editar. |
| `RelatedPathCatalog` | final class | `packages/xplaya-core/src/Http/RelatedPathCatalog.php:22` | Lo que necesita el selector encadenado de los editores de layout para armar una ruta a un campo de un registro relacionado: por cada entidad alcanzable desde la que se está editando, sus campos y sus relaciones "pertenece a", con etiquetas. |
| `RelatedPathValues` | final class | `packages/xplaya-core/src/Http/RelatedPathValues.php:33` | Resuelve, para mostrar, las rutas "relacion.relacion.campo" de un listado, un detalle o un formulario compacto (ver Access\RelatedPath). |
| `ReportFormParser` | final class | `packages/xplaya-core/src/Http/ReportFormParser.php:27` | Turns what the report form posts into a ReportDefinition, and a saved definition back into what the form shows. |
| `ReportResultPresenter` | final class | `packages/xplaya-core/src/Http/ReportResultPresenter.php:22` | Makes the data of a report readable by a person: the groups of a chart and the cells of a list carry the text of a list value or of a related record instead of its stored code or id, and the columns of a list carry the label of their field. |
| `ReportStrips` | final class | `packages/xplaya-core/src/Http/ReportStrips.php:18` | The reports placed above the detail or the list of an entity, as what a template needs to draw each card: its name and the URL it asks its data from. |
| `UserAdminAssignment` | final class | `packages/xplaya-core/src/Http/UserAdminAssignment.php:18` | Grants or revokes the administrator flag (User.isAdmin) from the user form. |

## Http/Controller

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `ActivityAdminPageController` | final class | `packages/xplaya-core/src/Http/Controller/ActivityAdminPageController.php:39` | GET /admin/activity - el historial de TODOS los registros, de lo más nuevo a lo más antiguo, filtrable por entidad, persona y tipo de movimiento. |
| `AutomationDeleteController` | final class | `packages/xplaya-core/src/Http/Controller/AutomationDeleteController.php:22` | POST /admin/automations/{id}/delete - soft delete; the runs already logged keep the rule's name. |
| `AutomationDiagramPageController` | final class | `packages/xplaya-core/src/Http/Controller/AutomationDiagramPageController.php:23` | GET /admin/automations/{id}/diagram - the process an active rule belongs to, with the active rules that run together with it. |
| `AutomationFormPageController` | final class | `packages/xplaya-core/src/Http/Controller/AutomationFormPageController.php:34` | GET/POST /admin/automations/new and /admin/automations/{id}/edit - one screen for both. |
| `AutomationListPageController` | final class | `packages/xplaya-core/src/Http/Controller/AutomationListPageController.php:23` | GET /admin/automations - the automation rules, grouped by entity, with the switches to turn them on and off. |
| `AutomationMoveController` | final class | `packages/xplaya-core/src/Http/Controller/AutomationMoveController.php:26` | POST /admin/automations/{id}/move - changes the execution order of a rule from the rule list (view=list) or from the diagram view of a rule ("from"), and goes back there. |
| `AutomationReorderController` | final class | `packages/xplaya-core/src/Http/Controller/AutomationReorderController.php:24` | POST /admin/automations/reorder - saves the order the rules of one group of the list were dragged into (ids[]). |
| `AutomationRetryController` | final class | `packages/xplaya-core/src/Http/Controller/AutomationRetryController.php:22` | POST /admin/automations/runs/{id}/retry - resumes a failed eventual run from the step that failed. |
| `AutomationRunNowController` | final class | `packages/xplaya-core/src/Http/Controller/AutomationRunNowController.php:25` | POST /admin/automations/{id}/run-now - runs a scheduled rule right away, whatever its timetable says, and reports what it did. |
| `AutomationRunsPageController` | final class | `packages/xplaya-core/src/Http/Controller/AutomationRunsPageController.php:21` | GET /admin/automations/runs - what the rules have done, newest first, with the ones that failed one click away (?status=failed) and the retry button on each failed eventual run. |
| `AutomationToggleController` | final class | `packages/xplaya-core/src/Http/Controller/AutomationToggleController.php:27` | POST /admin/automations/{id}/toggle - switches a rule on or off. |
| `BrandingAssetController` | final class | `packages/xplaya-core/src/Http/Controller/BrandingAssetController.php:20` | GET /branding/{kind} - the logo or favicon in use. |
| `BrandingSaveController` | final class | `packages/xplaya-core/src/Http/Controller/BrandingSaveController.php:26` | POST /admin/settings/branding - uploads or restores one of the brand images. |
| `ChannelAgentPageController` | final class | `packages/xplaya-core/src/Http/Controller/ChannelAgentPageController.php:30` | GET/POST /admin/channels/agent - the agent that answers Messenger and Instagram, a trial that sends nothing, and the conversations. |
| `ChannelLeadsPageController` | final class | `packages/xplaya-core/src/Http/Controller/ChannelLeadsPageController.php:32` | GET/POST /admin/channels/leads - where the lead ad forms are saved, and a button to try it without depending on Meta. |
| `ChannelPageController` | final class | `packages/xplaya-core/src/Http/Controller/ChannelPageController.php:25` | GET/POST /admin/channels - settings of the Meta channels and the latest events. |
| `ChannelPrivacyPageController` | final class | `packages/xplaya-core/src/Http/Controller/ChannelPrivacyPageController.php:27` | GET/POST /admin/channels/privacy - anonymize or delete a person's data. |
| `ConnectorCallDiscardController` | final class | `packages/xplaya-core/src/Http/Controller/ConnectorCallDiscardController.php:21` | POST /admin/connectors/calls/{id}/discard - gives up a call that is still waiting. |
| `ConnectorCallRetryController` | final class | `packages/xplaya-core/src/Http/Controller/ConnectorCallRetryController.php:21` | POST /admin/connectors/calls/{id}/retry - puts a failed or dropped call back in the queue to be sent now. |
| `ConnectorCallsPageController` | final class | `packages/xplaya-core/src/Http/Controller/ConnectorCallsPageController.php:22` | GET /admin/connectors/calls - the queue of calls to external systems and how each one went. |
| `ConnectorDeleteController` | final class | `packages/xplaya-core/src/Http/Controller/ConnectorDeleteController.php:22` | POST /admin/connectors/{id}/delete - soft delete of a connector and its operations. |
| `ConnectorFormPageController` | final class | `packages/xplaya-core/src/Http/Controller/ConnectorFormPageController.php:33` | GET/POST /admin/connectors/new and /admin/connectors/{id}/edit - one screen for both. |
| `ConnectorListPageController` | final class | `packages/xplaya-core/src/Http/Controller/ConnectorListPageController.php:16` | GET /admin/connectors - the external systems xPlaya talks to. |
| `ConnectorOperationDeleteController` | final class | `packages/xplaya-core/src/Http/Controller/ConnectorOperationDeleteController.php:22` | POST /admin/connectors/operations/{id}/delete - soft delete of one operation of a connector. |
| `ConnectorOperationFormPageController` | final class | `packages/xplaya-core/src/Http/Controller/ConnectorOperationFormPageController.php:30` | GET/POST /admin/connectors/{connectorId}/operations/new and /admin/connectors/operations/{id}/edit - one screen for both. |
| `ConnectorOperationTestController` | final class | `packages/xplaya-core/src/Http/Controller/ConnectorOperationTestController.php:27` | POST /admin/connectors/operations/{id}/test - shows what the operation would send for the values typed (preview) or, for a GET only, sends it and shows the answer. |
| `ConnectorPullRunController` | final class | `packages/xplaya-core/src/Http/Controller/ConnectorPullRunController.php:21` | POST /admin/connectors/pulls/{id}/run - reads one scheduled read right now. |
| `ConnectorPullsPageController` | final class | `packages/xplaya-core/src/Http/Controller/ConnectorPullsPageController.php:21` | GET /admin/connectors/pulls - the scheduled reads from external systems: when each runs next and how its latest runs went. |
| `ConnectorTestController` | final class | `packages/xplaya-core/src/Http/Controller/ConnectorTestController.php:26` | POST /admin/connectors/{id}/test - calls the connector's test path with GET and says what came back. |
| `CreateEntityController` | final class | `packages/xplaya-core/src/Http/Controller/CreateEntityController.php:26` | POST /api/entities/{type}. |
| `DashboardController` | final class | `packages/xplaya-core/src/Http/Controller/DashboardController.php:33` | The home page behind login. |
| `DashboardDeleteController` | final class | `packages/xplaya-core/src/Http/Controller/DashboardDeleteController.php:22` | POST /admin/dashboards/{id}/delete - soft delete of the dashboard and its panels. |
| `DashboardFormPageController` | final class | `packages/xplaya-core/src/Http/Controller/DashboardFormPageController.php:35` | GET/POST /admin/dashboards/new and /admin/dashboards/{id}/edit - the name and the roles that see the tab. |
| `DashboardLayoutSaveController` | final class | `packages/xplaya-core/src/Http/Controller/DashboardLayoutSaveController.php:23` | POST /admin/dashboards/{id}/layout (JSON) - saves where each panel sits and how big it is: `{ "cells": [{ "id", "x", "y", "w", "h", "drillDown" }] }`. |
| `DashboardListPageController` | final class | `packages/xplaya-core/src/Http/Controller/DashboardListPageController.php:17` | GET /admin/dashboards - the dashboards in the order they appear on the home screen, with how many panels and which roles each has. |
| `DashboardPanelAddController` | final class | `packages/xplaya-core/src/Http/Controller/DashboardPanelAddController.php:28` | POST /admin/dashboards/{id}/panels - adds a panel at the end. |
| `DashboardPanelDeleteController` | final class | `packages/xplaya-core/src/Http/Controller/DashboardPanelDeleteController.php:22` | POST /admin/dashboards/panels/{panelId}/delete - removes a panel from its dashboard. |
| `DashboardPanelMoveController` | final class | `packages/xplaya-core/src/Http/Controller/DashboardPanelMoveController.php:22` | POST /admin/dashboards/panels/{panelId}/move - moves a panel one place up or down (`direction` = up \| down). |
| `DeleteEntityController` | final class | `packages/xplaya-core/src/Http/Controller/DeleteEntityController.php:19` | DELETE /api/entities/{type}/{id} - soft delete, per CLAUDE.md rule 9: never a real DELETE. |
| `EntityActionAnswerController` | final class | `packages/xplaya-core/src/Http/Controller/EntityActionAnswerController.php:33` | POST /entities/{type}/{id}/answer - un botón de acción del detalle. |
| `EntityAssignController` | final class | `packages/xplaya-core/src/Http/Controller/EntityAssignController.php:37` | POST /entities/{type}/{id}/assign - reassigns "Usuario asignado" from the fixed audit strip on the detail view (EntityDetailPageController), without going through the full edit form. |
| `EntityBoolToggleController` | final class | `packages/xplaya-core/src/Http/Controller/EntityBoolToggleController.php:31` | POST /entities/{type}/{id}/toggle - turns a yes/no icon field on or off from the list or the detail. |
| `EntityBulkDeletePageController` | final class | `packages/xplaya-core/src/Http/Controller/EntityBulkDeletePageController.php:47` | POST /entities/{type}/bulk-delete - version masiva de EntityDeletePageController::__invoke(), misma logica de a un registro repetida N veces: cada id pasa por DataAccess::delete() por separado, fila por fila, con la MISMA resolucion de p... |
| `EntityBulkLockPageController` | final class | `packages/xplaya-core/src/Http/Controller/EntityBulkLockPageController.php:32` | POST /entities/{type}/bulk-lock/{mode} - bulk action of the list: lock or unlock every selected record. |
| `EntityBulkRunFormulaPageController` | final class | `packages/xplaya-core/src/Http/Controller/EntityBulkRunFormulaPageController.php:58` | POST /entities/{type}/bulk-run-formula - segunda acción masiva de B031, a pedido de Cristian: "agrega... |
| `EntityCommentController` | final class | `packages/xplaya-core/src/Http/Controller/EntityCommentController.php:33` | POST /entities/{type}/{id}/comments - un comentario sobre un registro. |
| `EntityCommentDeleteController` | final class | `packages/xplaya-core/src/Http/Controller/EntityCommentDeleteController.php:27` | POST /entities/{type}/{id}/comments/{commentId}/delete - borra un comentario propio. |
| `EntityCreatePageController` | final class | `packages/xplaya-core/src/Http/Controller/EntityCreatePageController.php:74` | GET/POST /entities/{type}/new - the human-facing twin of CreateEntityController. |
| `EntityDeletePageController` | final class | `packages/xplaya-core/src/Http/Controller/EntityDeletePageController.php:37` | POST /entities/{type}/{id}/delete - the human-facing twin of DeleteEntityController. |
| `EntityDetailPageController` | final class | `packages/xplaya-core/src/Http/Controller/EntityDetailPageController.php:61` | GET /entities/{type}/{id} - the human-facing twin of FindEntityController. |
| `EntityEditPageController` | final class | `packages/xplaya-core/src/Http/Controller/EntityEditPageController.php:108` | GET/POST /entities/{type}/{id}/edit - the human-facing twin of UpdateEntityController. |
| `EntityExportController` | final class | `packages/xplaya-core/src/Http/Controller/EntityExportController.php:72` | GET /entities/{type}/export (B015 - permiso global `export`) - exporta a CSV el mismo conjunto de filas y columnas que EntityListPageController mostrarfa para esta busqueda ('q'), pero SIN el limite de pagina (MAX_LIMIT=200): se recorre ... |
| `EntityImportPageController` | final class | `packages/xplaya-core/src/Http/Controller/EntityImportPageController.php:36` | GET/POST /entities/{type}/import - loads records from a CSV file (global permission `import`). |
| `EntityImportTemplateController` | final class | `packages/xplaya-core/src/Http/Controller/EntityImportTemplateController.php:29` | GET /entities/{type}/import/template - an empty CSV whose first row is the header the importer expects: the labels of the fields the person may fill. |
| `EntityListPageController` | final class | `packages/xplaya-core/src/Http/Controller/EntityListPageController.php:56` | GET /entities/{type} - the human-facing twin of ListEntitiesController, rendered as an HTML table instead of JSON. |
| `EntityLockController` | final class | `packages/xplaya-core/src/Http/Controller/EntityLockController.php:35` | POST /entities/{type}/{id}/lock/{mode} - lets an administrator lock or unlock one record by hand, with the same effect as the automation actions: the record stops accepting edits and deletes until it is unlocked. |
| `EntityPickerSearchController` | final class | `packages/xplaya-core/src/Http/Controller/EntityPickerSearchController.php:66` | GET /entities/{type}/picker?q=... |
| `EntityPrintController` | final class | `packages/xplaya-core/src/Http/Controller/EntityPrintController.php:30` | GET /entities/{type}/{id}/print/{templateId} - the record as a PDF. |
| `EntityRelatedGridSaveController` | final class | `packages/xplaya-core/src/Http/Controller/EntityRelatedGridSaveController.php:32` | POST /entities/{type}/{id}/relations/{relationName}/grid - guarda de una vez lo que se editó en la grilla de registros hijos: filas cambiadas, filas nuevas y filas marcadas para borrar. |
| `EntityRelationAttachController` | final class | `packages/xplaya-core/src/Http/Controller/EntityRelationAttachController.php:50` | POST /entities/{type}/{id}/relations/{relationName}/attach - the "Seleccionar registros relacionados" button on a related-records table. |
| `EntityRelationDetachController` | final class | `packages/xplaya-core/src/Http/Controller/EntityRelationDetachController.php:41` | POST /entities/{type}/{id}/relations/{relationName}/detach - the "Quitar" button per row of a related-records table, the natural complement of EntityRelationAttachController - same two relation shapes, same dispatch. |
| `EntityTeamsController` | final class | `packages/xplaya-core/src/Http/Controller/EntityTeamsController.php:40` | POST /entities/{type}/{id}/teams - sets "Equipos" to exactly the submitted list from the fixed audit strip on the detail view (EntityDetailPageController). |
| `FileDownloadController` | final class | `packages/xplaya-core/src/Http/Controller/FileDownloadController.php:32` | GET /files/{id} - downloads a file, only for someone who can read the record it belongs to (and that field of it). |
| `FileUploadController` | final class | `packages/xplaya-core/src/Http/Controller/FileUploadController.php:26` | POST /files/upload - receives the file picked in a file field and answers with the id to put in the field. |
| `FindEntityController` | final class | `packages/xplaya-core/src/Http/Controller/FindEntityController.php:24` | GET /api/entities/{type}/{id}. |
| `HelpDeleteController` | final class | `packages/xplaya-core/src/Http/Controller/HelpDeleteController.php:24` | POST /admin/help/{id}/delete - soft delete; refused while another entry continues into this one. |
| `HelpExportController` | final class | `packages/xplaya-core/src/Http/Controller/HelpExportController.php:17` | GET /admin/help/{id}/export - one entry as a YAML file, in the same shape a seed file uses. |
| `HelpFormPageController` | final class | `packages/xplaya-core/src/Http/Controller/HelpFormPageController.php:29` | GET/POST /admin/help/new and /admin/help/{id}/edit - one screen for both. |
| `HelpListPageController` | final class | `packages/xplaya-core/src/Http/Controller/HelpListPageController.php:17` | GET /admin/help - the help entries with where each came from. |
| `HelpToggleController` | final class | `packages/xplaya-core/src/Http/Controller/HelpToggleController.php:23` | POST /admin/help/{id}/toggle - turns an entry on or off without touching its content or its edit count. |
| `ListEntitiesController` | final class | `packages/xplaya-core/src/Http/Controller/ListEntitiesController.php:30` | GET /api/entities/{type} - one controller, every registered entity. |
| `LocaleSwitchController` | final class | `packages/xplaya-core/src/Http/Controller/LocaleSwitchController.php:25` | Cambia el idioma activo de la sesion y vuelve a la pagina de origen - mismo espiritu que el toggle de tema claro/oscuro (backend/assets/app.js), pero del lado del servidor porque las etiquetas se resuelven al renderizar Twig, no en el na... |
| `LoginController` | final class | `packages/xplaya-core/src/Http/Controller/LoginController.php:26` | login_path and check_path are the SAME route on purpose, but the route itself must accept both GET and POST - restricting it to GET makes the router itself throw MethodNotAllowedHttpException on POST, before the `main` firewall's form_lo... |
| `MenuAdminCreateGroupController` | final class | `packages/xplaya-core/src/Http/Controller/MenuAdminCreateGroupController.php:29` | POST /admin/menu/groups (B010) - crea un grupo de nivel superior nuevo (kind='group'), visible, al final. |
| `MenuAdminCreateLinkController` | final class | `packages/xplaya-core/src/Http/Controller/MenuAdminCreateLinkController.php:28` | POST /admin/menu/links - crea un link personalizado de nivel superior nuevo (kind='link'), visible, al final: una URL cualquiera (interna, empezando con "/", o externa, "http(s)://...") que no corresponde a ninguna entidad ni ruta de Sym... |
| `MenuAdminDeleteController` | final class | `packages/xplaya-core/src/Http/Controller/MenuAdminDeleteController.php:28` | POST /admin/menu/{id}/delete (B010) - borrado lógico (regla 9) de un item de menú, sea grupo, entidad o ruta. |
| `MenuAdminEditItemController` | final class | `packages/xplaya-core/src/Http/Controller/MenuAdminEditItemController.php:33` | GET/POST /admin/menu/{id}/edit (B010) - lo único que un item de menú ya creado puede seguir cambiando sin afectar su identidad (mismo criterio que regla 11 aplica a un campo de entidad): etiqueta (label_default, el fallback que ya se usa... |
| `MenuAdminListController` | final class | `packages/xplaya-core/src/Http/Controller/MenuAdminListController.php:29` | GET /admin/menu - la pantalla de administracion del menu: mostrar/ocultar cada item y arrastrar para reordenar (dentro de su misma lista - nivel superior, o los hijos de un grupo puntual, nunca cruzando de una a otra). |
| `MenuAdminMoveController` | final class | `packages/xplaya-core/src/Http/Controller/MenuAdminMoveController.php:31` | POST /admin/menu/{id}/move (B010) - mueve un item 'entity'/ 'route' hacia un grupo puntual, o de vuelta al nivel superior (group_id vacío). |
| `MenuAdminReorderController` | final class | `packages/xplaya-core/src/Http/Controller/MenuAdminReorderController.php:31` | POST /admin/menu/reorder - lo que dispara el JS de admin/menu/list.html.twig al soltar un item arrastrado (assets/app.js, SortableJS). |
| `MenuAdminToggleVisibleController` | final class | `packages/xplaya-core/src/Http/Controller/MenuAdminToggleVisibleController.php:28` | POST /admin/menu/{id}/toggle-visible - el interruptor mostrar/ocultar de una fila puntual, mismo patron POST+CSRF+redirect que SchemaToggleCustomizableController. |
| `MetaWebhookController` | final class | `packages/xplaya-core/src/Http/Controller/MetaWebhookController.php:20` | The public address Meta calls. |
| `NotificationReadController` | final class | `packages/xplaya-core/src/Http/Controller/NotificationReadController.php:27` | POST /notifications/read - marks the person's own notices as read: one (`id`), or every unread one (`all=1`). |
| `NotificationsPageController` | final class | `packages/xplaya-core/src/Http/Controller/NotificationsPageController.php:19` | GET /notifications - the signed-in person's own notices, unread first by default. |
| `PanelDataController` | final class | `packages/xplaya-core/src/Http/Controller/PanelDataController.php:30` | GET /panels/{id}/data - what one panel shows the person who asks, as JSON. |
| `PermissionFieldExceptionsPageController` | final class | `packages/xplaya-core/src/Http/Controller/PermissionFieldExceptionsPageController.php:38` | GET/POST /admin/permissions/roles/{role}/entities/{entity}/fields (B002) - las excepciones de campo: por defecto un campo se hereda del permiso de su entidad, y esta pantalla es donde se declara la excepción puntual (el ejemplo del proto... |
| `PermissionGlobalSaveController` | final class | `packages/xplaya-core/src/Http/Controller/PermissionGlobalSaveController.php:34` | POST /admin/permissions/roles/{role}/global (B002) - guarda los 8 permisos globales del rol de una sola vez. |
| `PermissionMatrixSaveController` | final class | `packages/xplaya-core/src/Http/Controller/PermissionMatrixSaveController.php:29` | POST /admin/permissions/roles/{role}/matrix (B002) - guarda de una sola vez la matriz entidad x acción del rol (PermissionRolePageController la muestra). |
| `PermissionOverviewPageController` | final class | `packages/xplaya-core/src/Http/Controller/PermissionOverviewPageController.php:24` | GET /admin/permissions (B002) - el picker de roles: la puerta de entrada a la administración completa de permisos que quedaba pendiente (matriz entidad x acción x alcance, excepciones de campo, permisos globales). |
| `PermissionRolePageController` | final class | `packages/xplaya-core/src/Http/Controller/PermissionRolePageController.php:35` | GET /admin/permissions/roles/{role} (B002) - la pantalla principal de un rol: la matriz entidad x acción x alcance y los 8 permisos globales, cada una su propio <form> y su propio controlador de guardado (PermissionMatrixSaveController/ ... |
| `PrintTemplateDeleteController` | final class | `packages/xplaya-core/src/Http/Controller/PrintTemplateDeleteController.php:22` | POST /admin/print-templates/{id}/delete - soft delete. |
| `PrintTemplateFormPageController` | final class | `packages/xplaya-core/src/Http/Controller/PrintTemplateFormPageController.php:38` | GET/POST /admin/print-templates/new and /admin/print-templates/{id}/edit - one screen for both. |
| `PrintTemplateListPageController` | final class | `packages/xplaya-core/src/Http/Controller/PrintTemplateListPageController.php:16` | GET /admin/print-templates - the print templates, grouped by entity. |
| `PrintTemplatePreviewController` | final class | `packages/xplaya-core/src/Http/Controller/PrintTemplatePreviewController.php:30` | GET /admin/print-templates/{id}/preview - the template printed over a real record, for the administrator who is writing it: the record of `?record=` or, without it, the first one the administrator can read. |
| `PwaController` | final class | `packages/xplaya-core/src/Http/Controller/PwaController.php:24` | Makes the app installable on a phone: the web manifest and a minimal service worker. |
| `ReportCellDataController` | final class | `packages/xplaya-core/src/Http/Controller/ReportCellDataController.php:30` | GET /entities/{type}/{id}/report-cells/{reportId}/data - what a report drawn inside a record shows, as JSON. |
| `ReportDeleteController` | final class | `packages/xplaya-core/src/Http/Controller/ReportDeleteController.php:22` | POST /admin/reports/{id}/delete - soft delete. |
| `ReportFormPageController` | final class | `packages/xplaya-core/src/Http/Controller/ReportFormPageController.php:40` | GET/POST /admin/reports/new and /admin/reports/{id}/edit - one screen for both. |
| `ReportListPageController` | final class | `packages/xplaya-core/src/Http/Controller/ReportListPageController.php:16` | GET /admin/reports - the reports, by entity. |
| `ReportPlacementAddController` | final class | `packages/xplaya-core/src/Http/Controller/ReportPlacementAddController.php:22` | POST /admin/reports/{id}/placements - shows the report above the detail or the list of an entity. |
| `ReportPlacementDataController` | final class | `packages/xplaya-core/src/Http/Controller/ReportPlacementDataController.php:32` | GET /report-placements/{id}/data - what a report placed above or beside a detail, or above a list, shows the person who asks, as JSON. |
| `ReportPlacementDeleteController` | final class | `packages/xplaya-core/src/Http/Controller/ReportPlacementDeleteController.php:22` | POST /admin/reports/placements/{placementId}/delete - stops showing a report in that place. |
| `ReportPreviewController` | final class | `packages/xplaya-core/src/Http/Controller/ReportPreviewController.php:34` | POST /admin/reports/preview - what the report form describes, run for the administrator with their own permissions and shown in a new tab, without saving anything. |
| `SchemaAddFieldPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaAddFieldPageController.php:39` | GET/POST /admin/schema/entities/{entity}/fields/new - el equivalente web de xplaya:schema:add-field, sobre el mismo SchemaSynchronizer::addField() que el comando de consola. |
| `SchemaAddRelationPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaAddRelationPageController.php:48` | GET/POST /admin/schema/entities/{entity}/relations/new - la administración de relaciones pedida, modelada en el estilo de EspoCRM's Entity Manager (https://docs.espocrm.com/administration/entity-manager/#relationships). |
| `SchemaContractFieldTypePageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaContractFieldTypePageController.php:35` | POST /admin/schema/entities/{entity}/type-change-jobs/{job}/contract (B008) - el equivalente web de `xplaya:schema:contract-field-type`: deprecia el campo viejo de un cambio de tipo ya "applied" (SchemaSynchronizer::contractFieldTypeChan... |
| `SchemaCreateEntityPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaCreateEntityPageController.php:33` | GET/POST /admin/schema/entities/new - el equivalente web de xplaya:schema:create-entity, llamando al MISMO SchemaSynchronizer::createEntity() que el comando de consola, sin duplicar ninguna validación: si el nombre ya existe, o si el CRE... |
| `SchemaDeleteEntityController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaDeleteEntityController.php:38` | POST /admin/schema/entities/{entity}/delete - borrado lógico de una entidad creada por el Entity Manager (SchemaSynchronizer::deleteEntity(), CLAUDE.md regla 9). |
| `SchemaDeleteFieldController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaDeleteFieldController.php:29` | POST /admin/schema/entities/{entity}/fields/{field}/delete - borrado lógico de un campo (SchemaSynchronizer::deleteField(), regla 9). |
| `SchemaDeleteRelationController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaDeleteRelationController.php:39` | POST /admin/schema/entities/{entity}/relations/{relation}/delete - borrado lógico de una relación (SchemaSynchronizer::deleteRelation(), regla 9). |
| `SchemaEditFieldPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEditFieldPageController.php:49` | GET/POST /admin/schema/entities/{entity}/fields/{field}/edit - lo único que un administrador puede seguir cambiando de un campo ya creado (regla 11: nombre lógico y tipo, congelados para siempre): valor por defecto (DDL), dato personal, ... |
| `SchemaEnableCustomizationController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEnableCustomizationController.php:31` | POST /admin/schema/entities/{entity}/customization/enable - el botón "Habilitar personalización" para una entidad de código (EntityRegistry: Account, Contact, Task, User, Team, Role) que todavía no tiene fila en xplaya_entity_definition. |
| `SchemaEntityDependenciesPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityDependenciesPageController.php:49` | GET/POST /admin/schema/entities/{entity}/dependencies - reglas "este campo solo se muestra / es obligatorio cuando aquel campo tiene tal valor". |
| `SchemaEntityDetailPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityDetailPageController.php:50` | GET /admin/schema/entities/{entity} - todos los campos de una entidad, incluidos los que el CRUD de registros nunca muestra: System (id, timestamps), Internal (User.passwordHash, User.isAdmin) y Deprecated (cambio de tipo - fuera de alca... |
| `SchemaEntityFormulaPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityFormulaPageController.php:42` | GET/POST /admin/schema/entities/{entity}/formula - la pantalla "Fórmulas" del detalle de entidad, sobre SchemaSynchronizer::setEntityFormula(). |
| `SchemaEntityLayoutDetailPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityLayoutDetailPageController.php:40` | GET /admin/schema/entities/{entity}/layout/detail - la pantalla "Detalle" del hub "Layout" (SchemaEntityLayoutHubPageController): arrastrar campos para organizarlos en filas y columnas (grid de 12 unidades, separadores como celda de anch... |
| `SchemaEntityLayoutDetailSaveController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityLayoutDetailSaveController.php:31` | POST /admin/schema/entities/{entity}/layout/detail - lo que dispara el botón "Guardar" de entity_layout_detail.html.twig al leer el estado de GridStack (grid.save()). |
| `SchemaEntityLayoutListPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityLayoutListPageController.php:59` | GET/POST /admin/schema/entities/{entity}/layout/list - la pantalla "Lista" del hub "Layout" (SchemaEntityLayoutHubPageController, B040): qué campos muestra la vista LISTA de esta entidad, y en qué orden - independiente de la pantalla "De... |
| `SchemaEntityLayoutRelationsPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityLayoutRelationsPageController.php:61` | GET/POST /admin/schema/entities/{entity}/layout/relations (B048, pedido de Cristian: "En el panel inferior de una entidad padre, los botones como #create-child-modal, #attach-modal u otro en el futuro son opcionales según contexto del pr... |
| `SchemaEntityLayoutSearchPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityLayoutSearchPageController.php:30` | GET/POST /admin/schema/entities/{entity}/layout/search - qué campos recorre el cuadro de búsqueda del listado de esta entidad. |
| `SchemaEntityLayoutSmallDetailPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityLayoutSmallDetailPageController.php:39` | GET /admin/schema/entities/{entity}/layout/small-detail (B041, pedido de Cristian: "Agrega otra configuración para layout/smallDetail. |
| `SchemaEntityLayoutSmallDetailSaveController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityLayoutSmallDetailSaveController.php:25` | POST /admin/schema/entities/{entity}/layout/small-detail - copia deliberada de SchemaEntityLayoutDetailSaveController, apuntando a SchemaSynchronizer::setSmallDetailLayout() en vez de setDetailLayout(). |
| `SchemaEntityLayoutSmallListPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityLayoutSmallListPageController.php:59` | GET/POST /admin/schema/entities/{entity}/layout/small-list (B041, pedido de Cristian: "Agrega otra configuración para layout/smallList. |
| `SchemaEntityOptionsPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntityOptionsPageController.php:34` | GET/POST /admin/schema/entities/{entity}/options - every yes/no option of an entity in one screen: who a record can belong to (assigned user, teams), whether fields can be added, whether the list goes straight to editing and whether the ... |
| `SchemaEntitySelectionRelationsPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntitySelectionRelationsPageController.php:29` | GET/POST /admin/schema/entities/{entity}/layout/selection-relations - for each relation of this entity where a record of another entity is chosen, which selection rule applies: the default rule of the target entity (inherit), none, or a ... |
| `SchemaEntitySelectionRulesPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaEntitySelectionRulesPageController.php:36` | GET/POST /admin/schema/entities/{entity}/layout/selection-rules - the rules that say which records of this entity may be chosen when linking them from another record (for example, only products active for sale). |
| `SchemaFieldEnumValueDeleteController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaFieldEnumValueDeleteController.php:28` | POST /admin/schema/entities/{entity}/fields/{field}/enum-values/{valueId}/delete - borrado lógico (regla 9, SchemaSynchronizer::deleteEnumValue()). |
| `SchemaFieldEnumValuesPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaFieldEnumValuesPageController.php:37` | GET/POST /admin/schema/entities/{entity}/fields/{field}/enum-values - catálogo de valores de un campo "Lista" (B007, SchemaSynchronizer::addEnumValue()/enumValuesForField()). |
| `SchemaFieldTypeChangePageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaFieldTypeChangePageController.php:54` | GET/POST /admin/schema/entities/{entity}/fields/{field}/change-type (B008) - el equivalente web de `xplaya:schema:change-field-type`: arranca el expand-and-contract sobre SchemaSynchronizer::changeFieldType(), el mismo motor que ya usa l... |
| `SchemaOverviewPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaOverviewPageController.php:36` | GET /admin/schema/entities - el Entity Manager real, a diferencia del CRUD de registros: lista TODAS las entidades que EntityMetaProviderInterface::all() conoce hoy (escritas a mano via EntityRegistry, y creadas por un administrador via ... |
| `SchemaToggleCustomizableController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaToggleCustomizableController.php:30` | POST /admin/schema/entities/{entity}/customization/toggle - enciende o apaga is_customizable sobre una entidad YA administrada (creada de una con createEntity(), o abierta con enableCustomization()). |
| `SchemaToggleEditableByDefaultController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaToggleEditableByDefaultController.php:30` | POST /admin/schema/entities/{entity}/editable-by-default/toggle - enciende o apaga edit_by_default sobre una entidad YA administrada del Entity Manager (SchemaSynchronizer::setEditableByDefault()). |
| `SchemaTypeChangeJobPageController` | final class | `packages/xplaya-core/src/Http/Controller/SchemaTypeChangeJobPageController.php:31` | GET /admin/schema/entities/{entity}/type-change-jobs/{job} (B008) - el equivalente web de `xplaya:schema:job-status`: muestra en qué quedó el backfill de un cambio de tipo (SchemaJob, la misma fila que llena BackfillFieldBatchHandler) y,... |
| `SetupIaGenerateController` | final class | `packages/xplaya-core/src/Http/Controller/SetupIaGenerateController.php:26` | POST /admin/setup-ia/generate - paso 1: la IA propone un plan a partir de la instrucción. |
| `SetupIaPageController` | final class | `packages/xplaya-core/src/Http/Controller/SetupIaPageController.php:27` | GET /admin/setup-ia - la pantalla "Setup IA" (B051): instrucción, plan, aceptar/modificar y ejecutar. |
| `SetupIaResetController` | final class | `packages/xplaya-core/src/Http/Controller/SetupIaResetController.php:17` | POST /admin/setup-ia/reset - descarta el plan de la sesión ("Nuevo plan"). |
| `SetupIaResumeController` | final class | `packages/xplaya-core/src/Http/Controller/SetupIaResumeController.php:24` | POST /admin/setup-ia/resume - después de un fallo, el usuario corrige el plan y reanuda. |
| `SetupIaStartController` | final class | `packages/xplaya-core/src/Http/Controller/SetupIaStartController.php:25` | POST /admin/setup-ia/start - acepta un plan: lo vuelve a revisar con las mismas reglas que "Validar" y, si no tiene errores, lo deja en la sesión como un plan sin ejecutar. |
| `SetupIaStepController` | final class | `packages/xplaya-core/src/Http/Controller/SetupIaStepController.php:25` | POST /admin/setup-ia/step - ejecuta UNA operación del plan de la sesión (la siguiente pendiente, o reintenta la fallida) y devuelve el avance. |
| `SetupIaValidateController` | final class | `packages/xplaya-core/src/Http/Controller/SetupIaValidateController.php:22` | POST /admin/setup-ia/validate - revisa el texto de un plan contra el esquema real sin guardar ni ejecutar nada. |
| `SystemSettingsPageController` | final class | `packages/xplaya-core/src/Http/Controller/SystemSettingsPageController.php:64` | GET/POST /admin/settings - "Configuración general" (B036): hoy solo la moneda base, el primer valor GLOBAL del sistema. |
| `UpdateEntityController` | final class | `packages/xplaya-core/src/Http/Controller/UpdateEntityController.php:26` | PATCH /api/entities/{type}/{id}. |
| `UpsertEntityByExternalIdController` | final class | `packages/xplaya-core/src/Http/Controller/UpsertEntityByExternalIdController.php:33` | PUT /api/entities/{type}/external/{field}/{value} - creates the record, or updates it if one already has this value in the identifier field, so another system can push the same item again and again without duplicating it. |

## Http/EventListener

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `ApiExceptionListener` | final class | `packages/xplaya-core/src/Http/EventListener/ApiExceptionListener.php:45` | Translates the engine's own exceptions into HTTP codes, in one place instead of a try/catch repeated in five controllers. |
| `ProcessChannelEventsListener` | final class | `packages/xplaya-core/src/Http/EventListener/ProcessChannelEventsListener.php:18` | Once Meta has its answer, processes right away what the webhook queued instead of waiting for the next cron pass. |
| `SecurityHeadersListener` | final class | `packages/xplaya-core/src/Http/EventListener/SecurityHeadersListener.php:18` | Adds the browser-hardening headers to every response of the main request: a content security policy, protection against being framed by another site, and no content-type guessing. |
| `SendQueuedCallsListener` | final class | `packages/xplaya-core/src/Http/EventListener/SendQueuedCallsListener.php:22` | Once the response of a request has gone out, sends right away the calls to external systems that the request queued, instead of leaving them for the next cron pass. |
| `SystemTimeZoneListener` | final class | `packages/xplaya-core/src/Http/EventListener/SystemTimeZoneListener.php:21` | Aplica la zona horaria configurada en "/admin/settings" al inicio de cada petición y de cada comando de consola. |
| `WebExceptionListener` | final class | `packages/xplaya-core/src/Http/EventListener/WebExceptionListener.php:21` | The web twin of ApiExceptionListener: a screen opened by address without the permission it needs answers 403 (or 404), never a server error. |

## Http/Install

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `InstallTexts` | final class | `packages/xplaya-core/src/Http/Install/InstallTexts.php:11` | The installer's own texts: before installing there is no database to read labels from. |
| `WebInstaller` | final class | `packages/xplaya-core/src/Http/Install/WebInstaller.php:23` | The installation wizard. |

## Http/Menu

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `DataAccessEntityVisibility` | final class | `packages/xplaya-core/src/Http/Menu/DataAccessEntityVisibility.php:17` | Una entidad aparece en el menú solo si existe y la persona tiene algún acceso de lectura sobre ella. |
| `EntityVisibilityInterface` | interface | `packages/xplaya-core/src/Http/Menu/EntityVisibilityInterface.php:12` | Qué entidades puede ver en el menú la persona que tiene la sesión abierta. |
| `MenuNode` | final class | `packages/xplaya-core/src/Http/Menu/MenuNode.php:14` | Un nodo ya resuelto del menu: etiqueta ya traducida, href ya armado, estado activo ya calculado - _app_layout.html.twig solo itera y pinta, no decide nada (mismo reparto de responsabilidades que Http\Labels/EntityFormFields: la logica vi... |

## Http/SetupIa

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `SetupIaPayload` | final class | `packages/xplaya-core/src/Http/SetupIa/SetupIaPayload.php:19` | Lee el cuerpo JSON de las solicitudes de la pantalla Setup IA y verifica su token CSRF (viaja dentro del JSON, igual que en SchemaEntityLayoutDetailSaveController). |
| `SetupIaPresenter` | final class | `packages/xplaya-core/src/Http/SetupIa/SetupIaPresenter.php:11` | Arma los arreglos que la pantalla Setup IA recibe como JSON. |
| `SetupIaRunStore` | final class | `packages/xplaya-core/src/Http/SetupIa/SetupIaRunStore.php:15` | El avance del plan en ejecución vive en la sesión del administrador: sin tabla nueva y sin historial (decisión del contrato del Setup IA). |

## Http/Twig

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `BoolIconExtension` | final class | `packages/xplaya-core/src/Http/Twig/BoolIconExtension.php:19` | `bool_icon(entity, field)` - the icon of a yes/no field, or null for a checkbox. |
| `BrandingExtension` | final class | `packages/xplaya-core/src/Http/Twig/BrandingExtension.php:13` | `brand_url('logo' \| 'logo-oscuro' \| 'favicon')` - address of the image in use, with its version. |
| `FileExtension` | final class | `packages/xplaya-core/src/Http/Twig/FileExtension.php:13` | `file_info(id)` - name and size of an uploaded file, for showing it next to its field. |
| `HelpExtension` | final class | `packages/xplaya-core/src/Http/Twig/HelpExtension.php:20` | Exposes Http\HelpPanel to _app_layout.html.twig: a single `help_panel()` with the data of the panel for the page being rendered, or null when the screen has no help. |
| `LabelExtension` | final class | `packages/xplaya-core/src/Http/Twig/LabelExtension.php:24` | Expone Http\Labels a las plantillas: `{{ label('Account') }}`, `{{ label('Account.plural', 'Cuentas') }}`, `{{ label('Account.' ~ field) }}`. |
| `MenuExtension` | final class | `packages/xplaya-core/src/Http/Twig/MenuExtension.php:17` | Expone Http\MenuBuilder a _app_layout.html.twig: un solo `main_menu()` que devuelve el arbol ya resuelto (Http\Menu\MenuNode[]), mismo criterio que Twig\LabelExtension - la plantilla no decide nada, solo itera lo que esto le da. |
| `NotificationExtension` | final class | `packages/xplaya-core/src/Http/Twig/NotificationExtension.php:21` | `unread_notifications()` for the bell in _app_layout.html.twig: how many notices the signed-in person has not read. |
| `OwnRecordExtension` | final class | `packages/xplaya-core/src/Http/Twig/OwnRecordExtension.php:18` | `can_view_own_user()` for _app_layout.html.twig: the "My user" link is only offered to someone who may open their own record. |

## Infrastructure

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `IdGenerator` | final class | `packages/xplaya-core/src/Infrastructure/IdGenerator.php:26` | Generates application-side record ids, matching EspoCRM's own id shape: a short random string, generated in PHP before the INSERT, never an AUTO_INCREMENT column. |
| `SchemaJobStateMachine` | final class | `packages/xplaya-core/src/Infrastructure/SchemaJobStateMachine.php:26` | The real Symfony\Component\Workflow state machine behind a schema job's status. |
| `SymfonyLockAdapter` | final class | `packages/xplaya-core/src/Infrastructure/SymfonyLockAdapter.php:24` | Real Symfony Lock (CLAUDE.md regla 13 - this is the only class that imports Symfony\Component\Lock). |

## Infrastructure/Ai

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `AnthropicCompletion` | final class | `packages/xplaya-core/src/Infrastructure/Ai/AnthropicCompletion.php:26` | Messages API de Anthropic con el cliente HTTP de Symfony. |
| `ChannelAgentCompletion` | final class | `packages/xplaya-core/src/Infrastructure/Ai/ChannelAgentCompletion.php:18` | The channel agent's call: same provider and key as the rest of the system, with its own model and effort. |
| `ConfiguredAiCompletion` | final class | `packages/xplaya-core/src/Infrastructure/Ai/ConfiguredAiCompletion.php:24` | Elige el proveedor de IA según la variable de entorno AI_PROVIDER: |
| `OpenRouterCompletion` | final class | `packages/xplaya-core/src/Infrastructure/Ai/OpenRouterCompletion.php:23` | OpenRouter (openrouter.ai): una sola API compatible con la de OpenAI que da acceso a modelos de muchos proveedores. |

## Infrastructure/Crypto

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `OpenSslSecretCipher` | final class | `packages/xplaya-core/src/Infrastructure/Crypto/OpenSslSecretCipher.php:14` | AES-256-GCM with a key derived from the instance secret (APP_SECRET). |

## Infrastructure/Formula

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `ComputedFieldFunctions` | final class | `packages/xplaya-core/src/Infrastructure/Formula/ComputedFieldFunctions.php:28` | The fixed, code-reviewed function catalogue computed fields can call - this IS the security boundary FormulaEvaluatorInterface's docblock describes, not a list checked at runtime against a text file. |
| `SymfonyFormulaEvaluator` | final class | `packages/xplaya-core/src/Infrastructure/Formula/SymfonyFormulaEvaluator.php:75` | Real implementation of FormulaEvaluatorInterface, wrapping Symfony's ExpressionLanguage. |

## Infrastructure/Help

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `SymfonyHelpYamlCodec` | final class | `packages/xplaya-core/src/Infrastructure/Help/SymfonyHelpYamlCodec.php:16` | symfony/yaml, parsed without any of the flags that build objects: a tag like !php/object is refused instead of instantiating anything. |

## Infrastructure/Http

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `SymfonyHttpCaller` | final class | `packages/xplaya-core/src/Infrastructure/Http/SymfonyHttpCaller.php:23` | Sends a call with Symfony's HTTP client, wrapped so the destination cannot be the internal network unless the connector was declared private by a platform administrator. |

## Infrastructure/Install

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `EnvFileWriter` | final class | `packages/xplaya-core/src/Infrastructure/Install/EnvFileWriter.php:15` | Writes .env.local, keeping any other line it already had. |
| `KernelPostInstall` | final class | `packages/xplaya-core/src/Infrastructure/Install/KernelPostInstall.php:17` | Boots the application again, now configured for production, and runs what needs it. |
| `PdoInstallDatabase` | final class | `packages/xplaya-core/src/Infrastructure/Install/PdoInstallDatabase.php:19` | Opens its own connection with the credentials typed in the installer: at that moment the application has no database configured yet. |

## Infrastructure/Mail

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `SymfonyMailSender` | final class | `packages/xplaya-core/src/Infrastructure/Mail/SymfonyMailSender.php:17` | Sends plain e-mails through Symfony Mailer. |

## Infrastructure/Messenger

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `BackfillFieldBatchHandler` | final class | `packages/xplaya-core/src/Infrastructure/Messenger/BackfillFieldBatchHandler.php:29` | Processes one batch of a field type-change backfill and, if rows remain, dispatches the next one itself - this is the self-requeuing loop, not a single job holding a connection open for as long as the table takes. |
| `BackfillFieldBatchMessage` | final class | `packages/xplaya-core/src/Infrastructure/Messenger/BackfillFieldBatchMessage.php:14` | One batch of a field type-change backfill. |
| `MessengerSchemaJobDispatcher` | final class | `packages/xplaya-core/src/Infrastructure/Messenger/MessengerSchemaJobDispatcher.php:17` | The real Symfony Messenger dispatch behind SchemaJobDispatcherInterface. |

## Infrastructure/Pdf

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `DompdfRenderer` | final class | `packages/xplaya-core/src/Infrastructure/Pdf/DompdfRenderer.php:18` | Dompdf with the doors closed: no PHP inside the HTML and no remote resources (an <img src="http://..."> in a template would be a way to make the server fetch any address). |

## Infrastructure/Persistence

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `DataPrivacyLogGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/DataPrivacyLogGateway.php:21` | Plain PDO, like PdoPermissionGateway and ServiceCredentialGateway: one small fixed-shape statement, no query builder needed. |
| `DatabaseUrlEnvProcessor` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/DatabaseUrlEnvProcessor.php:19` | Procesador de variables de entorno "xplaya_dsn": acepta una URL de base de datos cuya contraseña (o usuario) trae caracteres que una URL no admite sin escapar (# ? / @ [ ] { } ~ % …) y devuelve la misma URL con el usuario y la contraseña... |
| `DbalEntityGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/DbalEntityGateway.php:25` | Doctrine DBAL as a parameterized query builder - never the ORM, never lazy-loaded associations. |
| `DefaultRolePermissionGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/DefaultRolePermissionGateway.php:17` | Plain PDO over xplaya_role and xplaya_role_permission, same reasoning as RelationGateway/EntityFormulaGateway/SchemaGateway: fixed, simply-keyed queries over the schema/permission catalog, no need for Doctrine DBAL. |
| `EntityFormulaGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/EntityFormulaGateway.php:16` | Plain PDO over xplaya_entity_formula, same reasoning as SchemaGateway/PdoPermissionGateway: fixed, simply-keyed queries over the schema catalog's own tables, no need for Doctrine DBAL. |
| `HumanUserGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/HumanUserGateway.php:19` | Plain PDO, like ServiceCredentialGateway and for the same reason: small, fixed-shape queries. |
| `PdoActivityGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoActivityGateway.php:16` | Lectura del historial de actividad, con PDO liso: una sola consulta de forma fija. |
| `PdoAutomationRuleGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoAutomationRuleGateway.php:17` | Plain PDO over xplaya_automation_rule: a small fixed-shape table with no row ACL, read by the automation engine and written only through AutomationAdministrator. |
| `PdoAutomationRunGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoAutomationRunGateway.php:17` | Plain PDO over xplaya_automation_run. |
| `PdoChannelGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoChannelGateway.php:16` | Plain PDO over xplaya_channel_setting (one row) and xplaya_channel_event (the queue). |
| `PdoConnectorGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoConnectorGateway.php:18` | Plain PDO over xplaya_connector and xplaya_connector_operation: small fixed-shape tables with no row ACL, written only through ConnectorAdministrator. |
| `PdoConversationGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoConversationGateway.php:15` | Plain PDO over xplaya_channel_conversation and xplaya_channel_message. |
| `PdoDashboardGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoDashboardGateway.php:18` | Plain PDO over xplaya_dashboard, xplaya_dashboard_role and xplaya_dashboard_panel: small fixed-shape tables with no row ACL, written only through DashboardAdministrator. |
| `PdoExecutedSetupPlanGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoExecutedSetupPlanGateway.php:15` | PDO directo sobre xplaya_setup_plan_run, mismo criterio que PdoSystemSettingGateway: tabla chica, de forma fija, sin ACL de fila. |
| `PdoFactory` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoFactory.php:19` | The single point where the DBAL connection is unwrapped into a native PDO handle, so the permission gateway keeps its plain-PDO implementation while the app still has one connection, one pool and one place that configures it. |
| `PdoFieldDependencyGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoFieldDependencyGateway.php:17` | PDO plano sobre xplaya_field_dependency, mismo molde que PdoLayoutGateway. |
| `PdoFieldEnumValueGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoFieldEnumValueGateway.php:16` | Plain PDO sobre xplaya_field_enum_value, misma razón que PdoLayoutGateway/EntityFormulaGateway: tabla chica, de forma fija, sin necesidad de Doctrine DBAL. |
| `PdoFieldSequenceGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoFieldSequenceGateway.php:20` | The autonumber counters in plain PDO, over the same connection as every other write (see PdoFactory), so a number taken inside a save's transaction is undone with it. |
| `PdoFileGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoFileGateway.php:12` | Plain PDO over the file table: small, fixed shape, no entity metadata involved. |
| `PdoHelpGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoHelpGateway.php:19` | Plain PDO over xplaya_help and xplaya_help_context: small fixed-shape tables with no row ACL, written only through HelpAdministrator and the seed importer. |
| `PdoLabelGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoLabelGateway.php:32` | Plain PDO implementation, same rationale as PdoPermissionGateway: a small, fixed-shape table with no need for Doctrine DBAL. |
| `PdoLayoutGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoLayoutGateway.php:16` | Plain PDO sobre xplaya_entity_layout, misma razón que EntityFormulaGateway: tabla chica, de forma fija, sin necesidad de Doctrine DBAL. |
| `PdoListLayoutGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoListLayoutGateway.php:22` | Plain PDO sobre xplaya_entity_list_layout, misma razon que PdoLayoutGateway: tabla chica, de forma fija, sin necesidad de Doctrine DBAL. |
| `PdoMenuGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoMenuGateway.php:23` | Plain PDO sobre xplaya_menu_item, mismo patron que PdoLabelGateway: tabla chica, de forma fija, sin necesidad de Doctrine DBAL. |
| `PdoMigrationGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoMigrationGateway.php:16` | Plain PDO over the migration control table, and the execution of the statements of a migration file (DDL and one-off backfills that no entity metadata describes, so they cannot go through DataAccess). |
| `PdoNotificationGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoNotificationGateway.php:19` | Plain PDO over the notice table. |
| `PdoOutboundCallGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoOutboundCallGateway.php:18` | Plain PDO over xplaya_outbound_call. |
| `PdoPermissionGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoPermissionGateway.php:17` | Plain PDO implementation - the permission engine's own tables are read with fixed, simply-keyed queries, so there is no need to bring in Doctrine DBAL here even before it is installed. |
| `PdoPrintTemplateGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoPrintTemplateGateway.php:13` | Plain PDO over xplaya_print_template: a small fixed-shape table with no row ACL, written only through PrintTemplateAdministrator. |
| `PdoPullGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoPullGateway.php:17` | Plain PDO over the two tables of the scheduled reads. |
| `PdoRecordLockGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoRecordLockGateway.php:16` | Reads and writes the lock state of records with plain PDO. |
| `PdoRelationButtonLayoutGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoRelationButtonLayoutGateway.php:16` | Plain PDO sobre xplaya_relation_button_layout (B048), misma razón que PdoSmallListLayoutGateway: tabla chica, de forma fija, sin necesidad de Doctrine DBAL. |
| `PdoReportGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoReportGateway.php:14` | Plain PDO over xplaya_report: a small fixed-shape table with no row ACL, written only through ReportAdministrator. |
| `PdoReportPlacementGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoReportPlacementGateway.php:13` | Plain PDO over xplaya_report_placement: a small fixed-shape table with no row ACL. |
| `PdoSearchLayoutGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoSearchLayoutGateway.php:15` | PDO plano sobre xplaya_entity_search_layout, mismo criterio que PdoListLayoutGateway: tabla chica y de forma fija. |
| `PdoSelectionRuleGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoSelectionRuleGateway.php:13` | PDO sobre `xplaya_selection_rule`, las reglas de selección. _(inferido)_ |
| `PdoSmallDetailLayoutGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoSmallDetailLayoutGateway.php:16` | Plain PDO sobre xplaya_entity_small_detail_layout (B041), misma razón que PdoLayoutGateway: tabla chica, de forma fija, sin necesidad de Doctrine DBAL. |
| `PdoSmallListLayoutGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoSmallListLayoutGateway.php:20` | Plain PDO sobre xplaya_entity_small_list_layout (B041), misma razon que PdoListLayoutGateway: tabla chica, de forma fija, sin necesidad de Doctrine DBAL. |
| `PdoSystemSettingGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/PdoSystemSettingGateway.php:19` | Plain PDO sobre xplaya_system_setting, misma razon que PdoLayoutGateway/PdoLabelGateway: tabla chica, de forma fija, sin necesidad de Doctrine DBAL. |
| `RelationGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/RelationGateway.php:16` | Plain PDO over xplaya_relation_definition, same reasoning as EntityFormulaGateway/SchemaGateway: fixed, simply-keyed queries over the schema catalog's own tables, no need for Doctrine DBAL. |
| `RolePermissionAdminGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/RolePermissionAdminGateway.php:23` | Plain PDO over xplaya_role (read-only here) and the three permission catalog tables (B002) - same reasoning as RelationGateway/EntityFormulaGateway/SchemaGateway/DefaultRolePermissionGateway: fixed, simply-keyed queries over catalog tabl... |
| `SchemaGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/SchemaGateway.php:29` | Plain PDO, same reasoning as PdoPermissionGateway: the schema catalog's own tables are read and written with fixed, simply-keyed queries, so there is no need for Doctrine DBAL here. |
| `ServiceCredentialGateway` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/ServiceCredentialGateway.php:18` | Plain PDO, like PdoPermissionGateway and for the same reason: every query here is small and fixed-shape, a query builder buys nothing. |
| `SessionTimeZone` | final class | `packages/xplaya-core/src/Infrastructure/Persistence/SessionTimeZone.php:17` | La sesión de MariaDB se fija con el desfase actual de la zona (+HH:MM) en vez de su nombre: los nombres exigen que el servidor tenga cargadas sus tablas de zonas, y no siempre las tiene. |

## Infrastructure/Print

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `PrintSandboxPolicy` | final class | `packages/xplaya-core/src/Infrastructure/Print/PrintSandboxPolicy.php:18` | Twig's own policy forbids reading ANY property of an object, and a printed record is an object whose "properties" are the fields of an entity. |
| `TwigPrintTemplateRenderer` | final class | `packages/xplaya-core/src/Infrastructure/Print/TwigPrintTemplateRenderer.php:36` | Print templates in a Twig sandbox: a closed list of tags (for, if, set) and filters, no functions at all, no way to include another template, HTML escaping always on and no `raw` filter - a value somebody typed into a record can never be... |

## Infrastructure/Schedule

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `CronScheduleCalculator` | final class | `packages/xplaya-core/src/Infrastructure/Schedule/CronScheduleCalculator.php:11` | dragonmantank/cron-expression behind the schedule contract. |

## Infrastructure/Storage

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `ConfiguredFileStorage` | final class | `packages/xplaya-core/src/Infrastructure/Storage/ConfiguredFileStorage.php:22` | Flysystem over the server's disk or an S3 bucket (or anything that speaks S3: MinIO, Cloudflare R2, Spaces), according to what the settings screen says. |

## Schema

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `CompositeEntityMetaProvider` | final class | `packages/xplaya-core/src/Schema/CompositeEntityMetaProvider.php:51` | Combines the two origins that resolved the bootstrapping cycle with: EntityRegistry (code - User, Team, Role, Account, Contact, Task, and always the system entities) and DbEntityMetaProvider (entity_definition rows - business entities cr... |
| `DbEntityMetaProvider` | final class | `packages/xplaya-core/src/Schema/DbEntityMetaProvider.php:38` | The Phase 2 half of EntityMetaProviderInterface promised in EntityRegistry's own docblock: this one builds EntityMeta from `entity_definition` / `field_definition` rows instead of hand-written PHP classes. |
| ★ `EntityDefinition` | abstract class | `packages/xplaya-core/src/Schema/EntityDefinition.php:34` | A SOURCE of entity metadata - Phase 1's source, to be precise: one hand-written PHP class per fixed entity, holding what EspoCRM spreads across entityDefs, clientDefs, scopes, recordDefs and a layouts file per view. |
| `EntityRegistry` | final class | `packages/xplaya-core/src/Schema/EntityRegistry.php:23` | Phase 1's implementation of the metadata registry: it collects whatever EntityDefinition services are registered - core's six fixed entities plus whatever a client bundle contributes by tagging its own - and hands the engine their Entity... |

## Schema/Definition

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `AccountDefinition` | final class | `packages/xplaya-core/src/Schema/Definition/AccountDefinition.php:15` | Definición en código de Account. No está registrada como servicio: hoy Account vive en la base; la usa `AccessLayerTest` como fixture. _(inferido)_ |
| `ContactDefinition` | final class | `packages/xplaya-core/src/Schema/Definition/ContactDefinition.php:15` | Definición en código de Contact. No está registrada como servicio: hoy Contact vive en la base; la usa `AccessLayerTest` como fixture. _(inferido)_ |
| `LabelDefinition` | final class | `packages/xplaya-core/src/Schema/Definition/LabelDefinition.php:29` | Etiquetas administrables desde el CRUD generico, igual que Role: una entidad definida en codigo, sin relaciones, expuesta por las mismas pantallas List/Detail/New/Edit que cualquier entidad de negocio - sin escribir una pantalla propia. |
| `RecordActivityDefinition` | final class | `packages/xplaya-core/src/Schema/Definition/RecordActivityDefinition.php:25` | The activity history of every record, exposed as an entity so a report (and through it a dashboard panel) can count and group it like any other data: movements per person, per entity, per kind or per day. |
| `RoleDefinition` | final class | `packages/xplaya-core/src/Schema/Definition/RoleDefinition.php:15` | Definición en código de la entidad Role (campos, relaciones, layout). Registrada como servicio. _(inferido)_ |
| `TaskDefinition` | final class | `packages/xplaya-core/src/Schema/Definition/TaskDefinition.php:15` | Definición en código de la entidad Task (campos, relaciones, layout). Registrada como servicio. _(inferido)_ |
| `TeamDefinition` | final class | `packages/xplaya-core/src/Schema/Definition/TeamDefinition.php:15` | Definición en código de la entidad Team (campos, relaciones, layout). Registrada como servicio. _(inferido)_ |
| `UserDefinition` | final class | `packages/xplaya-core/src/Schema/Definition/UserDefinition.php:24` | User does not support own/team scope in Phase 1 (a regular user cannot be assigned to a business team via entity_team semantics, and "own" would mean "a user's own user record", which is not a scope this phase models) - only 'no'/'all' a... |

## Security

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `GlobalPermissionVoter` | final class | `packages/xplaya-core/src/Security/GlobalPermissionVoter.php:21` | Lets a controller or template ask for a global permission through Symfony's own contract: #[IsGranted('xplaya.printTemplateManage')], is_granted(...). |
| `RecordReference` | final class | `packages/xplaya-core/src/Security/RecordReference.php:15` | What you hand to isGranted()/denyAccessUnlessGranted() when asking about one specific record: its entity type plus the raw row already fetched. |
| `SystemActorProvider` | final class | `packages/xplaya-core/src/Security/SystemActorProvider.php:25` | The "Sistema" actor: user 'user-system' with role 'role-system', both seeded by database/schema.sql. |
| ★ `UserContextFactory` | final class | `packages/xplaya-core/src/Security/UserContextFactory.php:20` | Turns Symfony's authenticated token into the engine's UserContext. |
| `XplayaUserInterface` | interface | `packages/xplaya-core/src/Security/XplayaUserInterface.php:16` | What the engine needs from whatever the app calls "the logged-in user". |
| `XplayaVoter` | final class | `packages/xplaya-core/src/Security/XplayaVoter.php:26` | Exposes the permission engine through Symfony's own security contract, so that #[IsGranted], denyAccessUnlessGranted() and is_granted() in Twig all answer from OUR role matrix. |

## Security/Human

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `HumanUserProvider` | final class | `packages/xplaya-core/src/Security/Human/HumanUserProvider.php:23` | Resolves the `main` firewall's form login into an XplayaUser. |
| `XplayaUser` | final class | `packages/xplaya-core/src/Security/Human/XplayaUser.php:28` | The human counterpart to ServiceCredentialUser - the second real implementer of XplayaUserInterface. |

## Security/ServiceCredential

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `ApiTokenCodec` | final class | `packages/xplaya-core/src/Security/ServiceCredential/ApiTokenCodec.php:22` | Generates and verifies service-credential tokens as selector + verifier. |
| `ApiTokenHandler` | final class | `packages/xplaya-core/src/Security/ServiceCredential/ApiTokenHandler.php:25` | Resolves the bearer token on the `api` firewall into a UserBadge wrapping ServiceCredentialUser. |
| `GeneratedApiToken` | final class | `packages/xplaya-core/src/Security/ServiceCredential/GeneratedApiToken.php:14` | The one moment a service credential's secret exists in plaintext: right after generation, to be shown to whoever is provisioning it (a console command today). |
| `ServiceCredentialUser` | final class | `packages/xplaya-core/src/Security/ServiceCredential/ServiceCredentialUser.php:25` | The first real implementer of XplayaUserInterface (until now only the interface and its factory existed). |

## backend/src

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `Kernel` | final class | `backend/src/Kernel.php:10` | Kernel de la aplicación (`MicroKernelTrait`). _(inferido)_ |

## backend/src/Custom

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `CustomBundle` | final class | `backend/src/Custom/CustomBundle.php:19` | Everything specific to this client/vertical: extra entities, extra services, and decorators that change core behaviour without editing core. |

## backend/src/Custom/DependencyInjection

| Símbolo | Tipo | Archivo:línea | Descripción |
|---|---|---|---|
| `CustomExtension` | final class | `backend/src/Custom/DependencyInjection/CustomExtension.php:12` | Carga el `services.yaml` del bundle Custom (alias `xplaya_custom`). _(inferido)_ |

## Interfaz → implementación

Qué clases implementan cada interfaz. El cableado (alias) está en `packages/xplaya-core/src/Resources/config/services.yaml`.

| Interfaz | Implementaciones |
|---|---|
| `ActivityGatewayInterface` | `PdoActivityGateway` |
| `ActivityRecorderInterface` | `ActivityLog` |
| `AgentCompletionInterface` | `ChannelAgentCompletion` |
| `AiCompletionInterface` | `AnthropicCompletion`, `ConfiguredAiCompletion`, `OpenRouterCompletion` |
| `AiConfigurationInterface` | `SystemSettingsAdministrator` |
| `AiProviderInfoInterface` | `AnthropicCompletion`, `ConfiguredAiCompletion`, `OpenRouterCompletion` |
| `AutomationEngineInterface` | `AutomationEngine` |
| `AutomationRuleGatewayInterface` | `PdoAutomationRuleGateway` |
| `AutomationRunGatewayInterface` | `PdoAutomationRunGateway` |
| `ChannelEventHandlerInterface` | `LeadgenHandler`, `MessageHandler` |
| `ChannelGatewayInterface` | `PdoChannelGateway` |
| `ConnectorGatewayInterface` | `PdoConnectorGateway` |
| `ConversationGatewayInterface` | `PdoConversationGateway` |
| `DashboardGatewayInterface` | `PdoDashboardGateway` |
| ★ `DataAccessInterface` | `DataAccess` |
| ★ `DataPrivacyInterface` | `DataPrivacy` |
| `DataPrivacyLogGatewayInterface` | `DataPrivacyLogGateway` |
| `DefaultRolePermissionGatewayInterface` | `DefaultRolePermissionGateway` |
| `EntityDefinitionGatewayInterface` | `SchemaGateway` |
| `EntityFormulaGatewayInterface` | `EntityFormulaGateway` |
| `EntityGatewayInterface` | `DbalEntityGateway` |
| ★ `EntityMetaProviderInterface` | `CompositeEntityMetaProvider`, `DbEntityMetaProvider`, `EntityRegistry` |
| `EntityVisibilityInterface` | `DataAccessEntityVisibility` |
| `ExecutedSetupPlanGatewayInterface` | `PdoExecutedSetupPlanGateway` |
| `ExpressionEvaluatorInterface` | `SymfonyFormulaEvaluator` |
| `FieldDependencyGatewayInterface` | `PdoFieldDependencyGateway` |
| `FieldEnumValueGatewayInterface` | `PdoFieldEnumValueGateway` |
| `FieldSecurityInterface` | `FieldSecurity` |
| ★ `FieldSequenceGatewayInterface` | `PdoFieldSequenceGateway` |
| `FileGatewayInterface` | `PdoFileGateway` |
| `FileStorageInterface` | `ConfiguredFileStorage` |
| `FormulaEvaluatorInterface` | `SymfonyFormulaEvaluator` |
| `HelpGatewayInterface` | `PdoHelpGateway` |
| `HelpYamlCodecInterface` | `SymfonyHelpYamlCodec` |
| `HttpCallerInterface` | `SymfonyHttpCaller` |
| `HumanUserGatewayInterface` | `HumanUserGateway` |
| `IdGeneratorInterface` | `IdGenerator` |
| `InstallConfigWriterInterface` | `EnvFileWriter` |
| `InstallDatabaseInterface` | `PdoInstallDatabase` |
| `LabelAdminGatewayInterface` | `PdoLabelGateway` |
| `LabelGatewayInterface` | `PdoLabelGateway` |
| ★ `LabelResolverInterface` | `LabelResolver` |
| `LayoutGatewayInterface` | `PdoLayoutGateway` |
| `ListLayoutGatewayInterface` | `PdoListLayoutGateway` |
| ★ `MailSenderInterface` | `SymfonyMailSender` |
| `MenuGatewayInterface` | `PdoMenuGateway` |
| `MigrationGatewayInterface` | `PdoMigrationGateway` |
| ★ `NotificationGatewayInterface` | `PdoNotificationGateway` |
| `NumericAdjusterInterface` | `DataAccess` |
| `OutboundCallGatewayInterface` | `PdoOutboundCallGateway` |
| ★ `PanelKind` | `ReportPanelKind` |
| `PdfRendererInterface` | `DompdfRenderer` |
| `PermissionGatewayInterface` | `PdoPermissionGateway` |
| `PhysicalTableCatalogInterface` | `SchemaGateway` |
| `PlanGeneratorInterface` | `AiPlanGenerator` |
| `PostInstallInterface` | `KernelPostInstall` |
| `PrintTemplateGatewayInterface` | `PdoPrintTemplateGateway` |
| `PrintTemplateRendererInterface` | `TwigPrintTemplateRenderer` |
| `PullGatewayInterface` | `PdoPullGateway` |
| `RecordLockGatewayInterface` | `PdoRecordLockGateway` |
| `RelationButtonLayoutGatewayInterface` | `PdoRelationButtonLayoutGateway` |
| `RelationGatewayInterface` | `RelationGateway` |
| `ReportGatewayInterface` | `PdoReportGateway` |
| `ReportPlacementGatewayInterface` | `PdoReportPlacementGateway` |
| `RolePermissionAdminGatewayInterface` | `RolePermissionAdminGateway` |
| `ScheduleCalculatorInterface` | `CronScheduleCalculator` |
| `SchemaGatewayInterface` | `SchemaGateway` |
| `SchemaJobDispatcherInterface` | `MessengerSchemaJobDispatcher` |
| `SchemaLockInterface` | `SymfonyLockAdapter` |
| `SchemaSnapshotSource` | `SchemaSnapshotBuilder` |
| `ScopeResolverInterface` | `ScopeResolver` |
| `SearchLayoutGatewayInterface` | `PdoSearchLayoutGateway` |
| `SecretCipherInterface` | `OpenSslSecretCipher` |
| `SelectionRuleGatewayInterface` | `PdoSelectionRuleGateway` |
| `ServiceCredentialGatewayInterface` | `ServiceCredentialGateway` |
| `SessionTimeZoneInterface` | `SessionTimeZone` |
| `SmallDetailLayoutGatewayInterface` | `PdoSmallDetailLayoutGateway` |
| `SmallListLayoutGatewayInterface` | `PdoSmallListLayoutGateway` |
| `StorageConfigurationInterface` | `SystemSettingsAdministrator` |
| `SystemActorProviderInterface` | `SystemActorProvider` |
| `SystemSettingGatewayInterface` | `PdoSystemSettingGateway` |
| `TimeZoneProviderInterface` | `SystemSettingsAdministrator` |
| `TransactionRunnerInterface` | `DbalEntityGateway` |
| `XplayaUserInterface` | `XplayaUser`, `ServiceCredentialUser` |

## Eventos

El núcleo **no define eventos de dominio** (nada que un proyecto extensor pueda escuchar al crear, editar o borrar). Para reaccionar a una operación se usa una regla automática o se decora `DataAccessInterface` (ver `docs/EXTENDING.md`).
