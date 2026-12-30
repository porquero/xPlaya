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

14. **Ningún comentario, docblock, mensaje de excepción ni texto de interfaz cita
    `docs/NN`.** La interfaz y el código están pensados para usuarios finales — la
    trazabilidad de diseño (qué ronda agregó qué, contra qué decisión anterior se
    comparó) vive únicamente en `docs/*.md`, `CLAUDE.md` y `ESTADO.md`. Un
    comentario puede seguir explicando el *por qué* de una decisión puntual, solo
    que sin nombrar el archivo de docs de donde salió. Ver docs/36.

15. **Todo cambio que exija modificar el esquema físico** (`ALTER TABLE`,
    `CREATE TABLE`, o un `UPDATE`/backfill de una sola vez sobre datos ya
    cargados) **se guarda como un `.sql` propio en `database/migraciones/`,
    nunca solo como texto dentro de la prosa de un `docs/NN`.** Mismo
    número y mismo nombre que su `docs/NN` cuando lo tiene (`docs/53-formula-unica-al-crear-y-guardar.md`
    → `database/migraciones/53-formula-unica-al-crear-y-guardar.sql`); si el
    cambio no tiene doc propio, el nombre sale del ID `B0XX`. `database/schema.sql`
    sigue siendo la foto completa para una instalación NUEVA (se actualiza
    en el mismo cambio, con la forma ya final); `database/migraciones/` es
    la secuencia para traer una base YA EXISTENTE al día, un archivo por
    cambio, sin tener que releer un `docs/NN` entero para extraer el SQL a
    mano. Motivo: Cristian prueba compatibilidad en un servidor externo y
    necesita el SQL exacto en un lugar fijo, no repartido en prosa. Un
    `.sql` de este tipo casi nunca es idempotente (un `ALTER TABLE` que
    cambia o borra una columna falla si se corre dos veces) — decilo en un
    comentario arriba del archivo en vez de intentar que lo sea.

    **Una migración ya confirmada en git no se edita**: cada cambio va en un
    archivo nuevo. `xplaya:migrate` no vuelve a correr un archivo aplicado y, si
    su contenido cambió, se detiene sin aplicar las pendientes. Nunca se usa
    `REPLACE` (pisa lo que editó un administrador y revive lo borrado): una fila
    nueva va con `INSERT IGNORE`, y un texto ya sembrado se corrige con un
    `UPDATE` que solo actúe si sigue igual (`... AND label = 'Texto anterior'`).

16. **El sistema es bilingüe (es_ES / en_US): todo texto visible que se agregue
    o cambie lleva su etiqueta en español E inglés en `xplaya_label`.** En una
    plantilla Twig nunca va un texto suelto: se escribe
    `{{ label('Ui.clave', 'Texto en español') }}` (el español es el respaldo si no
    hay fila). Las claves de interfaz usan el prefijo `Ui.` y un nombre corto en
    camelCase; las de entidades y campos siguen la convención de `Http\Labels`
    (`Entidad`, `Entidad.plural`, `Entidad.campo`). Lo mismo vale para mensajes de
    error, avisos y textos de JavaScript. Cada cambio agrega, en el mismo commit,
    las filas `en_US` a `database/seed_base.sql` (instalación nueva) y a un `.sql`
    de `database/migraciones/` (base existente), con `INSERT IGNORE` para no pisar
    lo que un administrador ya haya editado; el id de la fila va derivado de la
    clave y cabe en `VARCHAR(24)`. Una entidad o campo nuevo (`createEntity()`/
    `addField()`) ya siembra su etiqueta en español: sumar su inglés también.

17. **La explicación de una pantalla vive en la ayuda contextual, no en la
    vista.** No se agregan párrafos ni textos de apoyo en las plantillas: al
    crear o modificar una pantalla, en el mismo cambio se crea o actualiza su
    ayuda en `packages/xplaya-core/src/Resources/help/administracion.yaml` (subiendo la `version` de cada
    entrada tocada) y se importa con `xplaya:help:import`. En la vista quedan
    etiquetas, errores, avisos del estado actual, confirmaciones y mensajes de
    "sin datos". Una pantalla de administración nueva se suma además a
    `Access/Help/AdminHelpContexts.php`. Los textos que ya existen se mueven
    cuando se toque su pantalla.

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
| El SQL exacto de un cambio de esquema (`ALTER TABLE`/`CREATE TABLE`/backfill) que un cambio de código requiere en una base ya existente (regla 15) | `database/migraciones/<mismo número y nombre que su docs/NN>.sql` |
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
| Relaciones administradas entre entidades (docs/20) | `packages/xplaya-core/src/Admin/SchemaSynchronizer.php::createRelation()`, servidas por `Schema/CompositeEntityMetaProvider.php` |
| Picker/panel de registros relacionados (docs/21) | `packages/xplaya-core/src/Http/Controller/Entity{PickerSearch,RelationAttach,RelationDetach}Controller.php`, `Access/DataAccess.php::searchLabel()`/`relateViaForeignKey()` |
| Permisos por defecto al crear una entidad (docs/22) | `packages/xplaya-core/src/Admin/SchemaSynchronizer.php::createEntity()`, `Access/Contract/DefaultRolePermissionGatewayInterface.php` |
| Campos por defecto al crear una entidad (docs/23) | `packages/xplaya-core/src/Admin/SchemaSynchronizer.php::createEntity()` (llama a `provisionField()` para `name`/`detail`) |
| Diagrama en "Nueva relación" (docs/24) | `packages/xplaya-core/src/Resources/views/admin/schema/relation_new.html.twig`, `backend/assets/app.js` |
| Picker de "Seleccionar registros relacionados" excluye lo ya relacionado (docs/25) | `Access/DataAccess.php::searchLabel()`/`excludingAlreadyRelated()`, `Http/Controller/EntityPickerSearchController.php`, `entity/detail.html.twig`, `backend/assets/app.js` |
| Confirmar/Cancelar en el picker single, "Solo disponibles" en el multi (docs/26) | `Access/DataAccess.php::searchLabel()`/`onlyUnassignedTo()`, `entity/_form_fields.html.twig`, `entity/detail.html.twig`, `backend/assets/app.js` |
| Etiquetas administrables e idioma real (docs/27) | `Schema/Definition/LabelDefinition.php`, `Access/LabelResolver.php`, `Infrastructure/Persistence/PdoLabelGateway.php`, `Http/Labels.php`, `Http/LocaleContext.php`, `Http/Twig/LabelExtension.php` |
| Menú de navegación administrable (docs/28) | `Access/Contract/MenuGatewayInterface.php`, `Infrastructure/Persistence/PdoMenuGateway.php`, `Http/MenuBuilder.php`, `Http/Menu/MenuNode.php`, `Http/Twig/MenuExtension.php`, `Http/Controller/MenuAdmin*Controller.php` |
| Toolbar de página: sesión / búsqueda / acciones de entidad en filas separadas (docs/29) | `Resources/views/_app_layout.html.twig` (bloques `toolbar_search`, `page_actions`), `Resources/views/entity/list.html.twig` |
| Editar/borrar entidad, campo o relación ya creados (docs/30) | `Admin/SchemaSynchronizer.php` (`deleteEntity`/`deleteField`/`deleteRelation`/`editField`), `Access/Contract/SchemaGatewayInterface.php`, `Access/Contract/RelationGatewayInterface.php`, `Http/Controller/SchemaDelete*`/`SchemaEditFieldPageController.php`, `Resources/views/admin/schema/{entity_detail,field_edit}.html.twig` |
| UI para cambio de tipo de campo (docs/31, B008) | `Admin/SchemaSynchronizer.php` (`allowedTypeTransitions`), `Http/Controller/SchemaFieldTypeChangePageController.php`/`SchemaTypeChangeJobPageController.php`/`SchemaContractFieldTypePageController.php`, `Resources/views/admin/schema/{field_type_change,type_change_job}.html.twig` |
| Administración de permisos: matriz, excepciones de campo, permisos globales (docs/32, B002) | `Admin/PermissionAdministrator.php`, `Access/Contract/RolePermissionAdminGatewayInterface.php`, `Infrastructure/Persistence/RolePermissionAdminGateway.php`, `Http/Controller/Permission*Controller.php`, `Resources/views/admin/permissions/*.html.twig` |
| Campos de solo lectura y diff de cambios reales en formularios (docs/33) | `Access/DataAccess.php` (`editableFieldNames`/`creatableFieldNames`), `Http/EntityFormField.php`/`EntityFormFields.php`, `Http/Controller/EntityEditPageController.php::onlyActualChanges()`, `Resources/views/entity/{_form_fields,edit}.html.twig` |
| Crear/borrar grupos de menú, mover items entre grupos, editar ícono/etiqueta/requires_admin (docs/34, B010) | `Admin/MenuAdministrator.php`, `Access/Contract/MenuGatewayInterface.php` (`createGroup`/`updateItem`/`delete`/`moveToGroup`), `Http/Controller/MenuAdmin{CreateGroup,EditItem,Delete,Move}Controller.php`, `Resources/views/admin/menu/{list,item_edit}.html.twig` |
| Link personalizado en el menú, URL interna o externa; grupo se despliega si el link interno está activo (docs/35, B020) | `Admin/MenuAdministrator.php::createLink()`, `Access/Contract/MenuGatewayInterface.php::createLink()`, `Http/Controller/MenuAdminCreateLinkController.php`, `Http/MenuBuilder.php::hrefFor()`/`isActive()`/`isActiveLink()` |
| Etiquetas administrables en las pantallas de administración de esquema, B009 (docs/37) | `Resources/views/admin/schema/*.html.twig` (todas), `backend/assets/app.js` |
| Layouts administrables de detalle/formulario, grid de 12 unidades, B019 (docs/38, docs/39) | `Access/Meta/DetailLayout{,Row,Cell}.php`, `Access/Contract/LayoutGatewayInterface.php`, `Infrastructure/Persistence/PdoLayoutGateway.php`, `Admin/SchemaSynchronizer.php::setDetailLayout()`, `Http/Controller/SchemaEntityLayoutHubPageController.php`, `Http/Controller/SchemaEntityLayoutDetail{Page,Save}Controller.php`, `Resources/views/{entity/detail,entity/_form_fields,admin/schema/entity_layout_hub,admin/schema/entity_layout_detail}.html.twig` |
| Franja fija de auditoría en el detalle (usuario asignado, creado/modificado por y cuándo, equipos) — editable con permiso, docs/40 | `Http/Controller/EntityDetailPageController.php::auditInfo()`/`userField()`/`teams()`, `EntityAssignController.php`, `EntityTeamsController.php`, `Resources/views/entity/detail.html.twig`, `backend/assets/app.js` |
| Contraseña y equipos de usuario desde la UI, B001 parcial (docs/41) | `Access/Contract/HumanUserGatewayInterface.php::replaceUserTeams()`, `Infrastructure/Persistence/HumanUserGateway.php`, `Http/Controller/Entity{Create,Edit}PageController.php::applyUserExtras()`, `Resources/views/entity/_user_extra_fields.html.twig` |
| Formato de campo (Teléfono/Correo/Web, selector único de Tipo) y autocompletado de nombre lógico/columna (docs/42) | `Access/Meta/FieldFormat.php`, `Admin/SchemaSynchronizer.php::addField()`, `Access/RowMapper.php::toColumns()`/`assertFormat()`, `Access/Exception/InvalidFieldFormatException.php`, `Http/EntityFormFields.php::build()`, `Http/Controller/SchemaAddFieldPageController.php::UI_TYPES`, `Http/Controller/EntityDetailPageController.php`, `Resources/views/{admin/schema/field_new,entity/detail,entity/_form_fields}.html.twig` |
| B035: campo "Link" (renombra "Web") con plantillas seleccionables (`mailto:`/`tel:`/`https://`/WhatsApp) y patrón de validación (regex) para campos String/Text, arquitectura pensada para sumar formatos futuros (ej. hipotético Link:video) sin tocar el resto del motor (docs/68) | `Access/Meta/{FieldFormat,LinkTemplate}.php`, `Access/Meta/FieldDefinition.php` (`$linkTemplate`/`$validationPattern`, al final del constructor), `Access/Exception/{InvalidFieldFormatException,InvalidFieldPatternException}.php`, `Access/RowMapper.php::assertFormat()`/`assertPattern()`, `Admin/SchemaSynchronizer.php::addField()`, `Access/Contract/{SchemaGatewayInterface,EntityDefinitionGatewayInterface}.php`, `Infrastructure/Persistence/SchemaGateway.php`, `Schema/DbEntityMetaProvider.php`, `Http/EntityFormFields.php`, `Http/Controller/{EntityDetailPageController,SchemaAddFieldPageController}.php`, `Resources/views/{entity/detail,admin/schema/field_new}.html.twig` |
| B044: texto de ayuda ("?") opcional para CUALQUIER campo — icono clickeable al lado de la etiqueta en el formulario de alta/edición de un registro, editable en cualquier momento después de creado el campo, a diferencia de "Plantilla"/"Patrón de validación" (docs/69) | `Access/Meta/FieldDefinition.php` (`$helpText`, al final del constructor), `Access/Contract/{SchemaGatewayInterface,EntityDefinitionGatewayInterface}.php`, `Infrastructure/Persistence/SchemaGateway.php`, `Admin/SchemaSynchronizer.php::addField()`/`editField()`/`addCurrencyField()`, `Schema/DbEntityMetaProvider.php`, `Http/{EntityFormField,EntityFormFields}.php`, `Http/Controller/{SchemaAddFieldPageController,SchemaEditFieldPageController}.php`, `Resources/views/{admin/schema/field_new,admin/schema/field_edit,entity/_form_fields}.html.twig`, `backend/assets/app.js` |
| B045: campos "Fecha"/"Hora" con columna SQL real (`DATE`/`TIME`), precisión "Fecha completa"/"Solo mes y año" para Fecha (mismo patrón que `FieldFormat` porque comparte columna), y formato de visualización GLOBAL (fecha y hora) configurable en `/admin/settings`, aplicado a listado/detalle de TODOS los campos Fecha/Hora/FechaHora de toda entidad, incluidos los ya existentes (docs/70) | `Access/Meta/{FieldType,DatePrecision,DateDisplayFormat,TimeDisplayFormat}.php`, `Access/Meta/FieldDefinition.php` (`$datePrecision`, al final del constructor), `Access/DataPrivacy.php::anonymizedValueFor()`, `Access/Contract/{SchemaGatewayInterface,EntityDefinitionGatewayInterface,SystemSettingGatewayInterface}.php`, `Infrastructure/Persistence/{SchemaGateway,PdoSystemSettingGateway}.php`, `Admin/{SchemaSynchronizer,SystemSettingsAdministrator}.php`, `Schema/DbEntityMetaProvider.php`, `Http/{EntityFormField,EntityFormFields}.php`, `Http/Controller/{SchemaAddFieldPageController,SystemSettingsPageController,EntityCreatePageController,EntityEditPageController,EntityListPageController,EntityDetailPageController}.php`, `Resources/views/{admin/schema/field_new,admin/settings/index,entity/_form_fields,entity/list,entity/detail}.html.twig` |
| B046: pantalla "Valores" de un campo Lista pasa de TRES botones "Guardar" (uno por fila más "Agregar valor", aparte de "Origen de las opciones") a UNO solo - Cristian encontró en vivo la confusión real que eso generaba (creyó que se "borraba" una etiqueta con emoji al guardar, y era el botón equivocado) | `Admin/SchemaSynchronizer.php::saveEnumValues()` (nuevo, valida TODO antes de escribir nada, solo escribe etiquetas que cambiaron), `Http/Controller/SchemaFieldEnumValuesPageController.php` (POST ahora "guarda todo"), `Http/Controller/SchemaFieldEnumValueEditController.php` (borrado, ya no lo llama nada), `Resources/config/services.yaml`, `Resources/views/admin/schema/field_enum_values.html.twig` (un solo `<form>`, "Borrar" vía `formaction`/`name="_csrf_token"` por botón, mismo patrón que B031/B033, nunca un `<form>` anidado) |
| B047: el ícono "?" de texto de ayuda (B044) en el formulario de alta/edición de un registro desalineaba horizontalmente la etiqueta (y por lo tanto el input, una fila más abajo) de un campo CON helpText respecto a sus vecinos SIN helpText en la misma fila del layout - Cristian lo encontró con captura | `Resources/views/entity/_form_fields.html.twig` (macro `help_icon()`: el botón se pinta SIEMPRE ahora, con `visibility: hidden` en vez de omitirse cuando no hay `helpText`, para que la etiqueta ocupe siempre la misma altura) |
| B048: botones "Nuevo {hijo}"/"Seleccionar registros relacionados" del panel de registros relacionados pasan a ser opcionales - default GLOBAL por entidad hija en layout/small-list, más excepción puntual por relación padre-hijo en un apartado nuevo, "Botones de relaciones" (docs/72) | `Access/Meta/{Layout,RelationDefinition}.php`, `Access/Contract/{SmallListLayoutGatewayInterface,RelationButtonLayoutGatewayInterface}.php`, `Infrastructure/Persistence/{PdoSmallListLayoutGateway,PdoRelationButtonLayoutGateway}.php`, `Schema/CompositeEntityMetaProvider.php` (`withSmallListButtonDefaults()`/`withRelationButtonOverrides()`), `Admin/SchemaSynchronizer.php::setSmallListColumns()`/`setRelationButtonLayout()`, `Http/Controller/{SchemaEntityLayoutSmallListPageController,SchemaEntityLayoutRelationsPageController,EntityDetailPageController}.php`, `Resources/config/services.yaml`, `Resources/views/admin/schema/{entity_layout_small_list,entity_layout_relations,entity_detail}.html.twig`, `Resources/views/entity/detail.html.twig` |
| B015: exportar registros a CSV desde el listado - primer permiso global de los 6 pendientes con función propia (`GlobalPermission::Export`, ahora `isEnforced()`), mismas columnas/búsqueda/ACL que el listado, en lotes para no cargar todo en memoria (docs/73) | `Access/Permission/GlobalPermission.php::isEnforced()`, `Http/Controller/{EntityExportController,EntityListPageController}.php`, `Resources/config/services.yaml`, `Resources/views/entity/list.html.twig` |
| Catálogo de valores para campos `Enum` administrados, B007 (docs/43) | `Access/Meta/FieldEnumOption.php`, `Access/Contract/FieldEnumValueGatewayInterface.php`, `Infrastructure/Persistence/PdoFieldEnumValueGateway.php`, `Access/Exception/InvalidEnumValueException.php`, `Access/RowMapper.php::assertEnumValue()`, `Schema/DbEntityMetaProvider.php::enumOptionsByEntity()`, `Admin/SchemaSynchronizer.php::addEnumValue()`/`renameEnumValueLabel()`/`deleteEnumValue()`/`enumValuesForField()`, `Http/Controller/SchemaFieldEnumValue{s,Edit,Delete}*Controller.php`, `Resources/views/admin/schema/field_enum_values.html.twig` |
| Marcar un campo como obligatorio también desde la edición, con backfill de filas en NULL (docs/44) — motor dormido, sin pantalla que lo exponga desde docs/45 | `Access/Contract/SchemaGatewayInterface.php::backfillNullColumn()`, `Infrastructure/Persistence/SchemaGateway.php`, `Admin/SchemaSynchronizer.php::editField()` |
| "Requerido" como regla de negocio, separada de NOT NULL, con valor de respaldo opcional (docs/45) | `Access/Meta/FieldDefinition.php` (`$required`/`$requiredDefault`), `Access/Contract/{EntityDefinitionGatewayInterface,SchemaGatewayInterface}.php`, `Infrastructure/Persistence/SchemaGateway.php::updateFieldRequired()`, `Access/Exception/RequiredFieldMissingException.php`, `Access/RowMapper.php::toColumns()` (`enforceMissingRequired`), `Access/DataAccess.php::create()`/`update()`, `Admin/SchemaSynchronizer.php::setFieldRequired()`, `Http/EventListener/ApiExceptionListener.php`, `Http/Controller/Schema{Add,Edit}FieldPageController.php`, `Resources/views/admin/schema/{field_new,field_edit}.html.twig` |
| Pestañas "Usuario"/"Sistema" en `/admin/schema/entities`, Usuario por defecto | `Http/Controller/SchemaOverviewPageController.php` (`isCodeDefined()`), `Resources/views/admin/schema/list.html.twig` |
| Account/Contact convertidas de entidad de código a entidad de usuario (docs/46) | `database/schema.sql` §5c (`xplaya_entity_definition`/`field_definition`/`relation_definition`), `Resources/config/services.yaml` (ya no registran `AccountDefinition`/`ContactDefinition`, que se borraron) |
| B004: escritor de junction genérico para `ManyToMany`, self-service (crea también la tabla puente), Editar-origen/Leer-destino, solo relaciones declaradas por un administrador (docs/47) | `Access/Meta/JunctionNaming.php`, `Access/Meta/RelationDefinition.php` (`$isManaged`), `Access/Contract/RelationGatewayInterface.php`/`Infrastructure/Persistence/RelationGateway.php::insertManyToMany()`, `Access/Contract/SchemaGatewayInterface.php`/`Infrastructure/Persistence/SchemaGateway.php::createJunctionTable()`, `Admin/SchemaSynchronizer.php::createManyToManyRelation()`, `Access/DataAccess.php::attachManyToMany()`/`detachManyToMany()`, `Access/Contract/EntityGatewayInterface.php`/`Infrastructure/Persistence/DbalEntityGateway.php::linkViaJunction()`/`unlinkViaJunction()`, `Http/Controller/EntityRelation{Attach,Detach}Controller.php`, `Http/Controller/EntityDetailPageController.php::relatedSections()`, `Http/Controller/SchemaAddRelationPageController.php`, `Resources/views/admin/schema/relation_new.html.twig` |
| Usuario asignado y equipo con default `true` (con opt-out) para toda entidad de negocio (docs/48) | `Admin/SchemaSynchronizer.php::createEntity()` (`supportsOwnScope`/`supportsTeamScope` con default `true`), `Http/Controller/SchemaCreateEntityPageController.php`, `Command/CreateEntityCommand.php` (`--no-own-scope`/`--no-team-scope`), `Resources/views/admin/schema/entity_new.html.twig`, `Schema/DbEntityMetaProvider.php::toMeta()` (declara la relación `teams` cuando `supportsTeamScope`), `Resources/config/services.yaml` (`EntityAssignController`/`EntityTeamsController`) |
| B003: ocultar "Nuevo"/"Editar"/"Eliminar" en el CRUD genérico sin el permiso correspondiente (docs/49) | `Access/Contract/DataAccessInterface.php`/`Access/DataAccess.php::canEditAny()`/`isDeletable()`, `Http/Controller/EntityListPageController.php` (`canCreate`/`canEditAny`), `Http/Controller/EntityDetailPageController.php` (`canEdit`/`canDelete`), `Resources/views/entity/list.html.twig`, `Resources/views/entity/detail.html.twig` |
| B033: acciones masivas - "Ejecutar fórmula" sobre los seleccionados, segunda acción del dropdown de B031 (docs/54) | `Http/Controller/EntityBulkRunFormulaPageController.php` (`update($type, $id, [], $actor)` con `$changes` vacío), `Http/Controller/EntityListPageController.php` (`canRunFormula`), `Resources/views/entity/list.html.twig` (`formaction` + `_csrf_token` por botón) |
| B034: campo Lista - opción de referenciar una entidad para poblar las opciones EN VIVO, en vez del catálogo estático de B007 (docs/55) | `Access/Meta/FieldDefinition.php` (`$enumSourceEntity`, al final del constructor a propósito), `Admin/SchemaSynchronizer.php::setFieldEnumSource()`, `Http/Controller/{EntityCreatePage,EntityEditPage}Controller.php::enumSourceOptions()`, `Http/EntityFormFields.php`, `Http/Controller/EntityDetailPageController.php::enumSourceLabels()`, `Http/Controller/SchemaFieldEnumSourceController.php`, `Resources/views/admin/schema/field_enum_values.html.twig` |
| B040: "Layout" pasa a ser un hub que agrupa Detalle y Lista; elegir qué campos muestra la vista lista de una entidad, y en qué orden (docs/56) | `Access/Contract/ListLayoutGatewayInterface.php`, `Infrastructure/Persistence/PdoListLayoutGateway.php`, `Schema/CompositeEntityMetaProvider.php::withListColumns()`, `Admin/SchemaSynchronizer.php::setListColumns()`, `Http/Controller/SchemaEntityLayoutHubPageController.php`, `Http/Controller/SchemaEntityLayoutListPageController.php`, `Resources/views/admin/schema/{entity_layout_hub,entity_layout_list,entity_detail}.html.twig` |
| B041: el hub de Layout se elimina - el botón "Layout" pasa a ser un dropdown con cuatro opciones; smallList (columnas de la tabla compacta del hijo en la vista de un padre) y smallDetail (formulario compacto del modal de crear/editar un hijo, modal de EDITAR construido de cero) (docs/64) | `Access/Meta/EntityMeta.php` (`$smallListFields`, `$smallDetailLayout`, `DEFAULT_SMALL_FIELDS`), `Access/Meta/Layout.php` (`$smallListFields`/`$smallDetailFields`), `Access/Meta/DetailLayout.php::fallbackFromFieldNames()`, `Access/Contract/{SmallListLayoutGatewayInterface,SmallDetailLayoutGatewayInterface}.php`, `Infrastructure/Persistence/PdoSmall{List,Detail}LayoutGateway.php`, `Schema/CompositeEntityMetaProvider.php::withSmallListColumns()`/`withSmallDetailLayout()`, `Admin/SchemaSynchronizer.php::setSmallListColumns()`/`setSmallDetailLayout()`, `Http/Controller/SchemaEntityLayoutSmall{List,Detail}PageController.php`, `Http/Controller/SchemaEntityLayoutSmallDetailSaveController.php`, `Http/Controller/{EntityCreatePage,EntityEditPage}Controller.php` (`withDetailLayoutOverride()`, `EntityEditPageController::parentContext()` nuevo), `Http/Controller/EntityDetailPageController.php::relatedSections()` (`columns`/`cells` en vez de `label`), `Resources/views/admin/schema/{entity_layout_small_list,entity_layout_small_detail,entity_detail}.html.twig`, `Resources/views/entity/{detail,edit,_embedded_edit_success}.html.twig` |
| B042: cache entre requests del catálogo de esquema (docs/65) (`CompositeEntityMetaProvider::all()` - formulas, relaciones, los cuatro layouts, `findReadyFields()` por entidad de `DbEntityMetaProvider` - hasta 8+N consultas SQL en cada request para datos que solo cambian desde el Entity Manager); también el fix de `ConnectionIsolationPass::ALLOWED` que quedó pendiente de B041 (`PdoSmallListLayoutGateway`/`PdoSmallDetailLayoutGateway`) | `Schema/CompositeEntityMetaProvider.php` (`$cache`, `CACHE_KEY`, `buildAll()`, `invalidate()` ahora también vacía la caché), `Resources/config/services.yaml` (`$cache: '@cache.app'`), `backend/config/packages/framework.yaml` (`framework.cache.app: cache.adapter.filesystem`, explícito), `DependencyInjection/CompilerPass/ConnectionIsolationPass.php` (`ALLOWED`) |
| B039: entidad editable por defecto - el listado manda directo a Editar en vez de al detalle (docs/66) | `Access/Meta/EntityMeta.php` (`$editableByDefault`), `Schema/EntityDefinition.php::editableByDefault()`, `Schema/Definition/LabelDefinition.php` (override a `true`), `Access/Contract/{EntityDefinitionGatewayInterface,SchemaGatewayInterface}.php`, `Infrastructure/Persistence/SchemaGateway.php` (`edit_by_default`, `setEntityEditableByDefault()`), `Schema/DbEntityMetaProvider.php::toMeta()`, `Admin/SchemaSynchronizer.php::setEditableByDefault()`/`isEditableByDefault()` (a diferencia de `setCustomizable()`, SÍ invalida el catálogo), `Http/Controller/SchemaToggleEditableByDefaultController.php`, `Http/Controller/SchemaEntityDetailPageController.php` (`isCodeDefined`/`editableByDefault` al render, gate `managed && !isCodeDefined` para el botón), `Http/Controller/{SchemaCreateEntityPageController,EntityListPageController}.php`, `Command/CreateEntityCommand.php` (`--editable-by-default`), `Resources/views/admin/schema/{entity_detail,entity_new}.html.twig`, `Resources/views/entity/list.html.twig` |
| "Volver" (en vez de "Cancelar") al listado, no al detalle, en el edit de una entidad `editableByDefault` (docs/66) | `Http/Controller/EntityEditPageController.php` (`editableByDefault` a la plantilla), `Resources/views/entity/edit.html.twig` |
| El picker de registros relacionados (Padre/Hijo, y "Cambiar equipos"/"Cambiar usuario asignado") muestra las columnas de layout/small-list en cada resultado, no solo una etiqueta (docs/67) | `Http/Controller/EntityPickerSearchController.php` (`columns`, `EntityMeta::$smallListFields`), `backend/assets/app.js` (`renderResults()`) |
| Cabecera de columnas del picker de registros relacionados, con los labels de cada campo (docs/67) | `Http/Controller/EntityPickerSearchController.php` (`columnLabels`, `Labels::field()`), `backend/assets/app.js` (`renderHeader()`, `.relation-picker-header`) |
| Cabecera y filas del picker alineadas en grilla real (CSS grid, columnas de igual ancho compartidas entre cabecera y datos) (docs/67) | `backend/assets/app.js` (`gridTemplateColumnsFor()`) |
| Ancho de columna configurable en layout/list y layout/small-list, en % o px (estilo EspoCRM) - lo que finalmente alinea cabecera y datos del picker (docs/67, ajuste posterior #3) | `Access/Meta/Layout.php` (`$listColumnWidths`, `$smallListColumnWidths`), `Access/Contract/{ListLayoutGatewayInterface,SmallListLayoutGatewayInterface}.php` (forma tolerante `string\|array{field,width}`), `Schema/CompositeEntityMetaProvider.php` (`splitColumnsAndWidths()`), `Admin/SchemaSynchronizer.php` (`assertValidColumnWidths()`, `columnsWithWidths()`, tercer parámetro `$widths` de `setListColumns()`/`setSmallListColumns()`), `Http/Controller/SchemaEntityLayout{List,SmallList}PageController.php` (`parseWidths()`), `Resources/views/admin/schema/entity_layout_{list,small_list}.html.twig` (`widths[campo]`), `Http/Controller/{EntityListPageController,EntityDetailPageController,EntityPickerSearchController}.php` (`columnWidths`), `Resources/views/entity/{list,detail}.html.twig`, `backend/assets/app.js` (`gridTemplateColumnsFor(widths, count)` reescrita) |
| `cache.app` persiste (`FilesystemAdapter`) solo en producción; en dev es `ArrayAdapter`, sin persistencia entre requests (docs/65) | `backend/config/packages/framework.yaml` (`FilesystemAdapter`, compartido - rige donde no hay override), `backend/config/packages/dev/framework.yaml` (`ArrayAdapter`, nuevo) |
| B036 (fundacion): entidad `Moneda` (catalogo + tasa de conversion) sembrada como entidad de usuario, y `/admin/settings` ("Configuracion general") con la moneda base como primer valor global - el `FieldType::Currency` con conversion por registro del texto original de B036 queda para una fase posterior (docs/57) | `database/schema.sql` §5d/§5e (`xplaya_moneda`, `xplaya_entity_type`/`entity_definition`/`field_definition` para Moneda con `created_at` escalonado para que `name` quede como `listFields[0]`, `xplaya_role_permission` para `role-admin`, `xplaya_system_setting`), `Access/Contract/SystemSettingGatewayInterface.php`, `Infrastructure/Persistence/PdoSystemSettingGateway.php`, `Admin/SystemSettingsAdministrator.php`, `Http/Controller/SystemSettingsPageController.php`, `Resources/views/admin/settings/index.html.twig`, `DependencyInjection/CompilerPass/ConnectionIsolationPass.php` (`PdoSystemSettingGateway` en `ALLOWED`) |
| Editor de Layout de Detalle (GridStack): filtro de texto + botón "+" para agregar un campo sin arrastrar + techo de altura con scroll propio en "Campos disponibles", para cuando hay muchos campos y no se alcanza a arrastrar uno lejano hasta la grilla; ancho estándar por fila (elipsis + `min-width: 0`) para que el botón "+" quede siempre alineado sin importar el largo del nombre, sin scroll horizontal (docs/61) | `Resources/views/admin/schema/entity_layout_detail.html.twig` (input de filtro, botón "+" por campo, `col-lg-4`), `backend/assets/app.js` (`placeAvailableField()`, `matchesAvailableFieldsFilter()`, `normalize()`), `backend/assets/styles/app.css` (`#layout-available-fields` con `max-height`/`overflow-y`/`overflow-x: hidden`, `.layout-available-field-label` con `min-width: 0`/`text-overflow: ellipsis`) |
| Relación `BelongsTo` resuelta a su etiqueta en el detalle (antes mostraba el id crudo, ej. "Cliente id"); listado con las mismas tres resoluciones que el detalle (`enumLabels` B007, `enumSourceLabels` B034, `relationLabels` BelongsTo — antes mostraba SIEMPRE el valor crudo, ej. "campana_digital" en vez de "Campaña digital"); campos tipo Link clickeables también en el listado; loader ("Buscando…") en los cuatro modals de selección de registro relacionado/foráneo (docs/62) | `Http/Controller/EntityDetailPageController.php` (`relationLabels()` nuevo), `Http/Controller/EntityListPageController.php` (`fieldFormats()`/`enumLabels()`/`enumSourceLabels()`/`relationLabels()` nuevos, los dos últimos deduplicados por valor único entre filas), `Resources/views/entity/detail.html.twig`/`list.html.twig` (ramas nuevas en la cadena de celda), `backend/assets/app.js` (`runSearch()`) |
| B037: botón "Nuevo {hijo}" en el detalle del padre, abre un modal con el alta del hijo en un iframe y lo asocia automáticamente al guardar — solo para relaciones FK, ManyToMany queda fuera (docs/63) | `Http/Controller/EntityCreatePageController.php` (`parentContext()`, `reciprocalFkField()`), `Http/Controller/EntityDetailPageController.php` (`relatedSections()::canCreateChild`), `Http/EntityFormField.php`/`EntityFormFields.php` (`$locked`/`lockedFields`), `Resources/views/entity/{new,detail,_form_fields}.html.twig`, `Resources/views/_blank_layout.html.twig`, `Resources/views/entity/_embedded_create_success.html.twig`, `backend/assets/app.js` (`.create-child-frame`) |
| Tabla de campos de `/admin/schema/entities/{Entidad}` ordenada alfabéticamente por el nombre visible del campo (la etiqueta, no el nombre lógico), sin distinguir tildes/mayúsculas | `Http/Controller/SchemaEntityDetailPageController.php` (`sortedFields()`/`sortKey()`), `Resources/views/admin/schema/entity_detail.html.twig` |
| Bug: una fórmula que menciona un campo NO requerido ausente del layout de alta reventaba al crear (nunca al editar) — corregido para que create() y update() den la misma garantía a cualquier fórmula | `Access/DataAccess.php` (`logicalRecordFrom()`) |
| B023: picker "Equipos" del edit de User no listaba nada al hacer click, solo al escribir (docs/41 documenta la feature; el bug era del componente JS compartido) | `backend/assets/app.js` (rama `else` nueva junto al `if (modal) { shown.bs.modal ... }` ya existente - listener de `focus` con `{ once: true }` para todo picker fuera de un modal) |
| B036 (fase 2, ajuste, docs/60): 3 pedidos en un mensaje - (1) bug real: `addCurrencyField()` solo guardaba `requiredDefault` si "Requerido" estaba tildado (`if ($required) { setFieldRequired(...) }`) - corregido; (2) precargar `requiredDefault` en el alta de un registro, para todo campo, no solo Moneda; (3) moneda base siempre primera en cualquier `<select>` de Moneda | (1) `Admin/SchemaSynchronizer.php::addCurrencyField()` (sacado el `if`), `backend/tests/Integration/SchemaSynchronizerTest.php` (test nuevo con "Requerido" sin marcar); (2) `Http/Controller/EntityCreatePageController.php::defaultValues()`; (3) `Http/Controller/{EntityCreatePageController,EntityEditPageController,SystemSettingsPageController}.php::withBaseCurrencyFirst()` |
| B036 (fase 2, ajuste): entidad `Moneda` pasa a usar `codigo` como `listFields[0]` (en vez de `name`) via B040 (`setListColumns()`), asi que el selector de moneda de un Campo tipo Moneda y el `<select>` de moneda base en "Configuracion general" muestran el codigo ("CLP") en vez del nombre completo (docs/59) | `database/schema.sql`/`database/seed_demo.sql` (fila nueva en `xplaya_entity_list_layout`), `database/migraciones/59-moneda-listado-usa-codigo.sql` - sin cambio de codigo, el mecanismo ya existia (B040) |
| B036 (fase 2): "Campo tipo Moneda" - una opcion en "Agregar campo" que provisiona 3 campos comunes (monto Decimal + `{base}MonedaId` Enum-con-fuente B034 + `{base}Convertido` Decimal `$computed`) y una linea de formula, en vez de un `FieldType` nuevo (docs/58) | `Access/Meta/FieldDefinition.php` (`$computed`, al final del constructor), `Access/FieldSecurity.php::editableFields()` (filtra `$computed`), `Access/Contract/{EntityDefinitionGatewayInterface,SchemaGatewayInterface}.php`, `Infrastructure/Persistence/SchemaGateway.php` (`is_computed`, `markFieldComputed()`), `Schema/DbEntityMetaProvider.php::businessFields()`, `Admin/SchemaSynchronizer.php::addCurrencyField()` (tambien: `addField()` ahora devuelve el id del campo, antes `void`), `Infrastructure/Formula/SymfonyFormulaEvaluator.php::resolveRelated()` (`related()` generalizado para resolver tambien un campo B034, no solo una relacion declarada), `Http/Controller/SchemaAddFieldPageController.php` (opcion 'currency' en `UI_TYPES`); ajuste de visualizacion pedido despues de probarlo (label fijo "Moneda" y "$" en modo vista, ver parrafo aparte mas abajo): `Admin/SchemaSynchronizer.php::addCurrencyField()` (`setLabel()` incondicional), `Http/Controller/EntityDetailPageController.php::moneyFields()`, `Resources/views/entity/detail.html.twig` |
| B032: fórmulas - un solo script por entidad, corre al crear Y al guardar (antes había uno por evento) (docs/53) | `Access/Meta/EntityMeta.php` (`$formula`, antes `$formulaOnCreate`/`$formulaOnUpdate`), `Access/DataAccess.php::applyComputedFields()` (ya no recibe `$onCreate`), `Admin/SchemaSynchronizer.php::setEntityFormula()`, `Access/Contract/EntityFormulaGatewayInterface.php`, `Infrastructure/Persistence/EntityFormulaGateway.php`, `Resources/views/admin/schema/entity_formula.html.twig` |
| B031: acciones masivas en la lista - casilla por registro, dropdown de acción, primera acción: borrado masivo (docs/52) | `Access/Contract/DataAccessInterface.php::canDeleteAny()`, `Access/DataAccess.php::canDeleteAny()`, `Http/Controller/EntityBulkDeletePageController.php`, `Http/Controller/EntityListPageController.php` (`canDeleteAny` al render), `Resources/views/entity/list.html.twig` |
| B030: búsqueda del CRUD genérico (`?q=`) configurable por entidad, en vez de una lista fija de campos igual para todas (docs/51) | `Access/Meta/EntityMeta.php` (`$searchFields`, `DEFAULT_SEARCH_FIELDS`), `Schema/EntityDefinition.php::searchFields()`, `Schema/Definition/LabelDefinition.php::searchFields()`, `Schema/CompositeEntityMetaProvider.php` (`with*()` reenvían `searchFields`), `Access/DataAccess.php::buildSearchColumns()` |
| B029: "Nombre" (singular y plural) en la creación de una entidad/campo, siembra automática del labelKey base — incluidos `name`/`detail`, los dos campos implícitos que `createEntity()` agrega sin formulario propio — editar una etiqueta ya puesta sigue siendo exclusivo de `entities/Label` (docs/50) | `Admin/SchemaSynchronizer.php::setLabel()` (privado, con `$plural`) y `createEntity()` (siembra fija `'name'`→"Nombre"/`'detail'`→"Detalle"), `Access/Contract/LabelAdminGatewayInterface.php`, `Infrastructure/Persistence/PdoLabelGateway.php::upsert()`, `Http/Controller/Schema{CreateEntityPage,AddFieldPage}Controller.php`, `Command/{CreateEntity,AddField}Command.php` (`--label-plural`), `Resources/views/admin/schema/{entity_new,field_new}.html.twig` |
| Valor por defecto calculado de un campo (`currentUser()`/`lookup()`), editable en cualquier momento; precarga el alta y completa al guardar (docs/84) | `Access/Meta/FieldDefinition.php` (`$defaultExpression`), `Access/DataAccess.php::evaluatedDefaults()`, `Infrastructure/Formula/SymfonyFormulaEvaluator.php`, `Admin/SchemaSynchronizer.php::setFieldDefaultExpression()`, `Http/Controller/{SchemaEditFieldPage,EntityCreatePage}Controller.php`, `database/migraciones/84-valor-por-defecto-con-expresion.sql` |
| Dependencia dinámica de campos (B055): un campo se muestra u obliga según el valor de otro, configurable por el administrador; lo que se compara sale del conjunto posible del campo de referencia (docs/86) | `Access/Meta/{FieldDependency,DependencyEffect,DependencyOperator}.php`, `Access/FieldDependencyEvaluator.php`/`DependencyState.php`, `Access/Contract/FieldDependencyGatewayInterface.php`, `Infrastructure/Persistence/PdoFieldDependencyGateway.php`, `Schema/CompositeEntityMetaProvider.php::withFieldDependencies()`, `Access/DataAccess.php` (`assertConditionalRequired()`), `Access/RowMapper.php::toColumns()` (`hiddenFields`), `Admin/SchemaSynchronizer.php::setFieldDependencies()`, `Http/Controller/SchemaEntityDependenciesPageController.php`, `Http/FormDependencyRules.php`, `Resources/views/{admin/schema/entity_dependencies,admin/schema/_dependency_row,entity/_form_fields}.html.twig`, `backend/assets/app.js`, `Admin/SetupIa/` (operación `setFieldDependencies`), `database/migraciones/86-dependencia-dinamica-de-campos.sql`; efecto "solo lectura" (`DependencyEffect::ReadOnly`, `DependencyState::$readOnly`, `DataAccess::dropDependencyReadOnly()`) y marca fija "Solo lectura" de un campo (`FieldDefinition::$readOnly`, `SchemaSynchronizer::setFieldReadOnly()`, `DataAccess::withoutReadOnly()`, el actor Sistema queda exento; `database/migraciones/87-solo-lectura-de-campos.sql`); bloqueo de registros relacionados (una relación declarada por un administrador como destino de "solo lectura": `DataAccess::lockedRelations()`/`assertRelationUnlocked()`/`attachByForeignKey()`/`detachByForeignKey()`, `Access/Exception/RelationLockedException.php`, `Http/Controller/EntityDetailPageController.php::relatedSections()` (`locked`/`lockedBy`), sin cambio de esquema) |
| Campos de búsqueda configurables por entidad: el cuadro `?q=` del listado recorre los campos que el administrador marque (incluidos los que él creó), en vez de la lista fija (docs/89) | `Access/Contract/SearchLayoutGatewayInterface.php`, `Infrastructure/Persistence/PdoSearchLayoutGateway.php`, `Schema/CompositeEntityMetaProvider.php::withSearchFields()`, `Admin/SchemaSynchronizer.php::setSearchFields()`, `Http/Controller/SchemaEntityLayoutSearchPageController.php`, `Resources/views/admin/schema/entity_layout_search.html.twig`, `database/migraciones/89-busqueda-configurable-por-entidad.sql` |
| Color opcional (5 predefinidos o hex personalizado) por valor de un campo Lista, visible como insignia en listado y detalle (docs/90) | `Access/Meta/{EnumColor,FieldEnumOption}.php`, `Access/Contract/FieldEnumValueGatewayInterface.php`, `Infrastructure/Persistence/PdoFieldEnumValueGateway.php`, `Admin/SchemaSynchronizer.php::addEnumValue()`/`saveEnumValues()`, `Http/Controller/{SchemaFieldEnumValuesPage,EntityListPage,EntityDetailPage}Controller.php`, `Resources/views/{admin/schema/field_enum_values,entity/list,entity/detail}.html.twig`, `database/migraciones/90-color-de-valores-de-lista.sql` |
| "Campo calculado" = campo de solo lectura (`read_only`) que la fórmula de la entidad llena; ya no existe `is_computed`/`FieldDefinition::$computed` (docs/92) | `Admin/SchemaSynchronizer.php::setFieldReadOnly()`/`addCurrencyField()`, `Access/DataAccess.php::withoutReadOnly()`, `Http/FormulaTargets.php`, `Resources/views/admin/schema/{entity_detail,field_edit}.html.twig`, `database/migraciones/92-quitar-is-computed-usar-read-only.sql` |
| Preparación para tareas y alertas automáticas: `lookup()` dentro de las reglas, entidad `Parameter`, reglas sobre el registro de origen de una tarea (`linkParent` + `entity`), `uniqueBy`/`uniqueWhileEmpty` en `createRecord`, campo `caseCode` de `Task`; los botones de acción son solo el campo Matriz (`FieldDefinition::$matrixActions`, `DataAccess::assertActionResponse()`, `Http/Controller/EntityActionAnswerController.php`), el antiguo de campo Lista se quitó con `database/migraciones/146-quitar-botones-de-accion-antiguos.sql` (docs/93) | `Access/Automation/{RecordLookup,ActionRunner,AutomationRuleParser,AutomationRuleValidator,ExecutionContext,ConditionEvaluator,RuleAction}.php`, `Infrastructure/Formula/SymfonyFormulaEvaluator.php`, `database/schema.sql` §5f, `database/migraciones/93-preparar-tareas-y-alertas-automaticas.sql` |
| Historial de actividad de un registro (creado/actualizado/borrado, comentarios de usuario y de reglas con `addComment`), con interruptor por entidad y columna a la derecha del detalle (docs/94) | `Access/ActivityLog.php`, `Access/ActivityEntry.php`, `Access/Contract/{ActivityRecorderInterface,ActivityGatewayInterface}.php`, `Infrastructure/Persistence/PdoActivityGateway.php`, `Access/DataAccess.php` (create/update/delete), `Access/Meta/EntityMeta.php` (`$recordsHistory`), `Admin/SchemaSynchronizer.php::setRecordsHistory()`, `Http/ActivityFeed.php`, `Access/Automation/ActiveRule.php`, `Access/Automation/ActionRunner.php::addComment()`, `Resources/views/entity/{detail,edit,_activity}.html.twig`, `database/migraciones/94-historial-de-actividad.sql` |
| Ids de campo sembrados por SQL con el nombre COMPLETO de la entidad (`fd-parameter-*`, no `fd-par-*`: un prefijo corto puede chocar con otra entidad de la misma base y tumba el INSERT entero); migración de reparación repetible; aviso en el detalle de esquema cuando una entidad no tiene campos (docs/95) | `database/schema.sql` §5c-§5f, `database/migraciones/{57,93,95}-*.sql`, `Resources/views/admin/schema/entity_detail.html.twig`, `backend/tests/Integration/SeededFieldIdsTest.php` |
| Imprimir un registro a PDF con plantillas administrables (cabecera/cuerpo/pie, Twig en sandbox, Dompdf, filtros de número/texto/fecha, permiso global `print`) (docs/98) | `Access/Print/` (`PrintTemplate`, `PrintContext`, `PrintRecord`, `PrintCollection`, `PrintFormatter`, `RecordPrinter`), `Access/Text/TextOps.php` (compartido con las fórmulas), `Access/Contract/{PrintTemplateGateway,PrintTemplateRenderer,PdfRenderer}Interface.php`, `Infrastructure/Print/{TwigPrintTemplateRenderer,PrintSandboxPolicy}.php`, `Infrastructure/Pdf/DompdfRenderer.php`, `Infrastructure/Persistence/PdoPrintTemplateGateway.php`, `Admin/PrintTemplateAdministrator.php`, `Http/Controller/{EntityPrint,PrintTemplate*}Controller.php`, `Resources/views/admin/print_templates/*.html.twig`, `entity/detail.html.twig`, `database/migraciones/98-impresion-de-registros.sql` |
| Informes y tableros (fase 2): medidas sobre `DataAccess::aggregate()`, tableros con paneles extensibles por `PanelKind` (etiqueta `xplaya.panel_kind`), administración solo `ROLE_ADMIN` con vista previa (docs/105) | `Access/Dashboard/` (`Report`, `ReportDefinition`, `Dashboard`, `DashboardPanel`, `PanelKind`, `PanelKindRegistry`, `ReportRunner`, `ReportPanelKind`), `Access/Contract/{Report,Dashboard}GatewayInterface.php`, `Infrastructure/Persistence/Pdo{Report,Dashboard}Gateway.php`, `Admin/{Report,Dashboard}Administrator.php`, `Http/ReportFormParser.php`, `Http/Controller/{Report,Dashboard}*Controller.php`, `Resources/views/{admin/reports,admin/dashboards,dashboard}/*.html.twig`, `database/migraciones/105-informes-y-graficos.sql`; fase 3 (gráficos con ECharts): `Http/Controller/PanelDataController.php` (`GET /panels/{id}/data`), `Http/ReportResultPresenter.php` (etiquetas legibles), `Access/Dashboard/Dashboard.php::isVisibleTo()`; fase 4 (inicio con pestañas y período): `Http/Controller/DashboardController.php`, `Access/Dashboard/DashboardPeriod.php`, `Resources/views/dashboard/index.html.twig`, `Resources/views/dashboard/{_report_widget,_report_table}.html.twig`, `backend/assets/report_widget.js`, `backend/importmap.php`; informes dentro de un registro (sobre el detalle o a su derecha, contexto derivado de la relación) y sobre un listado: `Access/Dashboard/ReportPlacement.php`, `Admin/ReportPlacementAdministrator.php`, `Infrastructure/Persistence/PdoReportPlacementGateway.php`, `Http/ReportStrips.php`, `Http/Controller/{ReportPlacement{Add,Delete,Data},ReportCellData}Controller.php`, `Access/Meta/DetailLayoutCell.php::report()`, `Resources/views/entity/_report_strip.html.twig`; distribución con ancho y alto (GridStack): `Access/Dashboard/DashboardLayout.php`, `Admin/DashboardAdministrator.php::saveLayout()`, `Http/Controller/DashboardLayoutSaveController.php`, `Resources/views/admin/dashboards/form.html.twig`, `backend/assets/app.js`, `backend/assets/styles/app.css` (`.dashboard-grid`), `database/migraciones/105-tablero-posicion-y-alto-de-paneles.sql`; Setup IA (`defineReport`/`defineDashboard`/`placeReport`, V19): `Admin/SetupIa/{OperationCatalog,SetupPlanValidator,SetupPlanExecutor}.php`, `ReportAdministrator::definitionIssuesFor()`, sección 5h de `Resources/setup_ia/prompt-contexto.md`; fase 7 (registros detrás del último grupo): `DataAccess::listBehind()`, `ReportDefinition::bucketsFor()`, `DbalEntityGateway::applyWithin()`; fase 6 (desglose por niveles con animación): `Access/Dashboard/ReportLevel.php`, `Access/Query/AggregateBucket.php`, `ReportDefinition::atPath()`, `PanelRequest::$path` (`?path[]=` en `/panels/{id}/data`), `backend/assets/report_widget.js` (migas y transición) |
| Ayuda contextual por pantalla: panel lateral, guías por proceso, semilla YAML versionada por vertical, permiso global `helpManage` (docs/102) | `Access/Help/` (`HelpEntry`, `HelpContextResolver`, `HelpEntryValidator`, `HelpText`, `HelpContextKey`), `Access/Contract/{HelpGatewayInterface,HelpYamlCodecInterface}.php`, `Infrastructure/Persistence/PdoHelpGateway.php`, `Infrastructure/Help/SymfonyHelpYamlCodec.php`, `Admin/HelpAdministrator.php`, `Admin/Help/HelpImporter.php`, `Command/ImportHelpCommand.php`, `Http/{HelpAccess,HelpPanel}.php`, `Http/Twig/HelpExtension.php`, `Http/Controller/Help*Controller.php`, `Resources/views/{_help_panel,admin/help/*}.html.twig`, `backend/assets/app.js`, `database/migraciones/102-ayuda-contextual.sql`, `database/ejemplos/ayuda-semilla.yaml` |
| Texto de ayuda de las pantallas del sistema base (regla 17) | `packages/xplaya-core/src/Resources/help/administracion.yaml` |
| Bloqueo de registros: estado que impide editar y borrar, con acciones `lockRecord`/`unlockRecord` en Automations (docs/103) | `Access/Contract/RecordLockGatewayInterface.php`, `Infrastructure/Persistence/PdoRecordLockGateway.php`, `Access/Exception/RecordLockedException.php`, `Access/DataAccess.php` (`isLocked`/`lockedIds`/`setLocked`/`assertNotLocked`, el actor Sistema queda exento), `Access/Automation/{ActionType,AutomationRuleParser,AutomationRuleValidator,ActionRunner}.php`, `Http/Controller/Entity{DetailPage,EditPage,ListPage}Controller.php`, `Resources/views/{entity/detail,entity/list,admin/automations/form}.html.twig`, `database/migraciones/103-bloqueo-de-registros.sql` |
| Administrador único (`User.isAdmin`) con acceso a todo sin roles, salvo registros bloqueados y campos de solo lectura fijos; permisos globales con una sola regla; administración delegable por áreas (`printTemplateManage`/`automationManage`/`menuManage`) con voter `xplaya.<permiso>`; casilla "Administrador" en el formulario de User (docs/104) | `Access/UserContext.php` (`isPlatformAdmin`, `PLATFORM_ADMIN_ROLE`), `Access/{ScopeResolver,FieldSecurity,GlobalPermissionResolver}.php`, `Security/{UserContextFactory,XplayaUserInterface,GlobalPermissionVoter}.php`, `Access/Permission/GlobalPermission.php`, `Http/{HelpAccess,RecordLockAccess,MenuBuilder,UserAdminAssignment}.php`, `Http/Controller/{Automation*,MenuAdmin*,PrintTemplate*}Controller.php`, `Http/Controller/Entity{Create,Edit}PageController.php::applyUserExtras()`, `Resources/views/entity/_user_extra_fields.html.twig` |
| Requisitos del sistema en `/admin/settings`: revisa versión de PHP, extensiones, tiempo de ejecución, memoria, límites de subida y carpetas escribibles; solo lee, nunca cambia nada (docs/116) | `Admin/SystemRequirements.php`, `Http/Controller/SystemSettingsPageController.php::requirementsView()`, `Resources/views/admin/settings/_requirements.html.twig`, `database/migraciones/116-requisitos-del-sistema.sql` |
| Vista global de actividad de los registros (`/admin/activity`): solo administradores, filtrable por entidad, persona y movimiento; cada entrada se muestra solo si quien mira puede leer su registro (docs/117) | `Access/Contract/ActivityGatewayInterface.php::search()`/`actorIds()`, `Infrastructure/Persistence/PdoActivityGateway.php`, `Access/ActivityLog.php::search()`, `Http/Controller/ActivityAdminPageController.php`, `Resources/views/admin/activity/list.html.twig`, `database/migraciones/117-actividad-global-de-registros.sql` |
| La actividad de los registros como entidad de solo lectura (`RecordActivity`), para usarla como origen de un informe y llevarla a un panel; nadie la escribe, ni un administrador de plataforma (docs/119) | `Schema/Definition/RecordActivityDefinition.php`, `Access/ReadOnlyEntities.php`, `Access/ScopeResolver.php::resolve()`, `Http/ReportResultPresenter.php`, `database/migraciones/119-actividad-como-origen-de-informes.sql` |
| Aplicar a una base existente los `.sql` de `database/migraciones/` (`xplaya:migrate`, `--status`, `--baseline` que verifica antes de marcar, `--force`; sin rollback, MariaDB no deshace DDL) (docs/128) | `Admin/MigrationRunner.php`, `Access/Migration/` (`ExpectedEffects`), `Access/Contract/MigrationGatewayInterface.php`, `Infrastructure/Persistence/PdoMigrationGateway.php`, `Command/MigrateCommand.php`, `database/migraciones/128-control-de-migraciones.sql` |
| Campo autonumérico (folio): prefijo, dígitos y siguiente número por campo; se asigna al crear, no se edita; la importación lo respeta y enlaza relaciones por folio o nombre (docs/131) | `Access/Meta/{FieldFormat,Autonumber}.php`, `Access/Contract/FieldSequenceGatewayInterface.php`, `Infrastructure/Persistence/PdoFieldSequenceGateway.php`, `Access/DataAccess.php::assignAutonumbers()`, `Admin/SchemaSynchronizer.php::setAutonumber()`, `Access/Import/CsvImporter.php::parentIdFor()`, `database/migraciones/131-campo-autonumerico.sql` |
| Total en el registro padre: acción de regla `sumToParent` (suma, cuenta o promedia las líneas y lo escribe en el padre, recalculando siempre desde los registros) (docs/132) | `Access/Automation/{ActionType,RuleAction,AutomationRuleParser,AutomationRuleValidator,ActionRunner}.php::sumToParent()`, `Resources/views/admin/automations/form.html.twig` |
| Panel de registros hijos como grilla editable (por relación padre-hijo, en layout/relations; qué columnas se editan lo hereda del campo), con guardado fila por fila (docs/134) | `Access/Meta/RelationDefinition.php` (`$gridEdit`), `Http/RelatedBlocks.php::gridFor()`, `Http/RelatedGridPayload.php`, `Http/Controller/EntityRelatedGridSaveController.php`, `Resources/views/entity/_related_grid.html.twig`, `backend/assets/app.js`, `database/migraciones/134-grilla-editable-de-registros-hijos.sql` |
| Canales de Meta, fase 1: configuración (`/admin/channels`, solo administradores), webhook firmado `/webhooks/meta` y cola de eventos que procesa `xplaya:channel:process` (docs/142) | `Access/Channel/`, `Access/Contract/ChannelGatewayInterface.php`, `Infrastructure/Persistence/PdoChannelGateway.php`, `Admin/ChannelAdministrator.php`, `Http/Controller/{ChannelPage,MetaWebhook}Controller.php`, `Http/EventListener/ProcessChannelEventsListener.php`, `Command/ProcessChannelEventsCommand.php`, `Resources/views/admin/channels/index.html.twig`, `database/migraciones/142-canales-meta.sql` |
| Canales de Meta, fase 2: formularios de anuncios (`/admin/channels/leads`: entidad de destino, credencial de servicio, mapeo y botón «Probar»; `LeadImporter` lee el lead de Graph API y lo crea o actualiza por identificador externo) (docs/142) | `Access/Channel/{LeadConfig,LeadMapper,LeadFields,LeadStore,LeadImporter,LeadgenHandler,GraphClient,ChannelActor,PhoneNumber}.php`, `Admin/LeadConfigAdministrator.php`, `Http/Controller/ChannelLeadsPageController.php`, `Resources/views/admin/channels/leads.html.twig`, `database/migraciones/142b-canales-meta-formularios.sql` |
| Canales de Meta, fase 3: mensajes de Messenger e Instagram (`/admin/channels/agent`: agente con IA, conversaciones, derivación y avisos) (docs/142) | `Access/Channel/{MessageHandler,AgentConfig,AgentPrompt,AgentReply,Conversation,Reply}.php`, `Access/Contract/{AgentCompletion,ConversationGateway}Interface.php`, `Infrastructure/Ai/ChannelAgentCompletion.php`, `Infrastructure/Persistence/PdoConversationGateway.php`, `Admin/{AgentAdministrator,LeadSetup}.php` (botón «Preparar Lead»), `Http/Controller/ChannelAgentPageController.php`, `Resources/views/admin/channels/agent.html.twig`, `database/migraciones/142c-canales-meta-conversaciones.sql` |
| Canales de Meta, fase 4: datos personales (`/admin/channels/privacy`, anonimizar o borrar) y purga (`xplaya:channel:purge --days=90`); guía en `docs/wiki-canales-meta.md` (docs/142) | `Admin/ChannelPrivacyAdministrator.php`, `Admin/SchemaSynchronizer.php::markPersonalData()`, `Command/PurgeChannelDataCommand.php`, `Http/Controller/ChannelPrivacyPageController.php`, `Resources/views/admin/channels/privacy.html.twig` |
| Instalador de una instancia nueva: asistente web (corre fuera de la aplicación, desde `public/index.php`), `xplaya:install` y bloqueo de reinstalación; datos base en `database/seed_base.sql`, ejemplo en `seed_demo.sql` (docs/147) | `Access/Install/`, `Admin/Install/InstallService.php`, `Infrastructure/Install/`, `Http/Install/`, `Command/InstallCommand.php`, `backend/public/index.php` |
| Instalación de prueba gratuita: modo de prueba (`XPLAYA_TRIAL=1`), recuperación de contraseña, Setup IA por consola y portal de registro aparte en `../xplaya-web/portal/` (docs/154) | `Access/Trial/TrialMode.php`, `Access/Password/PasswordRecovery.php`, `Command/SetupIa{Generate,Run}Command.php`, `../xplaya-web/portal/README.md`, `database/migraciones/154-recuperacion-de-contrasena.sql` |
| Recursos reales de Symfony que el motor necesita (Messenger, Lock, Workflow) | `packages/xplaya-core/src/Infrastructure/` — nunca en `Access/`, `Schema/` o `Admin/` (regla 13) |
| Ver/anonimizar datos personales (docs/08 §2) | `packages/xplaya-core/src/Access/DataPrivacy.php` (interfaz `Access/Contract/DataPrivacyInterface`) |
| Campo Sí / No mostrado como icono apagado/encendido (estrella, corazón, bandera, marcador), solo presentación (docs/149) | `Access/Meta/BoolIcon.php`, `Admin/SchemaSynchronizer.php::setFieldBoolIcon()`, `Http/Twig/BoolIconExtension.php`, `Http/Controller/EntityBoolToggleController.php`, `Resources/views/entity/_bool_icon.html.twig`/`_bool_value.html.twig`, `database/migraciones/149-icono-en-campos-si-no.sql`, `150-icono-si-no-con-un-clic.sql` |
| Orden fijado de la lista y la lista compacta (hasta 3 columnas) y orden elegido por cada persona, recordado en su navegador (docs/153) | `Access/Meta/Layout.php` (`$listSort`, `$smallListSort`), `Admin/SchemaSynchronizer.php::columnsWithSort()`, `Http/ListSort.php`, `Resources/views/admin/schema/_sort_toggle.html.twig`, `database/migraciones/153-orden-fijado-en-listas.sql` |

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

Ancho de columna configurable en layout/list y layout/small-list (docs/67,
ajuste posterior #3), pedido de Cristian con capturas tras dos intentos
previos (columnas iguales con `d-flex`, después con CSS grid) que
seguían sin alinear la cabecera del picker con sus datos: "Resuelve
esto definiendo un ancho específico por campo en la configuración en
layout/list y layout/small-list. Esporcrm resolvió esto permitiendo
establecer un ancho en % o px a las columnas". `Access\Meta\Layout`
gana `$listColumnWidths`/`$smallListColumnWidths` (`array<string,
string>`, nombre de campo → ancho CSS literal, default `[]`) -
deliberadamente en `Layout`, no en `EntityMeta`, porque de las 7
funciones `with*()` de `CompositeEntityMetaProvider` (la misma clase
del bug real de `$editableByDefault` sin threadear, ver más abajo)
solo 3 reconstruyen un `Layout` nuevo - las otras 4 pasan `$meta->layout`
intacto, así que los anchos sobreviven sin tocarlas. Sin ningún
`ALTER TABLE`: el JSON ya guardado en `xplaya_entity_list_layout`/
`xplaya_entity_small_list_layout` tolera que cada elemento sea un
`string` (fila vieja) O `{field, width}` (fila nueva) -
`CompositeEntityMetaProvider::splitColumnsAndWidths()` separa las dos
formas sin migración de datos. `SchemaSynchronizer::setListColumns()`/
`setSmallListColumns()` ganan un tercer parámetro opcional `$widths`,
validado (`assertValidColumnWidths()`: cada clave debe estar en
`$columns`, cada valor debe matchear `/^\d+(?:\.\d+)?(?:px|%)$/` o ser
vacío). Las dos pantallas de administración (`layout/list`,
`layout/small-list`) suman un `<input>` de ancho por campo
(`widths[campo]`, sin JS de reordenamiento porque va por nombre, no
por posición). Los tres consumidores de columnas configurables
(`entity/list.html.twig`, la tabla compacta de
`EntityDetailPageController::relatedSections()`, y el objetivo real,
`EntityPickerSearchController`) reciben y aplican `columnWidths` con
el mismo criterio: una columna sin ancho guardado no lleva `style` y
reparte el espacio sobrante proporcionalmente, igual que siempre.
`gridTemplateColumnsFor(widths, count)` en `backend/assets/app.js`
pasa de forzar columnas iguales (`repeat(N, minmax(0, 1fr))`) a
mezclar el ancho explícito de cada columna con `minmax(0, 1fr)` para
las que no tienen - con al menos un ancho explícito, cabecera y datos
quedan alineados por construcción, ya no dependen de que el navegador
reparta igual el espacio en los dos lugares. Tests nuevos en
`CompositeEntityMetaProviderTest` (corribles sin MariaDB) y en
`SchemaSynchronizerTest`. Verificado con `php -l`/`node --check` y
barrido Regla 14. Sin commitear. Documentado en docs/67.

"Continúa con B039": entidad editable por defecto - el listado de una
entidad manda directo a "Editar" en vez de al detalle de solo lectura,
pedido de Cristian con `Label` como ejemplo de referencia (una fila de
Label es una traducción, no hay nada que "ver" que "editar" no muestre
ya). `EntityMeta::$editableByDefault` (bool, default `false`) es el
único campo que el listado necesita leer - para una entidad de código,
`EntityDefinition::editableByDefault()` decide (`LabelDefinition` la
overridea a `true`); para una entidad del Entity Manager, columna nueva
`edit_by_default` (mismo patrón que `is_customizable`), con
`SchemaSynchronizer::setEditableByDefault()`/`isEditableByDefault()`. A
diferencia de `setCustomizable()`, este toggle SÍ invalida el catálogo
de `EntityMeta` (`$this->entities->invalidate()`) porque
`EntityListPageController` necesita el valor fresco en cada render de
la vista lista, mientras que `is_customizable` nunca salió de la fila de
`entity_definition`. Decisión de diseño: el botón de administración para
togglearlo se gatea a `managed && !isCodeDefined` - nunca a `managed` a
secas - porque para una entidad de código (incluso personalizada vía
`enableCustomization()`, ej. Account/Contact) `CompositeEntityMetaProvider`
descarta por completo el `EntityMeta` sintetizado a partir de esa fila,
así que togglear la columna ahí no tendría ningún efecto real; mismo
criterio que `deletable` ya usa en `SchemaEntityDetailPageController`. El
badge de solo lectura, en cambio, se muestra para cualquier entidad. El
cambio de comportamiento real vive en `entity/list.html.twig`: el link
de la primera columna manda a `xplaya_entity_edit` en vez de
`xplaya_entity_detail` cuando `editableByDefault and canEditAny` - sin
`canEditAny` un actor de solo lectura sigue yendo al detalle. También se
puede optar desde "Crear entidad" (checkbox nuevo, destildado por
defecto) y desde `xplaya:schema:create-entity` (`--editable-by-default`).
Verificado con `php -l` y barrido Regla 14. Sin commitear, a la espera de
que Cristian corra `phpunit` real y confirme en el navegador (no hay
forma de arrancar el kernel de Symfony desde este lado del puente al
dispositivo). Documentado en docs/66.

Troubleshooting en vivo de B039: Cristian seteó `edit_by_default=1` a
mano por SQL en `Label` (inofensivo pero inútil - `Label` es de código,
el flag de la fila nunca aplica ahí) y el listado seguía mandando al
detalle. Causa real: `cache.app` (B042, `FilesystemAdapter`, sin TTL) no
se vacía con un deploy de código, solo con
`SchemaSynchronizer::invalidate()` en tiempo de ejecución - el catálogo
cacheado ANTES de este cambio de código seguía sirviéndose. Decisión de
Cristian: "ya que estamos en desarrollo", gatear la persistencia de
`cache.app` a solo producción. `backend/config/packages/dev/framework.yaml`
(nuevo) pisa `cache.app: cache.adapter.array` en dev (mismo mecanismo de
Symfony que ya usaba `config/packages/test/`, sin tocar `Kernel.php`) -
vive solo dentro de un request, nunca persiste ni sobrevive a un deploy;
`backend/config/packages/framework.yaml` (compartido) sigue con
`FilesystemAdapter`, que rige en cualquier entorno sin este override -
hoy, en la práctica, producción. `.env` ya tenía `APP_ENV=dev`, activo
sin tocar nada más. Documentado en docs/65 (sección "Implicación
operativa", ahora resuelta).

Bug real de B039 encontrado y corregido: el fix de caché de arriba no
alcanzaba - Cristian seguía viendo el listado de `Label` mandar al
detalle. Causa real: los 7 métodos privados `with*()` de
`CompositeEntityMetaProvider` (`withExtraFields`, `withRelations`,
`withFormulas`, `withDetailLayout`, `withListColumns`,
`withSmallListColumns`, `withSmallDetailLayout`) reconstruyen un
`EntityMeta` entero con `new EntityMeta(...)`, copiando cada propiedad a
mano - ninguno copiaba `$editableByDefault` (agregado recién en B039),
así que cualquier entidad que pasara por cualquiera de esas
transformaciones (Label, en la práctica, ya tenía un layout de detalle
guardado) perdía el valor en silencio, sin ningún error. Corregidas las
7 llamadas. Test nuevo en `CompositeEntityMetaProviderTest`
(`test_a_code_defined_entitys_editable_by_default_survives_every_wither_transformation`,
PHP puro - Cristian puede correrlo standalone sin MariaDB) que hace
pasar a Label por las 7 transformaciones a la vez, para que una octava
futura sin actualizar esto reviente el test. Auditando el motor por el
mismo patrón (`new EntityMeta(` fuera de esta clase) aparecieron dos
sitios más con el mismo descuido latente, sin manifestarse todavía:
`EntityEditPageController`/`EntityCreatePageController::withDetailLayoutOverride()`
(B041, modal embebido) - corregidos los tres de una sola vez. Documentado
en docs/66.

Ajuste de UX pedido tras confirmar B039: "Cancelar" en el formulario de
edición de una entidad `editableByDefault` volvía siempre al detalle de
solo lectura - un callejón sin salida, ya que el listado de esa entidad
nunca pasa por esa pantalla. `entity/edit.html.twig` (caso normal, no el
embebido en modal de B041) ahora muestra "Volver" → `xplaya_entity_list`
en ese caso, en vez de "Cancelar" → `xplaya_entity_detail`.
`EntityEditPageController` pasa `editableByDefault` a la plantilla en sus
tres puntos de render. Deliberadamente sin tocar: el redirect que sigue a
un GUARDADO exitoso sigue yendo siempre al detalle, para cualquier
entidad - no fue lo pedido.

El picker de registros relacionados (docs/67) usa las columnas de
layout/small-list, pedido de Cristian verbatim: "En el modal para
seleccionar registros relacionados foráneos, tanto para Padre como Hijo,
en el resultado de registros disponibles usar los mismos campos que se
establezcan en su entidad en 'layout/small-list'". `EntityPickerSearchController`
suma `columns` (valores de `EntityMeta::$smallListFields`, B041, mismo
fallback que `EntityDetailPageController::relatedSections()`) a cada
resultado, sin tocar `label` (lo único que se usa DESPUÉS de confirmar
una selección). `renderResults()` en `backend/assets/app.js` pinta un
`<span>` por columna en vez de un solo texto. Los cuatro usos del mismo
componente compartido (picker "Padre" BelongsTo, "Hijo" HasMany,
"Cambiar equipos", "Cambiar usuario asignado") ganan esto con un solo
cambio, al compartir `runSearch()`/`renderResults()`.

Follow-up directo de lo anterior, pedido de Cristian verbatim: "Agrega
los labels de los campos como cabecera". `EntityPickerSearchController`
suma `columnLabels` a la respuesta (las etiquetas de `columns`, mismo
orden, resueltas UNA vez por respuesta con `Labels::field($type, $campo)`
- misma convención que ya usa `EntityFormFields` para las etiquetas del
formulario). `backend/assets/app.js` agrega una fila fija
`.relation-picker-header`, creada una sola vez por instancia del picker
e insertada como hermano ANTES de `.relation-picker-results` - a
propósito AFUERA de ese contenedor, porque `runSearch()`/`renderResults()`
le hacen `innerHTML = ''` en cada búsqueda (loader, "Sin resultados.",
error), así que una cabecera adentro parpadearía con cada tecla. Nueva
función `renderHeader()`, llamada desde el `.then()`/`.catch()` de
`runSearch()`, con el mismo fallback que `item.columns` ya tenía: sin
`columnLabels` se esconde, no deja una fila vacía. Mismo alcance que el
cambio anterior - los cuatro usos del componente ganan la cabecera con
un solo cambio. Verificado con `php -l`/`node --check` y barrido Regla
14. Sin commitear. Documentado en docs/67 (sección nueva).

Cristian mandó capturas del resultado: la cabecera nueva quedaba como un
bloque de texto arriba y los datos como otro bloque abajo, sin que cada
valor cayera bajo su etiqueta ("que se vea ordenado, es decir, como
grilla"). Causa: `d-flex`/`gap-3` separa elementos DENTRO de una fila,
pero no garantiza el mismo ancho de columna ENTRE la cabecera y cada
fila de resultado - son elementos independientes. Cambiadas ambas
secciones de `backend/assets/app.js` a CSS grid real:
`display: grid; grid-template-columns: repeat(N, minmax(0, 1fr))`, con
N (`gridTemplateColumnsFor()`, función nueva y única responsable del
string) siempre igual para cabecera y filas porque las dos salen del
mismo `$columns` de `EntityPickerSearchController`. Cada celda suma
`overflow: hidden`/`text-overflow: ellipsis`/`white-space: nowrap` +
`title` con el texto completo, para que un valor largo no rompa la
grilla. Deliberadamente columnas de ancho igual (`1fr` cada una), no
proporcional al contenido - la lectura más simple de "grilla". Sin
commitear. Documentado en docs/67 (sección nueva).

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
lectura de los formularios era optimista a propósito — no repetía en
Twig la decisión de editabilidad que `DataAccess` ya tomaba al escribir,
ver docs/14 §3 — corregido en docs/33 (ver más abajo) una vez que dejó
de ser inofensivo. Afuera de esta ronda: relaciones (`teams`, `contacts`,
`tasks`) sin UI, `Enum` sin catálogo de valores en ningún lado del motor
todavía, sin i18n de etiquetas — ver docs/14 §6 para la lista completa
(los botones de acción visibles aunque el actor no tuviera el permiso se
cerraron después, B003, ver más abajo).

También implementado (B003, docs/49): **ocultar "Nuevo"/"Editar"/"Eliminar" sin
permiso** en el CRUD genérico — antes se mostraban siempre, el actor recién se
enteraba al enviar. `DataAccessInterface`/`DataAccess` ganan
`canEditAny(entityType, actor): bool` (a nivel de ENTIDAD, sin fila — igual que
`creatableFieldNames()` para Create) e `isDeletable(entityType, id, actor): bool`
(a nivel de FILA, mismo costo que `editableFieldNames()`, solo de lectura).
`EntityListPageController` pasa `canCreate`/`canEditAny` a `list.html.twig`;
`canEditAny` es a propósito solo de entidad, no por fila — precisarlo por fila
en una lista de N registros repetiría, N veces, el mismo tipo de N+1 que
`DataAccess::maskRows()` ya evita explícitamente para Lectura con
`warmRecordTeamIds()`, y no existe hoy un mecanismo equivalente para Edit. Una
fila puntual fuera del alcance own/team de un actor sigue avisando recién al
enviar, en la lista — el caso que sí se cierra es el más común, un rol sin
NINGÚN permiso de edición sobre la entidad. `EntityDetailPageController` sí es
preciso por fila para "Editar"/"Eliminar", porque ahí ya hay un solo registro
cargado: calcula `editableFieldNames()` una sola vez en `__invoke()` (antes se
repetía dentro de `auditInfo()`) y lo pasa como parámetro. Tests nuevos en
`DataAccessTest`. Detalle completo, incluida la decisión de alcance, en
docs/49.

También implementado (B029, docs/50): **"Nombre" en la creación de una
entidad/campo, con siembra automática del labelKey base** —
`entity_new.html.twig` gana un campo "Nombre" con el mismo script de
normalización que ya usaba `field_new.html.twig` (letra por letra) — con
una diferencia real: el nombre lógico de una entidad se deriva en
PascalCase (`toPascalCase()`), no camelCase, porque así ya se usaban los
existentes (`Vendor`, `TaskDefinition`) — con "Esta sí" autocompleta a
`EstaSi`/`esta_si`. `field_new.html.twig` tenía ya el mismo script pero su
`<input>` no tenía `name`: el valor se descartaba entero, así que ningún
campo nacía con una fila en `xplaya_label` pese a sugerirlo — corrección
de premisa, corregido de una junto con el pedido. `SchemaSynchronizer`
gana un método **privado** nuevo, `setLabel(entityName, ?logicalName,
label)`, que `createEntity()`/`addField()` llaman opcionalmente al crear
(un "Nombre" vacío u omitido no toca nada). Arquitectura:
`Access/Contract/LabelAdminGatewayInterface` nuevo (solo `upsert()`,
`INSERT ... ON DUPLICATE KEY UPDATE` sobre `uq_label_key_locale` — revive
o actualiza una fila cargada a mano desde Label antes de que la
entidad/campo existiera, en vez de chocar con ella, mismo patrón que
`RolePermissionAdminGateway`), separado de `LabelGatewayInterface`
(lectura, sin tocar — evita romper los fakes de
`LabelResolverTest`/`EntityFormFieldsTest`/`MenuBuilderTest`). Sin tabla ni
columna nueva: `xplaya_label` (docs/27) ya tenía la forma correcta.
**Corrección en vivo de Cristian**, sobre una primera versión de esta
entrega: esa versión también agregaba edición de etiqueta directo en
`entity_detail.html.twig`/`field_edit.html.twig` — "todo lo relacionado a
etiquetas debe quedar centralizado en la entidad Label", nunca repartido
en otras pantallas de administración. Revertido de una:
`SchemaSetEntityLabelController` se sacó entero (services.yaml y archivo,
movido a `_to_delete/`), `field_edit.html.twig` volvió a mostrar
"Etiqueta:" de solo lectura, y `setLabel()` volvió a ser privado —
modificar una etiqueta ya puesta sigue siendo, exclusivamente, trabajo del
CRUD genérico de `entities/Label`. Tests nuevos en `SchemaSynchronizerTest`
(vía `createEntity()`/`addField()` únicamente, ya no llaman a `setLabel()`
directo). **Estandarización posterior, a pedido de Cristian** ("estandariza
... también label plural" en la creación de entidad y de campo): los dos
formularios (`entity_new.html.twig`/`field_new.html.twig`) suman "Nombre
en plural"/"Nombre del campo en plural" (`labelPlural`, opcional,
autocompletado ingenuo `+ "s"` editable a mano), `createEntity()`/
`addField()` ganan el parámetro `?string $labelPlural` y `setLabel()` gana
`bool $plural = false` (agrega el sufijo `.plural` a la clave:
`'Vendor.plural'`/`'Vendor.taxId.plural'`). Sin `Http\Labels::fieldPlural()`
todavía — nada lo consume, esta vuelta solo siembra la fila.
`--label-plural` en los dos comandos de consola. **Segundo pedido
posterior**: "agregar por defecto en la entidad Label los labelkey, de
una entidad que se crea, los campos name y detail" — gap real que
quedaba: `name`/`detail` son los dos campos que `createEntity()`
provisiona sin que ningún formulario los pida (a diferencia de un campo
con `addField()`, que sí tiene su "Nombre" propio), así que no tenían
labelKey y se mostraban en inglés (`humanize()` → "Name"/"Detail") hasta
crear la fila a mano — el mismo problema que este trabajo evitaba para la
entidad misma, sin cerrarlo para estos dos campos. `createEntity()` ahora
siembra siempre, con texto fijo, `'Vendor.name'` = "Nombre" y
`'Vendor.detail'` = "Detalle" (mismo `setLabel()`/`upsert()`, no depende
de si se pasó "Nombre" para la entidad), editable después desde
`entities/Label` como cualquier otro labelKey. Tests nuevos: siembra al
crear, y que una fila preexistente se actualiza en vez de duplicarse.
Detalle completo, incluida la corrección, la estandarización y este
agregado, en docs/50.

También implementado (B030, docs/51): **búsqueda del CRUD genérico
(`/entities/{type}?q=...`) configurable por entidad** — pedido en vivo de
Cristian, viendo que `/entities/Label?q=Onda` no encontraba nada.
Diagnóstico: no estaba siendo estricta, no buscaba nada —
`DataAccess::buildSearchColumns()` usaba una lista fija
(`'name'`/`'description'`/`'firstName'`/`'lastName'`) igual para
cualquier entidad, y `Label` (`labelKey`/`locale`/`label`) no tiene
ninguno de esos cuatro — el cruce daba `[]`, una lista de columnas vacía
se trata como "sin búsqueda" (ya documentado así en el propio método), y
el término se descartaba en silencio devolviendo todo sin filtrar, sin
ningún error visible. Presenté dos caminos (parche puntual sumando
`labelKey`/`label` a la lista fija, vs. declarativo por entidad) y
Cristian eligió el declarativo. `EntityDefinition` gana `searchFields()`
(default = la lista fija de siempre, ninguna entidad existente cambia de
comportamiento), `LabelDefinition` la sobrescribe a `['labelKey',
'label']`, `EntityMeta` gana `$searchFields` (mismo patrón `null ->
default` que ya usaba `$detailLayout`), y `buildSearchColumns()` itera
`$meta->searchFields`. Los cuatro métodos de `CompositeEntityMetaProvider`
que reconstruyen el `EntityMeta` de una entidad de código al aplicarle
algo administrable (`withExtraFields`/`withRelations`/`withFormulas`/
`withDetailLayout`) ahora reenvían `searchFields` explícitamente — sin
eso, aplicar cualquiera de esos pasos sobre `Label` algún día hubiera
reintroducido el mismo bug en silencio. Tests nuevos en `DataAccessTest`
(busca por `label`, busca por `labelKey` exacto). Nota sin tocar: una
entidad de negocio del Entity Manager tampoco busca por `detail` (solo
`name`) — mismo mecanismo disponible si hace falta. Detalle completo en
docs/51.

También implementado (B031, docs/52): **acciones masivas en la vista
lista, primera acción: borrado**. Pedido de Cristian: casilla por
registro, dropdown de acción al seleccionar 1+, empezar por borrado
masivo, y que la selección funcione también después de buscar.
`DataAccessInterface::canDeleteAny()` nuevo — mismo gate que
`canEditAny()` (B003) ahora para "Eliminar" (a nivel de ENTIDAD, sin
fila — oculta la columna de casillas para un rol sin ningún acceso de
borrado). `list.html.twig`: toda la tabla queda envuelta en un `<form>`
que postea a `/entities/{type}/bulk-delete`, con `limit`/`offset`/`q`
como hidden — así el controlador vuelve a la MISMA página/búsqueda de la
que partió; la selección "funciona tras buscar" porque las casillas
tildadas ya son, literalmente, las de las filas que la búsqueda dejó en
pantalla, nunca todo lo que matchea en TODAS las páginas (deliberadamente
fuera de esta primera versión). Barra de acción oculta por defecto,
mostrada por un script vainilla al tildar 1+ casilla; dropdown con un
solo ítem hoy ("Eliminar seleccionados", con `confirm()`), armado para
sumar más acciones sin rehacer el toggle de selección.
`EntityBulkDeletePageController` nuevo: recorre los ids uno por uno,
mismo `DataAccess::delete()` que el borrado individual, atrapando
`AccessException` de cada uno por separado y siguiendo con el resto del
lote — nunca un `DELETE`/`UPDATE` masivo directo, nunca aborta el lote
por un solo id fuera de alcance. Flash informa "N eliminados"/"M no se
pudieron" por separado. Tests nuevos en `DataAccessTest`: `canDeleteAny`
con/sin acceso, y que un lote con un id alcanzable y otro fuera de
alcance borra el primero sin que el segundo frene nada. Detalle completo
en docs/52.

También implementado (B032, docs/53): **fórmulas: un solo script, corre
al crear Y al guardar** — pedido en vivo de Cristian: sacar la opción "Al
crear" de la pantalla de fórmulas y que el único script que queda corra
siempre, sin duplicarlo en dos cajas. Hasta esta ronda había dos scripts
independientes por entidad (`formula_on_create`/`formula_on_update`,
ver docs/19); ahora `xplaya_entity_formula` tiene una sola columna
(`formula`), `EntityMeta::$formula` reemplaza a los dos campos viejos, y
`DataAccess::applyComputedFields()` ya no elige script según el evento -
siempre usa el mismo, tanto en `create()` como en `update()`.
`SchemaSynchronizer::setEntityFormula()` reemplaza a `setEntityFormulas()`
(un solo parámetro en vez de dos). **Requiere `ALTER TABLE` manual en tu
base real** - `formula_on_create` se renombra a `formula` y
`formula_on_update` se descarta después de rescatar su contenido para las
filas que no tenían nada en "Al crear" (el `ALTER TABLE` exacto, más la
consulta para detectar el único caso ambiguo - una entidad con las dos
cajas cargadas y distintas - están en docs/53). Tests nuevos en
`SchemaSynchronizerTest`.

También implementado (B033, docs/54): **acciones masivas - "Ejecutar
fórmula"** — pedido en vivo de Cristian: agregar al dropdown de acciones
masivas (B031) la opción de correr la fórmula de la entidad sobre los
registros tildados. `EntityBulkRunFormulaPageController` nuevo, calcado
de `EntityBulkDeletePageController`, pero en vez de `delete()` llama a
`DataAccess::update($type, $id, [], $actor)` con `$changes` vacío a
propósito - no cambia ningún campo de negocio, pero
`applyComputedFields()` (B032) igual recalcula lo que la fórmula deriva
sobre la fila ya existente; el caso real que esto habilita es aplicar
retroactivamente una fórmula recién configurada a registros que ya
existían. `EntityListPageController::canRunFormula` combina
`meta.formula !== null` con el `canEditAny()` que ya existía (B003) - sin
agregar ningún método nuevo a `DataAccess`. `list.html.twig`: el `<form>`
de acciones masivas pasa a soportar MÁS DE UN endpoint - cada botón trae
su propio `formaction` y su propio `_csrf_token` como `name`/`value` del
`<button>` en vez de un hidden compartido (solo el botón clickeado manda
su par, así que el token que llega siempre es el del endpoint correcto).

También implementado (B034, docs/55): **campo Lista - referenciar una
entidad para poblar las opciones** — pedido en vivo de Cristian: en vez
del catálogo estático manual de B007, que el `<select>` de un campo Lista
se llene EN VIVO con los registros de otra entidad (útil para un catálogo
chico que ya existe como entidad propia - "Sucursal", "Oficina" - en vez
de duplicarlo a mano). Generaliza el patrón que `assignedUserId` ya usaba
como caso especial: `EntityFormFields` sigue sin hacer I/O propio, las
opciones las resuelve el controlador (`EntityCreatePageController`/
`EntityEditPageController::enumSourceOptions()`, hasta 200 registros,
mismo límite que `assignableUsers()`) contra el actor real y se las pasa
ya armadas. `FieldDefinition::$enumSourceEntity` es mutuamente excluyente
con `$enumOptions` (nunca los dos a la vez para el mismo campo) y va al
FINAL del constructor, no junto a `$enumOptions` - todo `*Definition` de
código y `DbEntityMetaProvider` construyen `FieldDefinition`
posicionalmente, así que un parámetro nuevo en el medio habría corrido
`$required`/`$requiredDefault` un lugar en cada uno de esos call sites sin
que nada lo avisara. La pantalla "Valores" (B007) suma una card "Origen
de las opciones" arriba del catálogo manual - elegir una entidad no borra
ningún valor ya cargado, solo lo atenúa mientras la fuente esté activa;
volver a "Catálogo manual" lo revive tal cual estaba.
`enum_source_entity VARCHAR(60) NULL` en `xplaya_field_definition` -
metadata pura, nunca toca la columna física del campo (sigue siendo el
mismo `VARCHAR(100)` de siempre). **Requiere `ALTER TABLE` manual en tu
base real** - el `ALTER TABLE ADD COLUMN` exacto está en
`database/migraciones/55-lista-referenciando-entidad.sql`. Tests nuevos
en `SchemaSynchronizerTest` y `EntityFormFieldsTest`.

También implementado (B040, docs/56): **columnas configurables de la
vista lista** — pedido en vivo de Cristian: hoy `Access/Meta/Layout::
$listFields` decide qué campos pinta la vista lista de una entidad, pero
nace fijo (curado a mano en el código para una entidad de código, o "todos
los campos no deprecados" para una del Entity Manager) y no era
administrable desde `/admin/schema`. Mecanismo nuevo, mucho más simple que
el layout de detalle/formulario de B019 (ese es un grid de filas/celdas
con ancho; esto es apenas un array plano y ordenado de nombres de campo,
sin filas ni anchos): tabla propia `xplaya_entity_list_layout`
(`entity_name` PK, `columns JSON`), `ListLayoutGatewayInterface`/
`PdoListLayoutGateway` mismo patrón que `LayoutGatewayInterface`/
`PdoLayoutGateway`. `CompositeEntityMetaProvider` gana el parámetro
`$listLayouts` (insertado posicionalmente después de `$layouts` — a
diferencia de `FieldDefinition::$enumSourceEntity` en B034, este
constructor tiene pocos call sites, todos en un test, así que no hace
falta ponerlo al final) y `withListColumns()` REEMPLAZA entero
`listFields` (a diferencia de `withExtraFields()`, que solo agrega) —
`detailFields` queda intacto. `SchemaSynchronizer::setListColumns()`:
`$columns === []` vuelve al conjunto por defecto, valida nombres de campo
conocidos y sin repetidos, sin restringir por `FieldVisibility` (el layout
nunca otorga acceso). Pantalla nueva de dos listas con
subir/bajar/quitar/agregar — vainilla JS, sin ninguna librería de
drag&drop, porque mover una fila entre dos `<ul>` alcanza. **Ojo**:
`listFields[0]` ya se usaba, desde antes de B040, como "campo etiqueta" en
varios lugares (`relationLabels()` de B004, `enumSourceOptions()`/
`enumSourceLabels()` de B034, el buscador de relaciones) — reordenar las
columnas de una entidad que participa como fuente de alguna de esas cosas
cambia también cuál es esa etiqueta, como efecto colateral de la misma
convención de siempre, ahora editable sin querer. Ver docs/56 para el
detalle completo. Requiere `CREATE TABLE` manual en tu base real — el SQL
exacto está en `database/migraciones/56-columnas-vista-lista.sql`. Tests
nuevos en `SchemaSynchronizerTest` y `CompositeEntityMetaProviderTest`.

**Corrección en vivo de Cristian sobre la primera versión de esta
entrega**: la primera versión ponía "Columnas de la lista" como un botón
más, al lado de "Layout", en el detalle de entidad. Cristian pidió que
viviera DENTRO de "Layout" en cambio: "esta agrupará todo lo relacionado
a las vistas de registros de entidades, ahora Detalle y Lista, en el
futuro otros como Detalle Móvil, Lista Móvil". "Layout" pasa de ser una
sola pantalla a ser un HUB (`SchemaEntityLayoutHubPageController` nuevo,
`/admin/schema/entities/{entity}/layout`, mismo route name de siempre -
el botón del detalle de entidad no cambió) que lista las vistas
administrables de esa entidad como cards - hoy Detalle y Lista, sumar una
más el día de mañana es agregar un ítem a `SECTIONS`, nunca una pantalla
ni un botón nuevo en el detalle de entidad. El editor de detalle/
formulario de B019 se renombra en el proceso -
`SchemaEntityLayoutPageController`/`SchemaEntityLayoutSaveController` ->
`SchemaEntityLayoutDetailPageController`/`SchemaEntityLayoutDetailSaveController`,
ruta `.../layout/detail`, plantilla `entity_layout_detail.html.twig`
(antes `entity_layout.html.twig`) - y la pantalla de B040 de esta misma
entrega también - `SchemaEntityListColumnsPageController` ->
`SchemaEntityLayoutListPageController`, ruta `.../layout/list`, plantilla
`entity_layout_list.html.twig` (antes `entity_list_columns.html.twig`,
antes en `.../list-columns` como ruta de primer nivel). "Cancelar" de
Detalle y el redirect al guardar Lista ahora vuelven al hub, no
directo al detalle de entidad - consistente con que "Layout" ya es un
nivel intermedio en el breadcrumb (`Entidad / Layout / Detalle`,
`Entidad / Layout / Lista`). Puro renombre de rutas/clases/plantillas,
ningún cambio de comportamiento en sí (el editor de grid sigue igual, el
editor de columnas de lista sigue igual) - `ConnectionIsolationPass::ALLOWED`
también necesitó una entrada nueva para `PdoListLayoutGateway` (se había
quedado afuera al escribir B040, el compilador de contenedor lo detectó
en el primer intento de arrancar la app).

También implementado (B036, docs/57): **módulo de monedas +
"Configuración general del sistema"** — pedido de Cristian: "un módulo
para definir la moneda base y añadir otras monedas y valor de conversión
en relación a la moneda base... usar el manejo de entidades para añadir
monedas e iniciar con la vista de configuración general del sistema...
como en este caso la moneda base. Otros como lenguaje, número de
decimales a mostrar, formato de moneda, zona horaria, separador de
decimales y miles, formato de fecha a mostrar, entre otros se irán
agregando en el futuro". El texto original de B036 en el backlog ("Campo
tipo Moneda — conversión al cambiar de tipo/moneda") es una fase
POSTERIOR que esta entrega no toca — lo que se implementó ahora es solo la
base. `Moneda` nace sembrada directo en SQL (`database/schema.sql` §5d)
con la misma forma exacta que `SchemaSynchronizer::createEntity()` habría
dejado — mismo criterio que Account/Contact en §5c —, `is_custom = 1` (a
diferencia de esas dos), `supportsOwnScope`/`supportsTeamScope` en
`false` (mismo criterio que `Label`), campos `codigo`/`tasaConversion`
además de `name`/`detail`. Sin ninguna pantalla bespoke: alta/edición de
monedas es el CRUD genérico de siempre, `/entities/Moneda`. `created_at`
de los cuatro `field_definition` se sembró escalonado un segundo por fila
a propósito — sembrarlos todos con el mismo `NOW()` habría dejado el
desempate de `SchemaGateway::findReadyFields()` (`ORDER BY created_at ASC,
id ASC`) en manos del `id`, y los ids elegidos (`fd-moneda-codigo` <
`fd-moneda-detail` < `fd-moneda-name` < `fd-moneda-tasa`, alfabético) habrían
puesto `codigo` como `listFields[0]` en vez de `name`, rompiendo la
convención de "etiqueta de un registro" de B004/B034/B040 sin que nadie
lo hubiera decidido. También se agregó a mano el alta de
`xplaya_role_permission` para `role-admin` sobre `Moneda` — al no pasar
por `SchemaSynchronizer::createEntity()`, el alta automática de
`DefaultRolePermissionGateway` nunca corrió, y sin esa fila la entidad
habría quedado sembrada pero inaccesible para cualquier actor.

"Configuración general del sistema" es una tabla nueva e independiente,
`xplaya_system_setting` (§5e) — una sola fila (`id` fijo en 1), sin
`EntityDefinition` detrás a propósito (no es una entidad, no tiene ACL, no
aparece en `/admin/schema`), con `base_currency_id` como su primera
columna (sin FK, regla 8, igual que `Contact.accountId`) y las demás
columnas futuras (idioma, decimales, formato de moneda, zona horaria,
separadores, formato de fecha) sumándose de a una, con su propio `ALTER
TABLE`, nunca como blob JSON genérico. `SystemSettingGatewayInterface`/
`PdoSystemSettingGateway` (PDO directo, en `ConnectionIsolationPass::
ALLOWED` con la misma justificación que `RolePermissionAdminGateway` —
ninguna otra cosa puede escribir esta tabla) por debajo de un facade
delgado, `Admin/SystemSettingsAdministrator` — se consideró saltearlo
(`MenuAdminReorderController` ya inyecta `MenuGatewayInterface` directo,
sin facade, para operaciones sin validación real) pero se optó por
tenerlo desde el primer valor global, para no repartir entre controlador y
gateway la validación que los valores futuros probablemente necesiten.
`SystemSettingsPageController` (`/admin/settings`, un solo GET+POST, form
plano) arma el `<select>` de monedas con el mismo patrón que
`enumSourceOptions()` de B034. Los datos por defecto (Peso Chileno como
moneda base) se duplicaron en `schema.sql`, `seed_demo.sql` Y
`database/migraciones/57-moneda-y-configuracion-general.sql` porque no
quedó claro si `seed_demo.sql` corre también sobre una instalación real —
mismo tipo de ambigüedad sin resolver que ya apareció antes. Tests nuevos
en `SystemSettingsTest`.

También implementado (B036, fase 2, docs/58): **"Campo tipo Moneda"** —
pedido de Cristian: elegir con qué moneda se guarda un monto y recalcular
la conversión a la moneda base si después cambia la moneda del registro,
"siempre respetando la tasa de conversión" (ejemplo suyo: 2 USD a 1000
CLP da 2000; cambiar el mismo registro a CLP da 2, no 2000 reescalado).
NO es un `FieldType::Currency` nuevo — el motor entero (`RowMapper`,
`SchemaGateway`, `addField()`, cada plantilla) asume un campo lógico = una
columna física, y tocar ese invariante para un solo pedido era demasiada
cirugía. En cambio, se investigaron dos piezas ya existentes — B032
(fórmulas, `related()`) y B034 (Lista con entidad fuente) — y se
presentaron a Cristian tres caminos con su análisis de costo/riesgo; eligió
un "híbrido": `Admin/SchemaSynchronizer::addCurrencyField()` provisiona,
bajo una única opción "Moneda" en "Agregar campo", tres campos comunes —
`{base}` (Decimal, el monto), `{base}MonedaId` (Enum con
`enumSourceEntity = 'Moneda'`, B034) y `{base}Convertido` (Decimal,
`FieldDefinition::$computed = true`, nunca editable a mano) — más una
línea de fórmula generada:
`{base}Convertido: related("{base}MonedaId") ? {base} * related("{base}MonedaId")['tasaConversion'] : null`.
`SymfonyFormulaEvaluator::resolveRelated()` se generalizó para resolver
`related()` también sobre un campo B034 (antes solo relaciones
declaradas) — la diferencia mecánica es que una relación real vive en
`{nombre}Id` mientras que un campo B034 YA ES el id, sin sufijo.
`FieldDefinition::$computed` es un eje nuevo y genérico (no exclusivo de
Moneda): `Access/FieldSecurity::editableFields()` es el único lugar que lo
lee, sacando el campo de lo editable sin tocar `readableFields()` —
`DataAccess::applyComputedFields()` sigue escribiéndolo igual que
cualquier otro campo de fórmula, porque ese camino nunca pasa por
`editableFields()`. Bug real encontrado y corregido al verificar la
fórmula generada contra el parser/evaluador reales de
`symfony/expression-language` (bajados y ejecutados aparte, ya que este
entorno no puede levantar el stack completo de Symfony): la primera
versión, sin el ternario de guarda, revienta con `RuntimeException` en
cuanto `related()` devuelve `null` — el estado normal de un registro nuevo
antes de elegir moneda, dado que esta versión deliberadamente NO
autocompleta la moneda a la base del sistema; un `?? null` liso tampoco
alcanza, porque `NullCoalesceNode` sólo protege un acceso `[...]` cuando
es la raíz de la expresión, no cuando queda anidado dentro de una
multiplicación. Efecto colateral: `addField()` pasó de `void` a devolver
el id del campo (nadie lo leía, cambio seguro) porque `addCurrencyField()`
necesita ese id para marcar el tercer campo `computed`. Tests nuevos en
`SchemaSynchronizerTest` (sección B036), incluida una regresión directa
del bug de arriba (guardar sin moneda seleccionada no debe reventar).

Ajuste posterior (mismo docs/58, pedido explícito de Cristian tras probar
la feature en vivo, "detente y haz lo siguiente... omite todo lo demás que
hemos hablado"): dos cambios de presentación, ninguno toca
`Http/EntityFormFields` ni el formulario de edición. (1) El selector de
moneda de cualquier campo de este bundle muestra siempre el label fijo
"Moneda" — `addCurrencyField()` llama a `setLabel()` de forma
incondicional, nunca depende de `$label`/`$labelPlural` (esos son del
monto). (2) El monto y su calculado llevan "$" delante SOLO en modo vista
(`EntityDetailPageController::moneyFields()`, nuevo, mismo patrón que
`fieldFormats()`/`enumLabels()` ya existentes ahí) — detectado por
convención de nombre (un Decimal "X"/"XConvertido" con un hermano
"XMonedaId" Enum-con-fuente-Moneda), sin ninguna metadata nueva en
`FieldDefinition`, instrucción explícita de Cristian. Test nuevo en
`SchemaSynchronizerTest` para el label fijo.

También implementado (B036, ajuste, docs/59): Cristian, tras ver los
selectores de moneda mostrando el nombre completo ("Peso Chileno"), pidió
"cambia el listado del campo moneda y usa el código para mostrar en las
opciones". `listFields[0]` de `Moneda` era `name` (el orden por defecto
del Entity Manager, ver docs/57); desde B040 (docs/56) ese campo es
también la etiqueta que usa CUALQUIER `<select>`/relación que apunte a
Moneda (el selector de un Campo tipo Moneda, la "Configuración general"
del sistema, una futura relación `BelongsTo`), no solo la vista lista de
`/entities/Moneda`. Cero código nuevo — B040 ya construyó
`SchemaSynchronizer::setListColumns()` para exactamente esto — el cambio
es 100% dato: una fila en `xplaya_entity_list_layout` para `Moneda` con
`['codigo', 'name', 'tasaConversion']` (`detail`, texto libre, queda
fuera, mismo criterio que `AccountDefinition` excluye `description`).
Sembrada en `schema.sql`/`seed_demo.sql` y en
`database/migraciones/59-moneda-listado-usa-codigo.sql` para una base
existente, ya que no hay comando de consola para `setListColumns()` ni
acceso directo a la base real desde acá.

También implementado (B023, deuda técnica pendiente desde antes de esta
sesión, sin doc propio - la feature en sí es docs/41): el picker
"Equipos" de `/entities/User/{id}/edit` no mostraba ningún resultado al
hacer click - había que escribir algo primero. El buscador compartido
(`relation-picker-search`, `backend/assets/app.js`) solo disparaba
`runSearch()` en el evento `input`; un picker DENTRO de un modal (el de
un campo `BelongsTo`, o los de la franja de auditoría del detalle) ya
tenía `shown.bs.modal` listando sin filtro al abrirse, pero "Equipos" en
el formulario de edición de User (`entity/_user_extra_fields.html.twig`)
es un picker INLINE, sin modal, así que nunca disparaba nada hasta el
primer caracter tipeado. Agregada la rama `else` del mismo `if (modal)`
que ya existía: un listener de `focus` (`{ once: true }`, para no
repetir el fetch en cada re-foco después del primero) que lista sin
filtro - alcanza a cualquier picker futuro fuera de un modal, no
hardcodeado a Equipos.

También implementado (B036, ajuste, docs/60): Cristian mandó tres
pedidos en un mismo mensaje. (1) "Al crear un campo tipo moneda no se
guarda el valor por defecto establecido" - primera pasada: se rastreó
`SchemaAddFieldPageController` -> `addCurrencyField()` ->
`setFieldRequired()` -> `SchemaGateway::updateFieldRequired()` completo,
probando siempre con "Requerido" tildado, y no apareció ningún bug -
conclusión errónea, corregida abajo. (2) "Para todos los
campos: al crear un registro precargar campo con valor por defecto" -
`EntityCreatePageController` pasaba `$currentValues = []` siempre en la
rama GET; ahora `defaultValues($meta)` arma ese array desde
`FieldDefinition::$requiredDefault` de cualquier campo que lo tenga
configurado (no solo uno "Requerido"), y `EntityFormFields::build()` no
necesitó ningún cambio para precargarlo - mismo mecanismo que ya usa el
re-render de un error de validación. (3) "La lista para tipo de moneda
siempre debe iniciar con la moneda base del sistema" -
`withBaseCurrencyFirst()` (tres copias propias, mismo criterio de
duplicación que ya rige entre `EntityCreatePageController`/
`EntityEditPageController`) reordena las opciones de cualquier `<select>`
de Moneda (el picker de un Campo tipo Moneda en alta/edición, y el propio
selector de moneda base de "Configuración general") para que la moneda
base configurada (`SystemSettingsAdministrator::getBaseCurrencyId()`)
aparezca siempre primera, sin tocar el resto del orden ni forzar ninguna
selección.

También implementado (B036, ajuste #2, docs/60): el bug real del punto
(1) de arriba, encontrado con un reporte más preciso de Cristian - "creé
el campo `valorCuota` con valor por defecto `10000`, el cual no se
guardó" en `SimulacionCredito`, esta vez SIN marcar "Requerido".
`addCurrencyField()` envolvía la llamada a `setFieldRequired()` (el ÚNICO
lugar que persiste `requiredDefault`) en `if ($required) { ... }`, así
que con "Requerido" sin marcar la llamada se saltaba entera y el valor
jamás llegaba a la base de datos, sin ningún aviso - a diferencia de la
rama NO-moneda del mismo controlador, que llama a `setFieldRequired()`
siempre. Corregido sacando ese `if`, más un test nuevo
(`test_add_currency_field_saves_the_business_default_even_when_not_marked_required`,
el repro exacto de Cristian) que lo cubre de ahora en más.

También implementado (docs/61): Cristian, verbatim, tras probar el
editor de Layout de Detalle en vivo: "Agrega un filtro, o una solución
funcional, de campos en la configuración del layout/detail ya que cuando
son muchos no se alcanzan a arrastrar hasta arriba los que están más
abajo" - `entity_layout_detail.html.twig` (GridStack, docs/19) no le
ponía techo de altura a "Campos disponibles", así que esa lista crecía
con la página entera; GridStack no hace auto-scroll de la página durante
un arrastre, y un campo lejos en esa lista podía quedar imposible de
arrastrar hasta la grilla. Tres cambios que se complementan: (1) filtro
de texto en vivo (etiqueta o nombre lógico, insensible a
tildes/mayúsculas); (2) botón "+" por campo que lo agrega directo a la
grilla como fila nueva SIN arrastrar (mismo mecanismo que ya usa "Agregar
separador") - el usuario después lo reordena arrastrando DENTRO de la
grilla, un trayecto corto que nunca tiene el problema original; (3)
`#layout-available-fields` gana `max-height`/`overflow-y: auto` propio en
vez de estirar la página. `placeAvailableField()` nuevo en `app.js`
unifica la lógica que agrega un campo a la grilla y lo saca de
"disponibles", compartida ahora entre el drop de GridStack y el click del
botón "+" (antes solo vivía en el handler de `dropped`). El markup que un
campo restaurado arma al sacarlo de la grilla ("Quitar") se actualizó
para que coincida con el de una fila inicial (mismo botón "+", mismos
atributos) y respete un filtro ya tipeado. Documentado en docs/61. **Ajuste pedido tras probarlo**: con nombres de campo de
distinto largo, el botón "+" no seguía una misma línea vertical - causa
real, `flex-fill` (Bootstrap) no achica un item flex por debajo del
ancho de su propio contenido, así que un nombre largo sin espacios
empujaba esa fila más ancha que las demás, corriendo el botón. Corregido
con `.layout-available-field-label` (clase nueva, reemplaza `flex-fill`)
sumando `min-width: 0` + `text-overflow: ellipsis` - toda fila mide
ahora EXACTAMENTE el ancho de la lista sin importar el largo del nombre
("ancho estándar", como pidió Cristian), con el nombre completo
disponible en `title` (tooltip). De yapa: la columna de "Campos
disponibles" pasa de `col-lg-3` a `col-lg-4` (más aire), y
`#layout-available-fields` suma `overflow-x: hidden` explícito - nunca
resolver esto con una barra de scroll horizontal, pedido también
explícito.

También implementado (docs/62): Cristian, verbatim, cuatro ajustes UX en
un mismo mensaje. (1) "Cliente id" mostraba el id crudo en el detalle de
`SimulacionCredito` en vez del nombre - `EntityDetailPageController` no
tenia ningun metodo que resolviera una relacion `BelongsTo` a su etiqueta
(a diferencia de `EntityCreatePageController`/`EntityEditPageController`,
que si tienen su propio `relationLabels()`); se agrego el mismo metodo
aca, nueva variable de plantilla `relationLabels`, nueva rama en
`entity/detail.html.twig` antes del `{{ value }}` final. (2) La columna
Moneda del detalle mostraba el id crudo ("moneda-clp") en vez del codigo -
INVESTIGADO, SIN corregir: el mecanismo que deberia resolver esto
(`enumSourceLabels()`, B034) ya existe y no se le encontro ningun bug de
codigo; falta que Cristian confirme en el navegador si `/entities/Moneda`
muestra "Código"/"CLP" o "Nombre"/"Peso Chileno" como primer dato, para
saber si es una fila de Moneda huerfana (dato) o si
`database/migraciones/59-moneda-listado-usa-codigo.sql` nunca se aplico
contra la base real (ver docs/62 para el detalle completo de las
hipotesis). (3) Los campos tipo Link (Web) no eran clickeables en el
listado, solo en el detalle - `EntityListPageController` gano su propio
`fieldFormats()` (duplicado del de `EntityDetailPageController`, mismo
criterio que `relationLabels()` entre Create/Edit) y
`entity/list.html.twig` gano las mismas ramas `tel:`/`mailto:`/`http(s)`
que el detalle ya tenia, en la columna NO-primera. (4) Loader en los
modals de seleccion de registros relacionados (picker BelongsTo,
"Seleccionar registros relacionados", `#assign-modal`, `#teams-modal`) -
los cuatro comparten `runSearch()` en `app.js`
(`.relation-picker-search`/`.relation-picker-results`), asi que un unico
cambio ahi (pintar una fila "Buscando…" con `spinner-border` antes del
`fetch()`) alcanzo para los cuatro. Documentado en docs/62.

También implementado (docs/62, ajuste): Cristian, tras ver el punto (3)
del docs/62 de arriba (Links clickeables en el listado): "Sigue el error
al mostrar registro en las vistas de listas. Ocurre para campos de
entidades foraneas y para campos tipo lista... En la entidad Cliente, el
campo origen en la vista detalle se ve el texto 'Campaña digital' pero en
la lista se ve el dato 'campana_digital'" - tenia razon, era un problema
general: `entity/list.html.twig` nunca tuvo ninguna de las tres
resoluciones de etiqueta que `entity/detail.html.twig` ya tenia
(`enumLabels()` B007, `enumSourceLabels()` B034, `relationLabels()`
BelongsTo) - siempre mostraba el valor crudo. `EntityListPageController`
gano sus propias tres versiones, con una diferencia frente al detalle:
como el listado trae hasta 200 filas de una vez, resolver campo x fila
hubiera sido un `find()` por CELDA (`QueryCriteria::$filters` solo hace
igualdad simple, sin variante "traeme estos N ids de un saque") - en
cambio se junta el conjunto de valores UNICOS por campo entre TODAS las
filas y se resuelve cada uno una sola vez. La forma del mapa de
`relationLabels()` tambien cambia frente a su gemelo del detalle por el
mismo motivo: `campo => valor => etiqueta` (como `enumLabels`) en vez de
`campo => etiqueta` (una sola fila posible en el detalle). Documentado en
docs/62.

También implementado (B037, docs/63): Cristian, verbatim (backlog): "Botón
en `div.card-actions` del detalle de un registro (el padre) para crear un
registro relacionado (hijo) desde un modal con el formulario de alta,
asociándolo automáticamente al guardar." Solo para el caso FK (`HasMany`
sin `viaTable`) - `ManyToMany` (B004) queda deliberadamente fuera de esta
versión. Botón nuevo "Nuevo {hijo}" en cada card de relacionados
(`EntityDetailPageController::relatedSections()` calcula `canCreateChild`,
mismo chequeo de permiso de Create que ya usa el listado para
"Nuevo registro", B003/docs/49) que abre un modal con un `<iframe>`
cargando de punta a punta la pantalla real de alta del hijo
(`/entities/{hijo}/new?parentType=...&parentId=...&parentRelation=...`),
sin sidebar/topbar (`_blank_layout.html.twig` nuevo, extiende
`base.html.twig` directamente en vez de `_app_layout.html.twig`).
`EntityCreatePageController::parentContext()` (nuevo) resuelve esos tres
parámetros contra el `EntityMeta` del padre, confirma con un `find()`
normal que el actor puede LEER el padre (nunca requiere que pueda
editarlo - la única ACL que importa sigue siendo Create sobre el hijo,
igual que "asociar un existente" ya hacía en docs/47) y encuentra el
campo FK del hijo que apunta a él (`reciprocalFkField()`, duplicado
nullable de `EntityRelationAttachController::reciprocalFkField()`). Ese
campo llega bloqueado en el formulario (`EntityFormField::$locked`/
`EntityFormFields::build(lockedFields:)`, nuevo - a diferencia de un
campo no-editable, sigue viajando en el POST vía input oculto) y el
propio controlador FUERZA su valor en el POST pisando lo que llegue del
cliente, para que manipular ese input desde las devtools nunca sirva
para asociar el hijo a un padre distinto del que la request ya validó.
Un alta exitosa hace que la página DE ADENTRO del iframe redirija
`window.top` al detalle del padre (`entity/_embedded_create_success.html.twig`
nuevo) - el modal se cierra solo con la página entera ya actualizada, sin
`postMessage` ni polling; un error de validación se re-renderiza dentro
del propio iframe, igual que un alta normal. Verificado con
`php -l`/`node --check` y barrido Regla 14. Documentado en docs/63.

También implementado (bug fix): Cristian, verbatim, tras usar la
funcionalidad en vivo: "Al intentar crear un registro de la entidad
SimulacionCredito y el campo gastoAdministrativo no está en el layout,
aparece el error... Este campo no es obligatorio, por lo que no debería
dar este error si no está en el layout. Revisa si esto no es un bug
general." Lo era: cualquier fórmula (no solo "Campo tipo Moneda", B036)
que mencione un campo NO requerido ausente del layout de alta reventaba,
y solo al crear (nunca al editar). Root cause en
`DataAccess::logicalRecordFrom()`: solo agregaba una clave al `$record`
que ve la fórmula cuando la columna física ya estaba presente en
`$columns` - en `create()`, `$columns` lo arma `RowMapper::toColumns()`
únicamente a partir de lo que el cliente mandó, así que un campo opcional
fuera del layout (`EntityFormFields` nunca pone su `<input>`) terminaba
faltando del todo en `$record`, y `Symfony\ExpressionLanguage` no trata
una variable ausente como null - revienta. En `update()` esto nunca podía
pasar: ahí `$recordSource` es la fila existente completa más los cambios,
así que toda columna ya está presente (aunque sea en null). Corregido
para que `create()` tenga la misma garantía: cada campo de la entidad
aparece siempre en `$record`, con null como valor por defecto en vez de
faltar del todo. Test nuevo en `SchemaSynchronizerTest`
(`test_add_currency_field_saves_cleanly_when_the_amount_field_itself_is_absent_from_the_payload`,
`create('Factura', [], $camila)` sin la clave `monto` en absoluto).
Verificado con `php -l` y barrido Regla 14.

También implementado (B041, docs/64): Cristian, verbatim: "Sigamos con
el layout de las entidades: En la administración de entidades, cambia el
comportamiento del botón layout por un menú que despliega las opciones
(actualmente layout/detail, layout/list). Agrega otra configuración para
layout/smallList. Esta es la que se muestra en la vista de la entidad
Padre. Agrega otra configuración para layout/smallDetail. Esta es la que
se muestra en la vista de la entidad Padre en el modal para crear o
editar". El hub de Layout (B040, docs/56) se eliminó del todo - el botón
"Layout" pasa a ser un dropdown Tabler con cuatro opciones, cada una
directo a su pantalla. `layout/smallList` (tabla nueva
`xplaya_entity_small_list_layout`) reemplaza el `listFields[0]` que
`EntityDetailPageController::relatedSections()` usaba como única columna
de la tabla de registros relacionados por columnas configurables de
verdad. `layout/smallDetail` (tabla nueva
`xplaya_entity_small_detail_layout`) alimenta el formulario COMPACTO que
usan tanto el modal "Nuevo {hijo}" (B037, ya existía) como un modal
"Editar" que no existía en absoluto y se construyó de cero
(`EntityEditPageController::parentContext()`, misma validación que el
alta más una verificación extra: que el hijo en efecto pertenezca a ese
padre). Default automático cuando nada de esto está configurado, pedido
de Cristian verbatim: "Por defecto usar campos name y description" -
`EntityMeta::DEFAULT_SMALL_FIELDS`, mismo mecanismo que ya regía para
`DEFAULT_SEARCH_FIELDS` (B030) del cuadro de búsqueda. Verificado con
`php -l` y barrido Regla 14. Documentado en docs/64.

Fix reportado en vivo, justo después de B041: el contenedor no compilaba -
`ConnectionIsolationPass.php` rechazaba `PdoSmallListLayoutGateway` por
recibir `xplaya.pdo` sin estar en `ALLOWED`. Se me había pasado agregar los
dos gateways nuevos de B041 a esa lista (mirroring de
`PdoLayoutGateway`/`PdoListLayoutGateway`, correcto en el diseño, incompleto
en el cableado) - `php -l` solo valida sintaxis, no corre los compiler pass
de Symfony, así que no lo detectó antes de que Cristian lo topara al
arrancar de verdad. Corregido agregando
`PdoSmallListLayoutGateway`/`PdoSmallDetailLayoutGateway` a `ALLOWED`, misma
justificación de bootstrapping que sus pares.

También implementado (B042): Cristian notó el sistema lento "hace un par
de cambios atrás" y preguntó por las capas de caché disponibles en
Symfony, en particular para datos estáticos como los layouts. El
diagnóstico encontró que `CompositeEntityMetaProvider::all()` - el
catálogo completo de esquema (campos, relaciones, fórmulas, los cuatro
layouts) - se reconstruye desde cero en CADA request, nunca entre
requests: 1 consulta por `findAll()` de formulas/relaciones/cada uno de
los cuatro layouts, más un N+1 real en `DbEntityMetaProvider::all()`
(`findReadyFields()` una vez POR ENTIDAD DE NEGOCIO). B041 en particular
sumó dos `findAll()` incondicionales más a ese pipeline (`smallList`/
`smallDetail`), agravando el problema que Cristian reportó. Como esto es
puro catálogo de esquema - nunca datos de fila, nunca dependiente del
actor (la ACL se aplica después, en `DataAccess`/`FieldSecurity`) - y
`SchemaSynchronizer` ya converge las 15+ escrituras que pueden cambiarlo
en un único método (`EntityMetaProviderInterface::invalidate()`), la
solución fue envolver `all()` en `cache.app`
(`Symfony\Contracts\Cache\CacheInterface`, filesystem adapter explícito
en `framework.yaml`) bajo una sola clave (`xplaya.entity_meta`), e
invalidarla en el mismo `invalidate()` de siempre - sin ningún gancho
nuevo que instrumentar. Deliberadamente fuera de esta caché: cualquier
lectura de negocio vía `DataAccess::find()`/`relate()`, que sigue yendo
siempre a MariaDB. Test nuevo con un gateway contador
(`test_a_second_provider_sharing_the_same_cache_pool_does_not_repeat_the_query`)
prueba que una segunda instancia que comparte el mismo pool no repite la
consulta, y que `invalidate()` sí la fuerza de nuevo. Verificado con
`php -l`, barrido Regla 14, y validación de sintaxis YAML de
`services.yaml`/`framework.yaml`. Sin commitear, a la espera de que
Cristian confirme en su entorno real (no hay forma de correr PHPUnit ni
arrancar el kernel de Symfony desde este lado del puente al dispositivo). Documentado en docs/65.

También implementado (B035, docs/68): Cristian, verbatim, retomando B035
(docs/42, ESTADO.md): "Volvamos a los campos de entidades. En relación a
UX estos deben soportar todo tipo de dato. Ya he explicado algunos casos
para campos tipo link, ver ESTADO.md:B035, docs/42. Implementar lo que
está pendiente según lo indicado en esos documentos. Amplía también la
opción de agregar la opción de patrones de validación para campos tipo
string o text. Para validar formato de ingreso por parte de usuario,
usando regex. El manejo de campos debe ser escalable. En el futuro puede
soportar otros tipos de campos que por ejemplo, en el modo ver detalle un
campo tipo Link:video se visualice como reproductor html5" — dos ejes
ortogonales nuevos sobre `FieldFormat::String`, más una demostración
explícita de que el diseño escala. (1) **Renombre a "Link" con
plantillas**: `FieldFormat::Url` pasa a `FieldFormat::Link` (mismo valor
de storage `'url'`, cero migración de datos) y gana un segundo eje,
`LinkTemplate` (`Mailto`/`Tel`/`Url`/`Whatsapp`), obligatorio para todo
Link NUEVO — `Admin\SchemaSynchronizer::addField()` lo exige, y a la
inversa rechaza la plantilla en cualquier `$format` que no sea Link. El
administrador ve una única entrada "Link" en "Tipo" (nunca dos selects
dependientes: Cristian ya había rechazado ese patrón en docs/42 - "Esto de
seleccionar texto corto y luego formato esperado no es cómodo") con un
"Plantilla" condicional que aparece solo al elegir Link.
`Access\RowMapper::assertFormat()` valida según la plantilla elegida (URL
con esquema explícito, correo, o el mismo regex permisivo que ya usaba
Teléfono para Tel/Whatsapp), `Http\EntityFormFields` resuelve el widget
(`email`/`tel`/`url`) con el mismo criterio de siempre, y el detalle arma
el link real (`mailto:`/`tel:`/`https://wa.me/`+número limpio vía un
`|replace` de Twig, sin extensión nueva) además del `href` normal para
Url. Una fila Link sembrada ANTES de esta ronda (sin `linkTemplate`) se
trata en todos los consumidores como `LinkTemplate::Url` - el
comportamiento que ya tenía bajo el nombre "Web". (2) **Patrón de
validación (regex) para String/Text**: eje totalmente independiente del
anterior (un campo puede tener los dos a la vez, o el patrón solo, sin
ningún `$format`) - `FieldDefinition::$validationPattern` (string sin
delimitadores, al final del constructor, mismo motivo posicional que
`$linkTemplate`/`$enumSourceEntity`/`$computed`), validado en `addField()`
para que COMPILE como regex antes de guardarse (máximo 255 caracteres,
delimitador `#`, modificador `u` para que un valor con tildes/ñ no
necesite pedirlo el propio patrón) y aplicado por
`Access\RowMapper::assertPattern()` en cada guardado - mensaje de error
deliberadamente sin citar el patrón crudo. (3) **Escalabilidad
demostrada, no solo prometida**: Cristian pidió explícitamente que el
manejo de campos "sea escalable", citando como ejemplo un hipotético
"Link:video" (reproductor HTML5 en el detalle) - no se implementó (no fue
un pedido concreto, solo el patrón de extensión), pero `LinkTemplate`
documenta en su propio docblock, sin código, exactamente qué tocaría
agregar un caso nuevo: los mismos cuatro lugares que ya distinguen
Mailto/Tel/Url/Whatsapp (`RowMapper::assertFormat()`, `EntityFormFields`,
`EntityDetailPageController::fieldFormats()`,
`SchemaAddFieldPageController::LINK_TEMPLATE_LABELS`), ninguno nuevo.
**Requiere `ALTER TABLE` manual en tu base real** - `link_template
VARCHAR(20) NULL`/`validation_pattern VARCHAR(255) NULL` en
`xplaya_field_definition`, el SQL exacto está en
`database/migraciones/68-link-y-patron-de-validacion.sql` (regla 15);
`database/schema.sql` ya refleja la forma final para una instalación
nueva. Tests nuevos: `backend/tests/Unit/Access/RowMapperTest.php` (PHP
puro, sin base - no existía ningún test de `RowMapper` antes de esta
ronda - cubre las cuatro `LinkTemplate` válidas/inválidas, el patrón solo,
los dos combinados, y que vacío/null nunca se valida) y en
`SchemaSynchronizerTest` (linkTemplate sin format Link se rechaza y
viceversa, un patrón sobre un tipo que no es String/Text se rechaza, un
regex que no compila se rechaza, límite de 255 caracteres, round-trip de
los dos ejes vía `EntityMetaProviderInterface`, y el rechazo llega también
por el camino real de `DataAccess::create()`). Verificado con
`php -l`/`node --check` y barrido Regla 14 (dos citas internas a
`docs/NN` encontradas y sacadas del docblock de `LinkTemplate.php`; la
del propio `.sql` se dejó, sigue la misma convención universal que ya usa
`database/migraciones/*.sql`). Documentado en docs/68. Falta `phpunit`
real (`vendor/bin/phpunit --filter RowMapperTest` no necesita MariaDB, el
resto de los tests nuevos sí) y que confirmes en el navegador: un campo
Link con cada plantilla (Mailto/Tel/Url/WhatsApp) valida y muestra el
link correcto en el detalle, y un campo con patrón de validación rechaza
un valor que no matchea.

También implementado (B044, docs/69): Cristian, verbatim, siguiendo con
los campos: "Siguiendo con los campos, agrega la opción para añadir
opcionalmente texto de ayuda en el campo, en el cual si el administrador
completa el campo 'texto de ayuda' en la configuración del campo de la
entidad, aparece en el frontend en el campo un ícono (tipo '?') en donde
el usuario podría hacer click para poder ver el texto en ese contexto".
`FieldDefinition::$helpText` (`?string`, al final del constructor, mismo
motivo posicional que `$linkTemplate`/`$validationPattern` de B035) — a
diferencia de esos dos ejes, **sin ninguna restricción de `FieldType`**:
tiene sentido en cualquier campo (`Bool`, `DateTime`, `Enum`, no solo
texto), así que `Admin/SchemaSynchronizer.php::addField()` no le aplica
ningún chequeo de tipo, solo un largo máximo de 500 caracteres (mismo
criterio de "rechazar antes de tocar la base" que ya usa
`$validationPattern`). Columna nueva `help_text VARCHAR(500) NULL` en
`xplaya_field_definition` (`database/migraciones/69-texto-de-ayuda-para-campos.sql`,
`database/schema.sql` actualizado). A diferencia de
`$linkTemplate`/`$validationPattern` (regla 11, congelados para siempre
tras crear el campo), el texto de ayuda **sí se puede editar después**:
es metadata puramente cosmética sin ninguna implicancia de esquema/datos,
así que `field_edit.html.twig` ("Editar campo") lo ofrece como un campo
más y `Admin/SchemaSynchronizer.php::editField()` lo persiste vía
`SchemaGatewayInterface::updateFieldDefinition()`, igual que "Dato
personal"/"Valor por defecto" — el formulario de edición siempre manda el
texto completo (nunca un patch parcial), así que dejarlo vacío borra el
texto de ayuda existente. En el formulario de un registro
(`Http/EntityFormFields.php::build()`/`EntityFormField::$helpText`,
`entity/_form_fields.html.twig`) aparece un ícono "?" (`ti-help-circle`)
al lado de la etiqueta en los CINCO lugares donde esa plantilla pinta una
etiqueta (input genérico, checkbox, select de solo lectura, picker de
relación, y su variante bloqueada de B037) — vía una macro Twig reusada
(`_self.help_icon(field)`) en vez de repetir el mismo bloque cinco veces.
Al hacer click se abre un popover de Bootstrap (`trigger="click"`) con el
texto; Bootstrap NO auto-inicializa Popover a partir del
`data-bs-toggle` solo (a diferencia de dropdown/modal/tab, que sí tienen
su propia `data-api`), así que la instanciación y el cierre al hacer
click afuera viven en `backend/assets/app.js`. Alcance deliberado: solo
el formulario de alta/edición de un registro (lo que pidió Cristian),
`entity/detail.html.twig` no se tocó — y `Access/RowMapper.php` tampoco,
el texto de ayuda no participa de ninguna validación de guardado.
Verificado con `php -l`/`node --check` y barrido Regla 14 (limpio). Tests
nuevos en `SchemaSynchronizerTest` (persistencia, edición, largo máximo,
que aplica a un tipo no-texto). Documentado en docs/69. Falta `phpunit`
real (necesita MariaDB, no hay forma de arrancar el kernel de Symfony
desde este lado del puente) y que confirmes en el navegador: un campo de
cualquier tipo con "Texto de ayuda" muestra el ícono "?" en el
formulario, el click abre el popover con el texto, y un click afuera lo
cierra.

También implementado (B045, docs/70): Cristian, verbatim, sobre las
opciones de tipo de campo de entidad: "Veo que en las opciones de tipo de
campo de entidad solo está el campo fecha y hora... en desarrollos
anteriores he tenido que implementar diferente tipos de formatos para
fecha, casos como: Fecha / Fecha y hora / Hora / Fecha, solo mes y año.
No creo que la mejor opción sea crear un campo para cada caso. Estoy
pensando en usar el patrón que usamos para link, un campo fecha con
configuración de formato. Analiza esto antes de tomar una decisión de
implementación." Se le presentó el análisis (`FieldFormat`/`LinkTemplate`
al estilo B035 solo sirve cuando todas las variantes comparten el MISMO
almacenamiento físico; Fecha/Hora/FechaHora no lo comparten — una es
`DATE`, otra `TIME`, otra `DATETIME`) y eligió, vía pregunta de opción
múltiple, "FieldType nuevos por tipo (recomendado)": `FieldType::Date` y
`FieldType::Time` reales, con columna SQL propia (`DATE`/`TIME`) vía
`SchemaGateway::sqlTypeFor()`, en vez de reusar el patrón
`DateTime`+formato-overlay que él mismo había propuesto. El caso "Fecha,
solo mes y año" SÍ reusa el patrón estilo `FieldFormat` porque ambas
variantes comparten la misma columna `DATE`: `Access/Meta/
DatePrecision.php` (`Full`/`MonthYear`), `FieldDefinition::$datePrecision`
(al final del constructor, mismo motivo posicional que
`$linkTemplate`/`$helpText`) — a diferencia de `$helpText`, congelado
para siempre tras crear el campo (regla 11, mismo criterio que
`$linkTemplate`/`$validationPattern`: no hay pantalla de edición que lo
exponga).

Antes de arrancar, se le preguntó además si sumar formato de
visualización (hoy NINGÚN campo de fecha, ni el `DateTime` ya existente,
tenía uno propio — se mostraba el string crudo de la base en listados y
detalle) y Cristian respondió: "Incluir formato de visualización el cual
debe ser definido en admin/settings" — esto amplió el alcance a un
ajuste GLOBAL (no por campo), aplicado a TODOS los campos
Fecha/Hora/FechaHora de TODA entidad, incluidos los hardcodeados de antes
de esta ronda (ej. `TaskDefinition::$dateEnd`). `Access/Meta/
DateDisplayFormat.php` (Dmy/Mdy/Ymd, con `render()`/`renderMonthYear()`)
y `Access/Meta/TimeDisplayFormat.php` (H24/H12) — ambos con la misma
garantía que ya usa `LinkTemplate`: nunca revientan ante un valor que no
calza el formato esperado, lo devuelven tal cual llegó (verificado con
scripts standalone `php -r` sin framework, que de hecho encontraron y
corrigieron un bug real de regex-vs-`explode()`, ver más abajo). Sumado
a `xplaya_system_setting` (patrón singleton-row de B036: una fila, una
columna por ajuste, nunca una bolsa clave/valor genérica) vía
`SystemSettingGatewayInterface::find/saveDateFormat()`/`find/
saveTimeFormat()`, `Admin/SystemSettingsAdministrator::get/setDateFormat()`/
`get/setTimeFormat()`, expuesto en una tarjeta nueva "Formato de fecha y
hora" en `/admin/settings` (`SystemSettingsPageController`,
`admin/settings/index.html.twig`) — default `Ymd`/`H24` cuando no está
configurado.

`EntityListPageController`/`EntityDetailPageController` ganan
`dateDisplayValues()`/`formatDateValue()`/`formatDateTimeValue()`
(duplicado a propósito entre ambos controllers, mismo criterio que ya
usan `fieldFormats()`/`enumLabels()`), resuelven CUALQUIER campo
`Date`/`Time`/`DateTime` de la entidad (deduplicado por valor único entre
filas en el listado, igual que `enumLabels`/`relationLabels`) y
`entity/list.html.twig`/`entity/detail.html.twig` lo aplican en la cadena
de resolución de celda existente. El formulario de alta/edición usa
`<input type="date">`/`type="month">`/`type="time">` nativos de HTML5
(`Http/EntityFormFields.php::build()`, `entity/_form_fields.html.twig`):
`type="month"` requiere recortar el día al armar el value (`YYYY-MM-DD` →
`YYYY-MM`) y volver a agregarlo (`-01`) al recibir el POST
(`Entity{Create,Edit}PageController::payloadFromForm()`), porque la
columna sigue siendo un `DATE` completo. `Access/DataPrivacy::
anonymizedValueFor()` gana casos explícitos para `Date`/`Time`
(`1970-01-01`/`00:00:00`) — sin esto habría caído en el `default`
genérico (placeholder de texto) contra una columna `DATE`/`TIME` real NOT
NULL, un "trap" silencioso detectado y corregido antes de tocar la base
de Cristian.

Alcance deliberado, documentado en docs/70 "Qué NO se tocó":
`Access/RowMapper.php::cast()` no cambia (el `default` ya pasa
Fecha/Hora tal cual), el formulario de alta/edición nunca aplica formato
de visualización (solo listado/detalle), el panel de registros
relacionados (mini-tablas de B041) no resuelve `dateDisplayValues` (gap
preexistente, fuera de alcance), y `Command/AddFieldCommand.php` sigue
sin soporte de `datePrecision` (un campo Fecha creado por CLI usa `Full`
por default).

Dos bugs reales encontrados y corregidos por verificación propia, antes
de que Cristian los viera: (1) `DateDisplayFormat::render()`/
`renderMonthYear()` usaban `explode('-', $iso)` + `count($parts)` para
detectar un valor válido — un string basura con dos guiones
("not-a-date") pasaba el chequeo y se reordenaba en algo sin sentido en
vez de devolverse tal cual; corregido a `preg_match` anclado. (2)
`/admin/settings` tiene un `<form>` por tarjeta, todos apuntan al mismo
controller que lee TODOS los ajustes de cada POST sin condicionar — la
tarjeta nueva de fecha/hora, sin campos ocultos, hubiera borrado
silenciosamente "Moneda base" al guardarse (y viceversa); corregido con
inputs `hidden` cruzados en ambos formularios.

Migración
`database/migraciones/70-fecha-hora-y-formato-de-visualizacion.sql`
(regla 15: mismo número/nombre que docs/70) agrega `date_precision` a
`xplaya_field_definition` y `date_format`/`time_format` a
`xplaya_system_setting`; `database/schema.sql` ya refleja la forma final
para una instalación nueva. Verificado con `php -l` (los ~22 archivos PHP
tocados/nuevos) y barrido Regla 14 (limpio) — no `phpunit` real (necesita
MariaDB, no hay forma de arrancar el kernel de Symfony desde este lado
del puente). Tests nuevos: 7 en `SchemaSynchronizerTest` (columna real
Date/Time, precisión default/explícita, rechazo de `datePrecision` en un
campo no-Fecha, round-trip completo, cambio de tipo Fecha→Texto) y 6 en
`SystemSettingsTest` (default sin configurar, persistencia, limpiar con
null/vacío vuelve al default, formato desconocido se rechaza para
fecha/hora, guardar fecha no borra la moneda base). Documentado en
docs/70. Falta que corras la migración, corras
`SchemaSynchronizerTest`/`SystemSettingsTest` completos (necesitan
MariaDB), y confirmes en el navegador: crear un campo Fecha con "Solo mes
y año", crear un campo Hora, configurar un formato de fecha/hora en
`/admin/settings` y ver que se aplique en listado y detalle de un campo
existente (ej. `TaskDefinition::$dateEnd`) y de los nuevos.

También implementado (B046, docs/71): investigando un reporte de
Cristian ("al agregarle un emoji 🔥 a la etiqueta de un valor de Lista,
se borra al guardar") se llegó a la conclusión de que la base de datos
nunca recibía el emoji (confirmado con consultas SQL directas: charset
`utf8mb4` de punta a punta, `STRICT_TRANS_TABLES` activo, y el hex
guardado era literalmente solo el de "Caliente", sin ningún rastro del
emoji) — Cristian mismo encontró la causa real antes de seguir
investigando la capa HTTP: la pantalla "Valores" tenía TRES botones
"Guardar" distintos (uno por fila ya cargada, uno para "Agregar valor",
uno para "Origen de las opciones") y había tocado el equivocado. En vez
de solo señalar el error, propuso una redistribución del formulario con
un único "Guardar" para todo el bloque "Valores".

`Admin/SchemaSynchronizer::saveEnumValues()` nuevo: guarda en un solo
golpe TODAS las etiquetas editadas de las filas ya cargadas más,
opcionalmente, un valor nuevo — valida TODO antes de escribir nada (si
cualquier etiqueta queda vacía, o el valor nuevo es inválido/duplicado,
no se escribe NADA, ni siquiera lo que sí estaba bien) y solo escribe
las etiquetas que realmente CAMBIARON respecto a lo que ya había (mismo
criterio de "diff real" que ya usa
`Http\EntityFormFields::onlyActualChanges()`), para no pisar
`modified_at` de una fila que el administrador ni tocó. Reusa
`addEnumValue()` para el INSERT del valor nuevo en vez de duplicar su
lógica. `renameEnumValueLabel()` (el método viejo, uno a la vez) NO se
borró — sigue siendo una API válida y la sigue ejercitando
`FieldEnumValueTest`, solo que la UI ya no la llama directamente.
`Http/Controller/SchemaFieldEnumValueEditController` (el controlador
viejo de "editar una fila") SÍ se borró, junto con su registro en
`services.yaml` — ya no lo llamaba nada.

El problema de HTML que esto obliga a resolver: "Borrar" tiene que
seguir siendo su propio botón/controlador
(`SchemaFieldEnumValueDeleteController`, sin cambios en sí mismo), pero
HTML no permite un `<form>` anidado dentro de otro, y ahora toda la
tabla de valores vive dentro del único `<form>` de "Guardar". Solución:
mismo patrón que las acciones masivas del listado genérico (B031/B033) —
cada botón "Borrar" lleva su propio `formaction` (al controlador de
borrado) y su propio `name="_csrf_token" value="..."` en vez de un
`<input type="hidden">` compartido, más `formnovalidate` para que
borrar una fila no dispare la validación HTML5 `required` de las
etiquetas de las demás. Cada `<input>` de etiqueta lleva además
`onkeydown` para bloquear el Enter — sin esto, Enter dispararía la
sumisión implícita del formulario usando el PRIMER botón `submit` en
el DOM, que es el "Borrar" de la primera fila, no lo que el
administrador querría. Alcance deliberado: "Origen de las opciones" no
se tocó (sigue con su propio formulario), y no hay ningún cambio de
esquema — esto es puramente UX/arquitectura de la pantalla. Tests
nuevos en `FieldEnumValueTest` (guardado de varias etiquetas a la vez,
guardar + agregar en la misma llamada, una etiqueta sin cambios no
dispara UPDATE, una etiqueta vacía o un valor duplicado rechazan TODO
el lote sin escritura parcial, un id de otro campo se rechaza, un campo
deprecated rechaza el guardado). Verificado con `php -l` y barrido de
llaves Twig. Documentado en docs/71. Falta que confirmes en el
navegador: editar varias etiquetas (incluido un emoji) y agregar un
valor nuevo con un solo click en "Guardar", que una etiqueta vacía
rechace sin perder lo tipeado en las demás filas, y que "Borrar" siga
funcionando igual que antes.

También implementado (B048, docs/72): pedido de Cristian — "los botones
como #create-child-modal, #attach-modal ... son opcionales según
contexto del proceso y relación padre-hijo. Agrega a layout/small-list
la opción de mostrar/ocultar estos botones". Consultado sobre la
granularidad (por relación específica vs. por entidad hija global),
contestó que quería LAS DOS: un default GLOBAL en layout/small-list
("el primer caso de uso que se usaría") más "un apartado aparte de la
entidad" para pisarlo relación por relación — inspirado en el Layout
Manager de EspoCRM, aclarando que el "por equipo" que ese enlace
también resuelve queda para una iteración futura, sin tocar nada de
eso en esta ronda.

`xplaya_entity_small_list_layout` (B041) gana dos columnas,
`show_create_button`/`show_attach_button` (`NULL` = sin definir, mostrado
por default), expuestas en `Access\Meta\Layout` como
`$smallListShowCreateButton`/`$smallListShowAttachButton` y editables
como dos checkboxes nuevos en la pantalla "Lista compacta"
(`layout/small-list`) — su formulario de "Restablecer" ahora lleva
hidden inputs replicando el estado de esos checkboxes, para no
apagarlos de paso al resetear solo las columnas. Tabla nueva
`xplaya_relation_button_layout` (clave `parent_entity`+`relation_name`,
sin FK — mismo motivo que la de arriba, alcanzar por igual una relación
de código y una del Entity Manager) guarda la excepción puntual;
`NULL` en ambos flags de una relación nunca se persiste, se borra la
fila (`PdoRelationButtonLayoutGateway::saveAll()`). Pantalla nueva
"Botones de relaciones" (`/admin/schema/entities/{entity}/layout/
relations`, un `<li>` más del dropdown "Layout" de la entidad PADRE,
tal como ese mismo comentario ya anticipaba desde B041) — un `<select>`
de tres estados (Heredar/Mostrar/Ocultar) por botón y por relación
elegible, un solo "Guardar" para todas a la vez
(`Admin\SchemaSynchronizer::setRelationButtonLayout()`, valida que el
payload cubra exactamente las relaciones elegibles, ni una de más ni
una de menos, mismo criterio "todo o nada" que B046).

`Access\Meta\RelationDefinition` gana `$showCreateButton`/
`$showAttachButton` (`?bool`) y dos métodos puros,
`effectiveShowCreateButton()`/`effectiveShowAttachButton()`, que
devuelven la excepción propia o el default que les pasan —
`EntityDetailPageController::relatedSections()` arma ese default desde
`$targetMeta->layout` (la entidad HIJA) y expone
`showCreateButton`/`showAttachButton` ya resueltos a la plantilla.
`entity/detail.html.twig` combina `showCreateButton` con
`canCreateChild` (el permiso real sigue mandando) y usa
`showAttachButton` como ÚNICA condición del botón de attach, que antes
no tenía ninguna — ni el botón ni su modal se pintan si está en
"Ocultar". Deliberadamente no es control de seguridad, solo UX: el
enforcement real de permisos no cambió en nada. Tests nuevos en
`RelationDefinitionTest` (PHP puro) y `SchemaSynchronizerTest`
(validación de `setRelationButtonLayout()`, reflejo en `EntityMeta`,
volver a "heredar" borra la fila). Corrección tras el primer intento de
Cristian de compilar el contenedor: `PdoRelationButtonLayoutGateway`
faltaba en `DependencyInjection\CompilerPass\ConnectionIsolationPass::
ALLOWED` (recibe `xplaya.pdo` directo, igual que
`PdoSmallListLayoutGateway` — mismo ciclo de bootstrapping, misma
justificación). Documentado en docs/72. Falta que corras la migración
72, `SchemaSynchronizerTest` completo, y confirmes en el navegador el
default global en layout/small-list y la excepción puntual en "Botones
de relaciones".

También implementado (B015, docs/73): "Continúa con B015" — el
backlog nombraba 6 permisos globales sin aplicar (`user`, `export`,
`massUpdate`, `groupEmailAccount`, `followerManagement`, `message`),
ninguno con función propia que gobernar todavía (se descartó
puntualmente que B031/B033 ya satisficieran `massUpdate`: sus
acciones masivas reusan ACL fila por fila de `DataAccess::update()`/
`delete()`, nunca una escritura masiva privilegiada). Presentada la
elección a Cristian entre construir Exportar, Actualización masiva
genérica, otro de los seis, o dejarlo en backlog, eligió **Exportar
registros**.

`Http\Controller\EntityExportController` nuevo (`GET /entities/
{type}/export`): mismo `DataAccess::list()`, misma búsqueda ('q') y
mismas columnas (`layout/list`) que `EntityListPageController` ya usa
para la pantalla — sin su límite de página (`MAX_LIMIT`), recorrido en
lotes de 500 filas hacia un `StreamedResponse`/`fputcsv()`, para no
traer una tabla completa a memoria de una consulta. Duplica a
propósito (mismo criterio de siempre entre "vistas" del módulo
`Http\Controller`) los cuatro métodos de resolución de etiqueta que
`EntityListPageController` ya tenía — `enumLabels`/`enumSourceLabels`/
`relationLabels`/`dateDisplayValues` — recalculando los tres últimos
POR LOTE porque deduplican por valor único dentro de las filas que
reciben; no duplica `fieldFormats()` (teléfono/email/url) porque en
CSV no hay links, el texto de la celda es el mismo con o sin formato.
CSV con BOM UTF-8 y separador `;` (Excel en configuración regional
español/latinoamericana usa la coma como separador decimal).

El único permiso nuevo aplicado es `GlobalPermission::Export`
(`isEnforced()` pasa a `true`) — chequeado con el mismo patrón que
`EntityCreatePageController::applyUserExtras()` ya usa para
`ROLE_ADMIN`: `Symfony\...\Security\Core\Exception\
AccessDeniedException` (la de Symfony), 403 automático sin listener.
`EntityListPageController` gana `canExport` (misma pregunta,
duplicada a propósito, que el propio controlador de exportación
vuelve a hacer al servir el archivo) y `entity/list.html.twig` un
botón "Exportar" en `page_actions`, junto a "Nuevo", que conserva la
búsqueda activa. Sin migración nueva — el permiso y
`role_permission_global` ya existían, declarados sin aplicar desde el
diseño original del catálogo (docs/09). A propósito el seed NO le da
`export` a ningún rol, ni Administrator: sumar esa fila rompía dos
tests existentes de `GlobalPermissionTest` (uno fija que Administrator
no tiene `export` declarado en absoluto; el otro inserta su propia fila
`role-admin`/`export` y esperaría chocar con la clave única
`uq_role_permission_global` si el seed ya la tuviera) — activarlo por
rol es una acción de configuración de Cristian desde
`/admin/permissions/roles/{role}`, no algo que este cambio deba decidir.
Documentado en docs/09 (tabla "Aplicado hoy" y nueva sección `export`)
y docs/73. Verificado con `php -l`, balance Twig, barrido Regla 14 y
`git status`. Falta activar `export` para el/los roles que
corresponda, escribir el test de integración (403 sin permiso, CSV
correcto, paginado por lotes sin perder/duplicar filas) contra
`phpunit`/kernel real, y que confirmes en el navegador la descarga.

También implementado (docs/98, fases 0 y 1): **impresión de registros a PDF**
con plantillas por entidad (varias por entidad, cada una con cabecera, cuerpo y
pie, papel/orientación, logo propio). Twig en sandbox cerrado (solo `for`/`if`/
`set`, sin funciones, sin `raw`, solo propiedades de `PrintRecord`), Dompdf sin
PHP ni recursos remotos. Los datos salen siempre por `DataAccess` con el actor
que imprime (relaciones únicas o colecciones, tope de profundidad 3 y 500 filas);
formato de números/fechas decidido en cada plantilla, independiente de
`/admin/settings`. Permiso global `print` (aplicado, el seed no se lo da a nadie)
más lectura del registro. Pantallas: `/admin/print-templates` (con panel de
variables y vista previa) y botón "Imprimir" en el detalle. Fase 3 (docs/98,
manual en `docs/manual-impresion.md`): filtro `enPalabras`, total de páginas
(Dompdf no cuenta páginas en CSS: `DompdfRenderer` hace una segunda pasada con
el número ya escrito), aviso de nombres desconocidos al guardar
(`Access/Print/PrintNameChecker.php`), y la operación `definePrintTemplate` de
Setup IA (V18, `Admin/SetupIa/`, sección 5g de `prompt-contexto.md`). Las
colecciones salen en orden de creación. Sin commitear lo de la fase 3.

Fix en vivo aparte (reportado por Cristian probando el CRUD de
`Role`): crear un rol dejando `isSynthetic`/`grantsFullEntityAccess`
SIN tildar tiraba `Incorrect integer value: '' for column
'is_synthetic'`; tildarlo sí guardaba. Causa raíz confirmada leyendo
el propio código de Doctrine DBAL: `RowMapper::toColumns()` entrega un
`bool` PHP correcto, pero `Connection::insert()`/`update()` sin un
array `$types` explícito bindea todo con `ParameterType::STRING`
(`Connection::bindParameters()`) — `(string) false` es `''`, que
MariaDB en modo estricto rechaza para `TINYINT(1) NOT NULL`; `(string)
true` es `'1'`, por eso solo fallaba sin tildar. Fix en
`Infrastructure/Persistence/DbalEntityGateway::insert()`/`update()`:
castea cualquier `bool` de `$columns` a `int` antes de pasarlo a
Doctrine. Es el único punto de escritura del motor genérico al que le
faltaba este cast — los demás gateways de SQL a mano ya lo hacían a
mano antes de `execute()`. Nunca había aparecido antes porque
`Role.isSynthetic`/`grantsFullEntityAccess` son los primeros campos
`Bool` `Standard` donde dejar "No" por defecto al crear es lo normal.

También en vivo, gap real detectado explicando el motor de
permisos: no existía NINGÚN camino (ni UI ni consola) para asignar un
Role a un User — el panel genérico de "registros relacionados" lo
excluye a propósito (`RelationDefinition::$isManaged=false`, B004) y
el mecanismo dedicado que docs/47 daba por hecho ("ya tienen su
propia pantalla, igual que Equipos") nunca se construyó para roles —
`HumanUserGatewayInterface` tenía `replaceUserTeams()` pero ningún
`replaceUserRoles()`. Confirmado con Cristian, se construyó ahora,
mismo patrón que Equipos: `replaceUserRoles()` nuevo (mismo
delete-then-selective-upsert transaccional que `replaceUserTeams()`,
sobre `user_role`), sección "Roles" nueva en
`entity/_user_extra_fields.html.twig` (mismo picker multi-chip,
`data-target-entity="Role"`), escrita desde
`applyUserExtras()` de Create/Edit junto a Equipos, y `userRoles()`
nuevo en `EntityEditPageController` para precargar los chips. Doc
corregido en docs/47 (la afirmación de que `User.roles` "ya tenía su
propia pantalla" no era cierta).

"Continúa con B005" (docs/74): el backlog lo tenía anotado como
"`Uno a Uno` y self-relations" — como son dos features independientes
se le presentaron a Cristian por separado y eligió **self-relations
primero**. `Admin\SchemaSynchronizer::createRelation()`/
`createManyToManyRelation()` ya no rechazan una self-relation ni una
segunda relación entre el mismo par (los dos chequeos que lo impedían,
"el caso simple primero" de docs/20, se sacaron); se agregó un guarda
nuevo y específico: los dos nombres de una self-relation no pueden
coincidir (si no, las dos `RelationDefinition` que genera la fila, al
caer sobre la MISMA entidad, se pisarían en silencio —
`EntityMeta::relation()` es una búsqueda lineal por nombre). Antes de
sacar la restricción se investigó todo lo que dependía de ella para no
introducir un bug silencioso, y apareció uno real:
`DataAccess::fkColumnFor()` (la columna FK que `relate()` filtra para
un `HasMany` sin junction) buscaba por tipo+entidad destino, ambiguo en
cuanto una entidad tiene dos self-relations — se corrigió agregando
`RelationDefinition::$counterpartName` (la relación recíproca EXACTA de
la misma fila de `xplaya_relation_definition`), así `relate()` ya no
adivina entre candidatos (mismo motivo llevó a corregir
`CompositeEntityMetaProvider::withRelationButtonOverrides()`, que
reconstruía un `RelationDefinition` sin `$counterpartName` al pisar sus
dos flags de botón, B048). El picker de `searchLabel()`
(`excludingAlreadyRelated()`/`onlyUnassignedTo()`, que solo recibe un
tipo de entidad, nunca el nombre de una relación puntual) se queda con
la búsqueda ambigua de antes pero ahora la rechaza explícitamente
(`fkColumnForType()`) en vez de adivinar, degradando a una búsqueda sin
filtrar — arreglarlo del todo requeriría hacer viajar el nombre de la
relación por la URL/JS del picker, fuera de alcance de esta ronda.
`SchemaSynchronizer::deleteRelation()` cambió de identificar la
relación por PAR de entidades a identificarla por (entidad, nombre) —
el par dejó de ser suficiente una vez que puede haber más de una
relación entre las mismas dos entidades (`RelationGatewayInterface::
findByName()` nuevo, `existsBetween()` eliminado por quedarse sin
ningún llamador). Migración `database/migraciones/73-*.sql` saca el
`UNIQUE KEY uq_relation_definition_pair` de `xplaya_relation_definition`.
Tests nuevos en `SchemaSynchronizerTest` (self-relation permitida,
mismo nombre rechazado, segunda relación entre el mismo par permitida,
borrado por nombre desde cualquiera de los dos lados, y el test de
regresión clave: dos self-relations sobre la misma entidad resuelven
cada una su propia columna FK sin cruzarse) y los dos dobles de
`RelationGatewayInterface` en `CompositeEntityMetaProviderTest`
actualizados a la interfaz nueva. Verificado con `php -l`, barrido
Regla 14 y `git status` — no se pudo correr `phpunit` real desde esta
sesión (sin PHP en el entorno del bridge), así que falta correrlo antes
de dar esto por cerrado, además de la migración 73 contra la base real
y probar en el navegador. `Uno a Uno` (la otra mitad de docs/20 §5)
queda para una ronda aparte, por elección de Cristian.

Siguiendo docs/74, Cristian probó el flujo real en el navegador y
reportó que el desplegable "entidad relacionada" de
`/admin/schema/entities/{Entity}/relations/new` no dejaba elegir la
propia entidad — `SchemaAddRelationPageController` armaba esa lista con
un filtro `$name !== $entity` escrito para la restricción "sin
self-relations" de antes de B005, nunca actualizado. Se sacó el
filtro. Probando el flujo completo apareció además un gap real que el
primer pase de B005 había dado por resuelto sin verificar en el
navegador: la self-relation Muchos a Muchos (`createManyToManyRelation()`)
sigue sin funcionar — `JunctionNaming::columnFor()` deriva el nombre de
columna de la tabla puente del nombre de ENTIDAD, nunca de relación, así
que las dos columnas de una self-relation siempre colisionan
(`articulo_id`/`articulo_id`); el guarda `$columnA === $columnB` (ya
existía) lo rechaza con un mensaje claro, así que no es un bug
silencioso, pero el test que afirmaba lo contrario estaba mal y se
corrigió. Uno a Muchos/Muchos a Uno (lo que docs/74 pedía probar) sí
queda resuelto del todo; Muchos a Muchos consigo misma queda anotado
como deuda técnica en docs/74.

"Bien, vamos con la relación Uno a Uno" (docs/75): la segunda mitad de
B005. Cristian eligió mostrar el lado recíproco como **campo simple,
como BelongsTo** (frente a reusar el panel de "registros relacionados"
que `HasMany`/`ManyToMany` ya tienen). Técnicamente, Uno a Uno es la
MISMA columna FK que Uno a Muchos/Muchos a Uno (mismo `BelongsTo`, mismo
picker, mismo formulario) más una restricción `UNIQUE` encima - lo
único genuinamente nuevo es `RelationType::HasOne` (para que el detalle
sepa que este lado es un campo, no un panel), `SchemaGatewayInterface::
addUniqueKey()` (`ALTER TABLE ... ADD UNIQUE KEY` sobre una columna que
ya existe - no había mecanismo para esto), y `SchemaSynchronizer::
createOneToOneRelation()` (hermano de `createRelation()`: mismos
guardas, más la UNIQUE después de provisionar la columna FK,
`RelationGatewayInterface::insertOneToOne()` con
`relation_type = 'OneToOne'`). `CompositeEntityMetaProvider::buildAll()`
suma una rama para esa fila (lado `many_entity`: `BelongsTo` idéntico a
`ManyToOne`; lado `one_entity`: `HasOne` en vez de `HasMany`, mismo
`$counterpartName`); `DataAccess::relate()` extiende su condición de
`HasMany` sin junction para incluir también `HasOne` - se resuelve
exactamente igual (`relateViaForeignKey()`), la UNIQUE de la base es la
que garantiza a lo sumo un resultado, `relate()` ni se entera. Para
mostrar el campo, `EntityDetailPageController::oneToOneFields()` es
nuevo (no podía reusar `relationLabels()`: un `BelongsTo` lee su valor
de `$row` porque la columna vive en ESTA entidad, un `HasOne` no tiene
columna propia - vive del lado `BelongsTo`, en la OTRA entidad - así
que hace falta una consulta `relate()` con `limit:1`, el mismo patrón
de "una fila con un filtro" que `relatedSections()` ya usa para
`HasMany`/`ManyToMany`); se muestra en una franja fija nueva de
`entity/detail.html.twig`, nunca dentro del layout configurable (que
solo conoce columnas físicas, y `HasOne` no tiene ninguna - mismo
criterio de "no configurable" que ya rige el panel de registros
relacionados). El formulario de alta de relación suma dos direcciones
espejadas (`oneToOneAsMany`/`oneToOneAsOne`, mismo patrón que
`manyToOne`/`oneToMany`). Sin ninguna migración SQL: a diferencia de
self-relations (sacaba un `UNIQUE KEY` global) o Muchos a Muchos (crea
una tabla puente), Uno a Uno no toca el esquema global - cada `UNIQUE`
es una `ALTER TABLE` por relación, disparada al crearla.
`HasOne`/`HasMany` ya eran invisibles para los formularios de
alta/edición sin ningún cambio (solo `BelongsTo` recibe tratamiento
especial ahí) - no hizo falta ningún guarda nuevo para que Uno a Uno no
sea editable desde el lado recíproco. Tests nuevos en
`SchemaSynchronizerTest` (creación, self-relation con nombre repetido
rechazada, restricción UNIQUE verificada contra la base real vía `SHOW
INDEX`, `relate()` resolviendo el lado `HasOne` vacío y con un
registro). Verificado con `php -l`, balance Twig, `node --check` sobre
`app.js`, barrido Regla 14 y `git status` - de nuevo sin poder correr
`phpunit` real desde esta sesión (sin PHP en el entorno del bridge);
falta correrlo, y probar en el navegador.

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
entidad (desde B032, docs/53: UN solo script, corre tanto al crear como
al actualizar - originalmente eran dos, uno por evento), no uno por
campo: cada línea es `campo: expresión`, evaluadas en orden por una
expresión restringida (`Symfony\Component\ExpressionLanguage`, no PHP
libre — se descartó explícitamente por RCE), aplicadas por
`DataAccess::create()`/`update()` antes de escribir. La implementación
real vive en `Infrastructure/Formula/SymfonyFormulaEvaluator` detrás de
`Access/Contract/FormulaEvaluatorInterface` (regla 13: `Access`/`Schema`/
`Admin` no importan Symfony). `related(relationName)` lee una relación
`belongsTo`/`linkParent` con acceso elevado, deliberado y documentado
(mismo tipo de bypass acotado que `DataPrivacy::viewPersonalData()`,
docs/08 §2) — el resultado de un campo calculado no depende de quién
dispara el evento. El script se guarda por entidad en la tabla
`xplaya_entity_formula` (independiente de `field_definition` — alcanza a
cualquier entidad, gestionada o no por el Entity Manager), vía
`SchemaSynchronizer::setEntityFormula()`, configurable desde
`/admin/schema/entities/{entity}/formula`. Requiere
`composer require symfony/expression-language` y el
`CREATE TABLE xplaya_entity_formula` de docs/19 §2.1 en una base ya
existente (con la columna única `formula` de docs/53, no las dos
columnas por evento originales).

También implementado (docs/20): **relaciones administradas entre
entidades** — Entity Manager (docs/17) para relaciones, no solo campos:
Uno a Muchos / Muchos a Uno únicamente (MySQL no distingue las dos, es la
misma columna FK vista desde los dos lados — ver docs/20 §1), sin
self-relations y una sola relación por par de entidades. Guardadas en
`xplaya_relation_definition` (nueva, independiente de
`entity_definition`/`field_definition`, mismo criterio que
`xplaya_entity_formula`), servidas por `CompositeEntityMetaProvider::all()`
junto con las 12 relaciones hardcodeadas de `EntityRegistry`.
`SchemaSynchronizer::createRelation()` reusa el mismo cuerpo DDL-primero
que `addField()` (extraído a `provisionField()`) para crear la columna FK
con `FieldType::Id` — un tipo que `addField()` en su forma pública
rechaza a propósito. El campo FK sigue la convención `{nombreRelación}Id`
que `related()` (docs/19) ya esperaba, así que un script de fórmula lee a
través de una relación creada acá sin ningún cambio al evaluador.
Deliberadamente solo administración: no hay picker ni panel de registros
relacionados en el CRUD (docs/14) todavía — ver docs/20 §5. Requiere el
`CREATE TABLE xplaya_relation_definition` de docs/20 §2 en una base ya
existente.

También implementado (docs/21): **picker y panel de registros
relacionados** — lo que docs/20 §5 dejó pendiente. Un `BelongsTo` se
edita ahora con un campo de selección (`EntityFormFields`, widget
`'relation'`) que abre un modal de búsqueda; un `HasMany` sin tabla de
junction (lo único que produce `createRelation()`, docs/20 §4) muestra en
el detalle una tabla con los registros ya relacionados, un botón para
seleccionar más y "Quitar" por fila. La búsqueda del modal
(`DataAccess::searchLabel()`, `GET /entities/{type}/picker`) es un `LIKE`
angosto sobre `Layout::listFields[0]` — deliberadamente separado del
lenguaje de filtro genérico que docs/12 §6 sigue reservando para después.
`DataAccess::relate()` ahora sí resuelve `HasMany` con `viaTable = null`
(`relateViaForeignKey()`), el hueco que docs/20 §5 dejó anotado. Vincular
o quitar es editar el campo FK del registro destino
(`EntityRelationAttachController`/`EntityRelationDetachController`), no
un mecanismo nuevo — por eso `ManyToMany` (tabla de junction real) queda
fuera de esta ronda, ver docs/21 §5.

También implementado (docs/22): **permisos por defecto al crear una
entidad**. Antes de esta ronda, una entidad nueva (Entity Manager,
docs/17) nacía sin ninguna fila en `role_permission` — "sin establecer
deniega" (docs/09) también aplica ahí, así que ni un usuario `isAdmin`
podía usarla hasta insertar permisos a mano (le pasó a Cristian con la
entidad "pqr"). `Role` tiene ahora un campo `grantsFullEntityAccess`
(bandera explícita, no una convención de id/nombre ni un bypass de
`isAdmin`) — `SchemaSynchronizer::createEntity()` le otorga
create/read/edit/delete='all' a cada rol así marcado, para toda entidad
nueva, vía `DefaultRolePermissionGatewayInterface` (separado de
`PermissionGatewayInterface`, que es de solo lectura para
`ScopeResolver`/`FieldSecurity`). `Role` ya era una entidad de CRUD
genérico completa (docs/14); esta ronda solo le agrega el campo nuevo y
un link en el menú, detrás de `ROLE_ADMIN`. Deliberadamente acotado: sin
pantalla de administración de permisos (matriz por entidad/acción,
excepciones de campo, alta de roles) y sin arreglo retroactivo para
entidades que ya quedaron sin permisos — ver docs/22 §6.

También implementado (docs/23): **campos por defecto al crear una
entidad**. Antes de esta ronda, `createEntity()` provisionaba una tabla
con solo columnas de sistema — sin ningún campo de negocio,
`DbEntityMetaProvider::toMeta()` armaba un `Layout::listFields` vacío, y
el listado de esa entidad no mostraba nada salvo el ícono de "Editar"
(bug real reportado por Cristian). Ahora `createEntity()` provisiona
`name` (`String`, anulable) y `detail` (`Text`, anulable) con la misma
`provisionField()` que ya usan `addField()`/`createRelation()` (docs/20)
— sin tocar `Layout` ni ninguna plantilla, porque `DbEntityMetaProvider`
deriva el layout de los campos de negocio en `field_definition`
dinámicamente. Efecto secundario a tener presente: como ese layout no
distingue "para el listado" de "solo para el detalle", `detail` también
aparece como columna en el listado, no solo en el detalle — ver docs/23
para el porqué y una posible mejora futura. Solo hacia adelante, mismo
criterio que docs/22: una entidad ya creada sin estos campos (como "pqr")
no los recibe retroactivamente.

También implementado (docs/24): **diagrama en "Nueva relación"** — la
misma vista de docs/20, reestructurada para que se lea "entidad A > tipo
de relación < entidad B" en tres columnas, con un ícono central
(`ti-arrows-join`/`ti-arrows-split`, vía un bloque nuevo en `app.js`) que
cambia según el tipo elegido. Puramente visual: ni
`SchemaAddRelationPageController` ni `createRelation()` cambiaron. Se
sacó el texto de ayuda (`form-hint`) que tenía el formulario — y tras un
reporte real (relación Hijo/Padre con `belongsToName`/`hasManyName`
cargados al revés, sin bug de motor de por medio: docs/20 se cumplió al
pie de la letra dados esos inputs) se reemplazó ese hint por
retroalimentación viva: las etiquetas de `belongsToName`/`hasManyName`
ahora muestran el nombre real de la entidad a la que corresponde cada
una, y debajo de `fkColumn` hay un resumen en lenguaje llano
(`#relation-preview`) que se recalcula con cada tecla. La relación ya
creada con nombres invertidos se corrige a mano (mismo patrón que "pqr",
docs/22) — SQL en docs/24.

También implementado (docs/25): el picker de **"Seleccionar registros
relacionados"** (`attach-modal`, docs/21) ahora excluye del resultado los
registros que ya apuntan al registro desde el que se abrió — antes
`searchLabel()` no tenía forma de saberlo y el picker terminaba mostrando
exactamente lo mismo que la tabla de arriba, con nada nuevo para elegir.
`searchLabel()` suma dos parámetros opcionales (`excludeRelatedToType`/
`Id`) que arman una condición extra sobre el mismo `QueryFragment` de scope
(`{columna FK} IS NULL OR {columna FK} != :id`), resuelta con el mismo
`fkColumnFor()` que ya usaba `relate()`; se degrada a una búsqueda sin
filtrar, sin tirar error, si la relación no existe. El picker de selección
única (BelongsTo) no manda estos parámetros — ahí no aplica.

También implementado (docs/26, mismo hilo que docs/25): en el picker
single (BelongsTo) el click en un resultado ya no aplica y cierra el modal
al toque — sólo lo marca como pendiente (fila resaltada, botón
"Relacionar" del nuevo `modal-footer` habilitado); "Cancelar" cierra sin
aplicar nada. "Relacionar" cierra vía `data-bs-dismiss="modal"` (no a mano
con `Modal.getOrCreateInstance().hide()` — eso no cerraba de forma
confiable, encontrado por Cristian probándolo en vivo). En el picker multi
se agregó el switch **"Solo disponibles"**, activado por defecto, que en
vez de excluir sólo lo que ya apunta a ESTE registro (docs/25) excluye
cualquier fila ya asignada a CUALQUIER otro registro de la misma relación
(`DataAccess::searchLabel()` suma `onlyUnassignedTo`) — evita reasignar
sin querer un registro que ya pertenece a otra entidad. En el picker
single, lo que Cristian pedía como "Solo disponibles" resultó ser algo más
simple: que la selección YA puesta en ese campo no vuelva a aparecer en la
lista de resultados (confundía verla de nuevo al buscar otra opción) — un
filtro puramente client-side en `renderResults()` (compara contra
`document.getElementById(singleFor).value`), sin switch ni cambios de
servidor, porque acá nunca hay un motivo legítimo para querer ver la
selección actual entre los resultados de una búsqueda de otro valor.

También implementado (docs/27): etiquetas administrables desde el
navegador e idioma real, en vez del placeholder de docs/04 §7 (JSON por
locale, nunca leído por nada). `xplaya_label` es una entidad más,
definida en código igual que `Role` (`Schema/Definition/
LabelDefinition.php`) — CRUD gratis, sin pantalla propia. Se evaluaron
`symfony/translation` liso (resuelve idioma pero seguiría siendo "editar
un archivo y redesplegar") y `lexik/translation-bundle` (da la pantalla
de administración pero pide Doctrine ORM, que el proyecto no usa en
ningún lado) antes de construir esto. La resolución NO pasa por
`Symfony\Contracts\Translation\TranslatorInterface` a propósito: ese
componente cachea el catálogo compilado a un archivo por locale,
invalidado por mtimes de archivos — una fuente en base de datos no tiene
archivo que rastrear, así que una etiqueta editada desde el navegador
podría no reflejarse sin un `cache:clear` manual, justo lo que este
pedido quería evitar (mismo motivo por el que `SchemaGateway` no cachea
el catálogo de esquema, docs/10 §7). En su lugar, `Access\LabelResolver`
es una interfaz propia, con la misma cadena de fallback que cualquier
i18n (locale pedido → locale default de la instancia → texto humanizado
como último recurso), resuelta por `Infrastructure\Persistence\
PdoLabelGateway` (PDO liso, memoizado por request, mismo patrón que
`PdoPermissionGateway`). `Http\Labels` + la primera `Twig\Extension`
del motor (`Http\Twig\LabelExtension`) exponen `label()` a cualquier
plantilla; `Http\LocaleContext` guarda el idioma activo en sesión,
resuelto por un `GET /locale/{locale}` nuevo, mismo espíritu que el
toggle de tema claro/oscuro pero del lado del servidor. Se migró el
contenido de `Resources/i18n/{es_ES,en_US}/Account.json` (el "worked
example" de docs/04, nunca antes conectado a nada) a filas reales de
`xplaya_label` en `seed_demo.sql` — antes de esto el formulario de
Account mostraba el fallback humanizado puro para cada campo aun con la
instancia en español. Las pantallas de administración de esquema se
conectaron después, ver docs/37.

También implementado (docs/44): **marcar un campo como obligatorio también
desde la edición, con backfill de filas en NULL**. `field_edit.html.twig`
solo dejaba relajar NOT NULL → anulable; el sentido contrario faltaba
porque una fila ya en `NULL` haría fallar (o, peor, MariaDB completaría en
silencio) el `ALTER ... NOT NULL`. `SchemaSynchronizer::editField()` gana
`bool $requireNotNull = false` y, cuando corresponde tensar el campo,
completa primero cada fila vacía con el valor por defecto dado
(`SchemaGatewayInterface::backfillNullColumn()`, un `UPDATE` puntual y
síncrono — nunca el `runBackfillBatch()` async de `changeFieldType()`,
que es para casteo de tipo, no para esto) y recién después corre el
`MODIFY COLUMN`. `editField()` pasa de `void` a `int` (filas
backfilleadas); `SchemaEditFieldPageController` lo usa para un flash
`success` transparente cuando backfillea algo. De cara al formulario esto
es UN SOLO checkbox, "Obligatorio (NOT NULL)" — refleja/cambia el estado
final directamente, nunca dos que se turnan según el estado actual (la
primera versión hacía eso y confundía; el controlador es quien traduce ese
booleano único a `$requireNotNull`/`$relaxToNullable`). Un `Enum`
administrado (docs/43) y un "Texto largo" quedan expresamente afuera del
checkbox: ninguno puede tener un `DEFAULT` con el que un `ALTER ... NOT
NULL` pueda confiar (el Enum porque no pasa por su catálogo, el Texto
largo porque `TEXT` no admite `DEFAULT`) — se mantienen siempre anulables,
igual que ya eran en la creación. **Desde docs/45, ninguna pantalla expone
ya este checkbox** — el motor completo (`backfillNullColumn()`,
`editField()` con `$requireNotNull`) sigue intacto para quien lo llame
directo, pero "Requerido" lo reemplazó de cara al administrador.

También implementado (docs/45): **"Requerido" como regla de NEGOCIO,
separada de `nullable`/`NOT NULL`**. Cristian identificó que atar la
obligatoriedad a la restricción de la columna física (docs/44) choca con
un cambio de política de negocio futuro (`description` pasa a ser
obligatorio, o deja de serlo) sin que la base de datos tenga por qué
enterarse — y pidió que la integridad se resuelva en la capa de Modelo,
para cubrir también la API externa. Dos columnas nuevas en
`field_definition` (`required`, `required_default` — un `ALTER TABLE`
manual pendiente), que viajan por `FieldDefinition` hasta
`RowMapper::toColumns()`: un valor PRESENTE pero vacío en un campo
requerido se completa con `requiredDefault` o rechaza el guardado
(`RequiredFieldMissingException`, mapeada a 422 en la API); un valor
AUSENTE del payload se exige en `create()`
(`enforceMissingRequired: true`) pero nunca en `update()` (mismo criterio
que equipos: no decir nada de un campo debe dejarlo como estaba).
`required_default` es metadata pura — nunca pasa por
`addColumn()`/`modifyColumn()` — así que, a diferencia del `default_value`
ligado al DDL, funciona incluso en "Texto largo" y "Lista", que jamás
podrían tener un `DEFAULT` real de columna. `SchemaSynchronizer::
setFieldRequired()` es la única escritura, sin DDL de por medio;
`field_new.html.twig`/`field_edit.html.twig` reemplazan el viejo checkbox
"Obligatorio (NOT NULL)" por "Requerido" + "Valor de respaldo (opcional)",
sin restricción de tipo, en las dos pantallas por igual. De paso, se
corrigió un gap preexistente en `ApiExceptionListener`: `
InvalidFieldFormatException`/`InvalidEnumValueException` (docs/42, docs/43)
nunca habían llegado a mapearse a 422 para la API externa — ahora sí, las
tres junto con `RequiredFieldMissingException`.

También implementado, sin número de docs propio: **pestañas "Usuario"/
"Sistema" en `/admin/schema/entities`**, Usuario por defecto. Reusa
`SchemaSynchronizer::isCodeDefined()` — el mismo chequeo que ya decide si
"Borrar entidad" tiene sentido — para partir `EntityMetaProviderInterface::
all()` en dos arrays antes de pasarlos a la plantilla; el markup es
`nav-tabs`/`tab-pane` estándar de Tabler (JS nativo de Bootstrap 5, ya
cargado en toda la app vía los `data-bs-toggle` que usa
`_app_layout.html.twig`), sin JS propio ni patrón previo en el proyecto. Una
entidad de código abierta a personalización (`enableCustomization()`) sigue
en "Sistema" — el origen no cambia porque tenga campos agregados encima.

También implementado (docs/46): **Account y Contact convertidas de entidad
de código a entidad de usuario**. Quedaban "en el limbo" desde que existe
`isCodeDefined()`/las pestañas de arriba: tenían tabla y columnas desde el
día uno, pero cero fila en `xplaya_entity_definition` — ni "Sistema" del
todo (`enableCustomization()` nunca se les corrió) ni "Usuario" editable
(sin esa fila, `addField()`/`deleteField()`/`deleteEntity()` las rechazan
con "No entity named ... exists"). `AccountDefinition`/`ContactDefinition`
se borraron y se sacaron de `services.yaml`; `database/schema.sql` §5c
inserta directamente las filas de `entity_definition`/`field_definition`
que hacen exactamente lo que `createEntity()`/`addField()` habrían dejado
si hubieran nacido por ahí — nunca un `ALTER TABLE`, las columnas ya
existen — con el mismo `nullable`/`is_personal_data` que las clases *Definition
ya declaraban. Se insertan ahí (no vía consola) porque `entity_definition`/
`field_definition` para estas dos entidades no dependen de ninguna decisión
que un administrador tome en runtime — es metadata fija, igual que las
filas de `xplaya_entity_type`/`role_permission`/`menu_item` que estas dos
entidades ya tenían seedeadas desde `database/schema.sql`/`seed_demo.sql`
desde antes de esta ronda.

Además de los 8 campos de negocio que pidió Cristian (`firstName`,
`lastName`, `email`, `phone`, `title`, `industry`, `website`,
`creditLimit`), se migraron también `name` y `description` de Account —
dos campos que `AccountDefinition` ya declaraba y que habrían quedado
huérfanos (sin fila en `field_definition`) si se dejaban afuera. La
relación `Contact.account` (`BelongsTo`) que `ContactDefinition` ya
declaraba se reconstruyó reusando la misma columna física `account_id` -
sin ALTER TABLE - vía una fila nueva en `xplaya_relation_definition`
(`belongs_to_name: 'account'`, `has_many_name: 'contacts'`); del lado
`Account.contacts` (`HasMany`, sin junction) esto activa por primera vez un
camino que el motor ya tenía construido pero nunca ejercitado en producción
(`DataAccess::relateViaForeignKey()`, ver docs/20/21) - Account gana un
panel de "registros relacionados" para sus contactos que antes no existía.

Pérdidas aceptadas a propósito (decisión de Cristian, ver el trade-off que
se le presentó antes de tocar nada): `Account.contacts`/`Contact.accounts`
(Muchos a Muchos vía `account_contact` - la tabla y sus filas quedan
intactas, solo deja de estar declarada para el motor: no existe hoy una
forma administrada de declarar una relación Muchos a Muchos, docs/20 §5),
`Account.tasks`/`Contact.tasks` (relación polimórfica - tampoco existe una
forma administrada de declarar esa forma), y la franja "Equipos" del
detalle para estas dos entidades específicamente. Esto último es solo
cosmético: `ScopeResolver` exige el alcance 'team' leyendo `entity_team`
por `$meta->supportsTeamScope` (que sigue en `true` para las dos),
totalmente independiente de si existe una relación `RelationDefinition`
llamada "teams" - y asignar equipos al crear/editar un registro
(`DataAccess::resolveTeams()`) usa ese mismo chequeo, no la relación -, así
que la seguridad no cambió un bit; `EntityDetailPageController::teams()`
simplemente no encuentra la relación, cae en su propio `catch`, y omite la
franja, exactamente como ya hace para `User`/`Team` (que nunca tuvieron
alcance de equipo). Sin cobertura de test para
`relateViaParentColumns()` (PolymorphicChildren) después de esta ronda:
Account/Contact eran las únicas dos entidades que la ejercitaban.

También implementado (docs/47, B004): **escritor de junction genérico para
`ManyToMany`**. El lado de LECTURA (`DataAccess::relate()` ->
`relateViaJunction()`) ya funcionaba de punta a punta desde antes — lo que
faltaba era declarar una relación `ManyToMany` NUEVA desde el Entity Manager
y escribir en su tabla puente (`docs/21 §5/§6` lo dejaba explícitamente
fuera). Tres decisiones aprobadas de antemano: crear también la tabla
puente (self-service completo, `SchemaGateway::createJunctionTable()`, misma
forma que la histórica `account_contact` pero sin su columna `role`);
permiso `Action::Edit` sobre el ORIGEN + `Action::Read` sobre el DESTINO
para `attachManyToMany()`/`detachManyToMany()` (nunca `Edit` sobre el
destino — no se modifica ningún campo suyo); y probarlo contra un par nuevo
(`Articulo`/`Etiqueta`, solo en tests), dejando la relación de Account/
Contact (docs/46) intacta. La pieza que evita una segunda ruta de escritura
sobre `entity_team`/`user_team`/`user_role`: `RelationDefinition::$isManaged`
(nuevo, default `false`, ningún call site existente cambió) — `true` solo
para una relación que viene de una fila en `xplaya_relation_definition`;
`Task.teams`/`User.roles`/etc. siguen siendo hardcodeadas (`isManaged:
false`) y por lo tanto invisibles para `resolveManyToManyRelation()` (la
única puerta que comparten los dos métodos nuevos de `DataAccess`) y para el
panel "registros relacionados" — ya tienen su propia pantalla dentro del
alta/edición de `User`, y esto nunca les agrega una segunda. Las dos
columnas de una tabla puente nueva nunca las elige el administrador (a
diferencia de `fk_column` en `createRelation()`): siguen la misma
convención que ya usaba en privado `DataAccess::junctionColumnFor()`,
extraída a `Access/Meta/JunctionNaming::columnFor()` y compartida ahora
entre el lado que lee y el que escribe/declara, para que las dos mitades
nunca puedan derivar un nombre de columna distinto para la misma entidad.
`xplaya_relation_definition` gana `relation_type`/`via_table` (`ALTER TABLE`
manual pendiente, ver docs/47) y `fk_column` pasa a `NULL`able. El formulario
"Nueva relación" gana una tercera opción, "Muchos a muchos" — mismo panel
Twig genérico de "registros relacionados" (`entity/detail.html.twig`), sin
tocarlo: ya era agnóstico de qué relación renderiza.

También implementado (docs/48): **usuario asignado y equipo siempre
disponibles en toda entidad de negocio**. La franja fija de auditoría
(docs/40) mostraba "Usuario asignado"/"Equipos" solo si
`EntityMeta::$supportsOwnScope`/`$supportsTeamScope` eran `true` —
`EntityDetailPageController::auditInfo()`/`teams()` ya leían esos flags
genéricamente, sin cambios ahí. Alcance acotado a entidades de negocio, a
propósito: `User`/`Team`/`Role` quedan afuera, tal como estaban, sin la
franja. `Account`/`Contact` (docs/46) y `Task` ya declaraban los dos en
`true` desde antes; el único camino que todavía dejaba crear una entidad
de negocio con alguno en `false` era `SchemaSynchronizer::createEntity()`
— dos checkboxes en `/admin/schema/entities/new` y `--own-scope`/
`--team-scope` en `xplaya:schema:create-entity`. Primera versión: se
sacaron del todo, `createEntity()` los forzaba sin excepción. Revisado
después de probarlo (docs/48 §Revisión) — sacar la opción del todo
resultaba confuso apenas hiciera falta una entidad auxiliar/técnica sin
dueño ni equipo de verdad: los dos checkboxes vuelven, tildados por
defecto, y `createEntity(string $name, string $tableName, bool
$supportsOwnScope = true, bool $supportsTeamScope = true): void` acepta
`false` explícito como opt-out; `--own-scope`/`--team-scope` en el
comando son ahora `InputOption::VALUE_NEGATABLE` (`--no-own-scope`/
`--no-team-scope`). Sin migración automática contra una base real: si ya
existía otra entidad de negocio creada antes de esta ronda con algún
checkbox destildado, sigue con `supports_own_scope`/`supports_team_scope`
en `0` hasta un `ALTER TABLE`/`UPDATE` manual puntual — la consulta para
detectar ese caso está en docs/48.

Probando esto en vivo salieron dos bugs preexistentes de docs/40, ninguno
de esta ronda, invisibles hasta que una entidad del Entity Manager tuvo
`supportsTeamScope=true` por primera vez (docs/48 §"Dos bugs
preexistentes"): (1) `EntityAssignController`/`EntityTeamsController`
nunca se habían agregado a `Resources/config/services.yaml` — este
proyecto registra cada controlador a mano, sin autodiscovery por carpeta
— así que reasignar "Usuario asignado"/"Equipos" tiraba
`InvalidArgumentException` ("does not exist in the container"); (2)
`DbEntityMetaProvider::toMeta()` (el lado del Entity Manager de
`EntityMetaProviderInterface`) siempre devolvía `[]` de relaciones
propias, a diferencia de `TaskDefinition`, que declara `teams` a mano —
`EntityDetailPageController::teams()` resuelve "Equipos" vía
`DataAccess::relate($type, $id, 'teams', ...)`, que sin esa
`RelationDefinition` tira una excepción capturada en silencio: la
escritura (`EntityTeamsController` -> `replaceTeams()`, directo sobre
`entity_team`) funcionaba, pero la franja mostraba siempre vacío pase lo
que pase en la base. Ahora `toMeta()` agrega esa misma
`RelationDefinition('teams', RelationType::ManyToMany, 'Team', viaTable:
$this->naming->physical('entity_team'))` cuando `supportsTeamScope` es
`true` — sin `isManaged` (default `false`), igual que `Task.teams`, justo
para que `relatedSections()` (B004) NO la sume también al panel genérico
de "registros relacionados": dos paneles escribiendo la misma tabla es
exactamente lo que `RelationDefinition::$isManaged` existe para evitar.

Ese segundo fix tenía a su vez un bug propio (docs/48 §"Corrección al
punto 2", no de docs/40): la primera versión pasaba el `viaTable` LÓGICO
sin convertir (`'entity_team'` a secas) en vez del FÍSICO. `DataAccess::
relateViaJunction()` decide si una tabla puente es la genérica
(`entity_team`, columnas fijas `entity_type`/`entity_id`/`team_id`) o una
dedicada de B004 (columnas derivadas del nombre de la entidad vía
`JunctionNaming::columnFor()`) comparando el `viaTable` recibido contra
`$this->naming->physical('entity_team')` — sin physicalizar de este lado,
esa comparación daba `false` y "teams" se resolvía como si fuera una
tabla dedicada, derivando una columna a partir del nombre de la entidad
tal cual. Para una entidad llamada "Esta sí" (espacio y tilde) eso
produce un identificador SQL inválido, y el detalle de cualquier registro
suyo tiraba `Doctrine\DBAL\Exception\SyntaxErrorException` al cargar.
Arreglo: `$this->naming->physical('entity_team')`, el mismo patrón que
`EntityDefinition::toMeta()` ya usa para `Task.teams`.
`JunctionNaming::columnFor()` sigue sin sanitizar nombres con
espacios/tildes/puntuación para una relación dedicada de verdad, pero
`SchemaGateway::createJunctionTable()` valida el identificador antes de
crear esa tabla — ninguna relación dedicada rota llega a existir, así que
no era ese el camino de este crash y queda fuera de este ítem.

De paso, corregido en el mismo archivo un bug preexistente sin relación
con lo anterior: cada test de `DbEntityMetaProviderTest` instanciaba
`DbEntityMetaProvider` con un argumento de menos — el constructor real
pide un `FieldEnumValueGatewayInterface` obligatorio (sin default) desde
el trabajo de enum-catalog (B007), y nada lo había notado porque
`phpunit` no corre en este entorno. Se agregó un `fakeEnumGateway()`
mínimo (`findAllActive()` devuelve `[]`, alcanza para estos tests) y se
corrigieron las diez instanciaciones del archivo.

También implementado (docs/43, B007): **catálogo de valores para campos
`Enum` administrados**. Columna `VARCHAR(100)` de siempre, nunca un
`ENUM(...)` nativo de MySQL — la lista de valores permitidos vive en una
tabla nueva, `xplaya_field_enum_value` (sin FK a `field_definition`,
regla 8; `value` inmutable una vez creado, mismo criterio que el nombre
lógico de un campo, regla 11 — solo `label` se puede corregir después).
`SchemaSynchronizer::UNSUPPORTED_FIELD_TYPES` deja de incluir `Enum`, con
dos restricciones nuevas en la creación: no puede ser `NOT NULL` ni tener
`defaultValue` (el catálogo todavía no existe en ese momento) —
permanente, porque `editField()` solo relaja hacia nullable, nunca al
revés. `Schema\DbEntityMetaProvider` trae el catálogo COMPLETO de todos
los campos Enum en una sola consulta por request
(`FieldEnumValueGatewayInterface::findAllActive()`, mismo criterio "un
solo `findAll()`" que `LayoutGatewayInterface`) y reparte el resultado al
construir cada `FieldDefinition::$enumOptions`; `RowMapper::toColumns()`
gana una segunda validación de forma (independiente de `FieldFormat`,
docs/42) que rechaza un valor fuera de catálogo — permisiva cuando el
catálogo está vacío, igual que un `FieldFormat` nulo. Pantalla nueva de
administración ("Valores", botón nuevo en el detalle de esquema) para
cargar/renombrar/borrar valores, con el mismo autocompletado
etiqueta→código en `snake_case` de docs/42; en la UI de negocio, un
`Enum` con catálogo se renderiza como `<select>` real (alta/edición) y
muestra la etiqueta en vez del valor crudo en el detalle
(`EntityDetailPageController::enumLabels()`, sin consultas extra — sale
de lo ya cargado), degradando con gracia a mostrar el valor crudo si no
hay coincidencia. Deliberadamente afuera: un `Enum` hardcodeado en código
(`Task.status`, `User.userType`) sigue con `ENUM(...)` nativo, sin tocar;
sin reordenado de valores; sin carga de valores por consola; sin conexión
con el sistema de etiquetas i18n (docs/27/37), aunque técnicamente ya
queda desbloqueado.

También implementado (docs/42): **formato de campo (Teléfono/Correo/Web) y
autocompletado de nombre lógico/columna**. `Access/Meta/FieldFormat`
(`Phone`, `Email`, `Url`) es un eje nuevo, ortogonal a `FieldType` — no un
caso más de él — aplicable solo cuando `type === FieldType::String`
(`SchemaSynchronizer::addField()` lo valida). En almacenamiento sigue
siendo el mismo `VARCHAR` de siempre (`SchemaGateway::sqlTypeFor()`/
`RowMapper::cast()` no lo miran); lo que cambia son tres cosas fuera de la
capa de persistencia: el widget del formulario (`tel`/`email`/`url`, antes
del `match` genérico de `EntityFormFields::build()`), el render del
detalle como link `tel:`/`mailto:`/URL directa
(`EntityDetailPageController::fieldFormats()`, `entity/detail.html.twig`),
y una validación de FORMA al guardar —la primera que este motor aplica,
todo lo anterior era de permiso, no de forma— en `RowMapper::toColumns()`
(`FILTER_VALIDATE_EMAIL` para Correo, un regex permisivo para Teléfono,
`FILTER_VALIDATE_URL` con esquema obligatorio para Web), que tira
`InvalidFieldFormatException` nueva por el mismo
`catch (AccessException $e)` que ya usan los controladores de alta/
edición, sin tocarlos, y que cubre por igual la UI humana y la API JSON al
vivir en el paso compartido de `DataAccess::create()`/`update()`. De cara
al administrador, "Tipo" es un único `<select>`
(`SchemaAddFieldPageController::UI_TYPES`) que lista los tres formatos
junto con los `FieldType` planos (texto corto, teléfono, correo, web,
número entero, decimal, texto largo, sí/no, fecha y hora) — no dos
selectores separados como en la primera versión; el controlador
decodifica el valor elegido a `(FieldType, ?FieldFormat)` antes de llamar
a `addField()`, que sigue recibiendo los mismos dos parámetros de
siempre. Además, `field_new.html.twig` gana un input "Nombre del campo"
sin `name` (nunca viaja al servidor) que autocompleta "Nombre lógico"
(camelCase) y "Columna física" (snake_case) al SALIR del campo ("blur",
no en cada tecla), separando acentos con `normalize('NFD')` — pero solo
mientras cada uno de esos dos campos esté vacío en ese momento exacto,
nunca pisando lo que el usuario ya escribió o editó a mano.
Deliberadamente afuera: "Listas" (catálogo de valores para `Enum`) sigue
sin construirse, B007 sin cambios.

También implementado (docs/41, B001 parcial): **contraseña y equipos de
usuario desde la UI** — integrado en las pantallas ya existentes
`/entities/User/new` y `/entities/User/{id}/edit`, no una pantalla aparte.
Alcance acordado con Cristian: cubre contraseña y equipos; "es
administrador" queda fuera a propósito, sigue solo por consola
(`xplaya:user:set-admin`). Los dos campos que `EntityFormFields`/
`_form_fields.html.twig` nunca pudieron ofrecer, por diseño:
`passwordHash` es `FieldVisibility::Internal` (igual que `isAdmin`), y los
equipos de un **usuario** viven en `xplaya_user_team` — tabla distinta de
`xplaya_entity_team` (docs/40, equipos de un **registro de negocio**).
`UserDefinition` ya declaraba la relación `teams` (`viaTable: 'user_team'`)
y de hecho ya se podía LEER de forma genérica
(`DataAccess::relate('User', $id, 'teams', ...)`, `junctionColumnFor()`
resuelve `user_id`/`team_id` sin cambios) — pero nada la podía escribir:
`resolveTeams()` rechaza un payload `teams` para cualquier entidad con
`supportsTeamScope === false`, que es el caso de `User`. Escritor nuevo,
mínimo: `HumanUserGatewayInterface::replaceUserTeams()` (PDO plano, mismo
patrón borrar-lo-no-pedido-más-upsert-selectivo que
`DbalEntityGateway::replaceTeams()`, adaptado a `user_team`), al lado de
`updatePasswordHash()`/`setAdmin()` que ya existían para
`xplaya:user:set-password`/`set-admin`. `EntityCreatePageController`/
`EntityEditPageController` exigen `ROLE_ADMIN` explícito
(`AuthorizationCheckerInterface`) para tocar cualquiera de los dos campos
— el ACL por fila/campo de `User` es dato de seed, no una guardia real
sobre un gateway y una tabla completamente distintos. Un campo oculto
`_userExtrasPresent` distingue "la sección se envió, con 0 equipos
marcados" de "la sección ni se renderizó" (un no-admin nunca la ve), para
que editar cualquier otro campo de un `User` sin ver esa sección no se
interprete como "vaciar los equipos". Detalle completo en docs/41.

También implementado (docs/40): **franja fija de auditoría** en la vista de detalle — usuario
asignado, quién creó/modificó el registro y cuándo, y a qué equipo(s) pertenece — arriba a la
derecha del `<div class="card">`, todo en una sola línea, texto plano sin fondo, NUNCA configurable
por administrador (a diferencia del layout de docs/38/39, que sí lo es). Formato por grupo: "Usuario
asignado: {nombre}", "Creado: {fecha} · {nombre}", "Modificado: {fecha} · {nombre}", "Equipos:
{nombres}" — fecha antes que nombre, sin etiquetas "por"/"el". Nada de esto es dato nuevo:
`assignedUserId`/`createdById`/`modifiedById`/`createdAt`/`modifiedAt` ya venían en `$row`
(`DataAccess::find()`) desde siempre — los cuatro últimos son `FieldVisibility::System`, ningún rol
puede ocultarlos; `assignedUserId` es `Standard`, sujeto a `role_permission_field` como cualquier
otro campo, así que la línea se omite si `FieldSecurity` ya lo dejó afuera de `$row`. Los tres ids
de usuario se resuelven a un nombre con `DataAccess::find('User', $id, $actor)` — degradando al id
crudo si este actor no puede leer `User` en absoluto. Los equipos salen de `entity_team`
(`database/schema.sql` §3), la tabla puente ManyToMany genérica que EspoCRM inspiró y que
`AccountDefinition`/`ContactDefinition`/`TaskDefinition` ya declaraban como relación `teams` desde
antes de esta ronda — un registro puede pertenecer a más de uno, por diseño, así que jamás hizo
falta (ni se agregó) una columna `team_id` por entidad.

"Usuario asignado" y "Equipos" son además **editables ahí mismo, con permiso** — un lápiz junto a
cada uno abre un modal chico que postea a `EntityAssignController`
(`POST /entities/{type}/{id}/assign`) o `EntityTeamsController` (`POST /entities/{type}/{id}/teams`),
los dos wrappers finos sobre el mismo `DataAccess::update()` que el formulario de edición completo
ya usaba desde antes de esta ronda — `assertMayAssign()`/`resolveTeams()` siguen siendo los únicos
que deciden qué vale, sin autorización nueva. El lápiz solo se muestra si
`EntityDetailPageController::auditInfo()` calcula que este actor puede editar ese campo
(`canEditAssignment`/`canEditTeams`), aunque el servidor sigue siendo el árbitro final. El modal de
usuario asignado reutiliza el buscador genérico de `_form_fields.html.twig`
(`relation-picker-search`) sin su paso de "confirmar" (innecesario acá: el modal entero ya es la
confirmación); el de equipos reutiliza el mecanismo de "chips" del panel de registros relacionados,
precargado con los equipos actuales como chips removibles, y al guardar reemplaza la lista entera
(no agrega). `EntityDetailPageController`, `entity/detail.html.twig`, `EntityAssignController`,
`EntityTeamsController` y `app.js` (un modo de selección única sin confirmar, y quitar un chip
precargado por el servidor) son los archivos tocados — todo lo demás ya existía en el motor. Detalle
completo en docs/40.

También implementado (docs/38 diseño, docs/39 implementación, B019): **layouts administrables de
detalle/formulario** — por UI se arma el formulario/vista de detalle de una entidad arrastrando
campos en filas y columnas, con separadores. El ancho de cada celda es variable, en un grid de 12
unidades (como las clases `col-*` de Bootstrap/Tabler) — no columnas fijas — decisión que docs/38
dejó abierta y Cristian resolvió a favor del grid variable. Tabla nueva `xplaya_entity_layout`
(independiente de `entity_definition`, mismo criterio que `entity_formula`) guarda el árbol por
entidad; tres value objects nuevos en `Access\Meta` (`DetailLayout`/`DetailLayoutRow`/
`DetailLayoutCell`) lo modelan, con `DetailLayout::fallbackFrom()` construyendo automáticamente un
layout trivial (una fila por campo, ancho 12) a partir de `Layout::$detailFields` para toda
entidad sin fila guardada — `EntityMeta::$detailLayout` nunca es null, así que ninguna entidad
existente se rompió el día que esto se desplegó. Una celda es de tres tipos: `field`, `separator`
o `spacer` — este último sin nombre ni contenido visual, puro ancho, agregado tras probar el
editor en vivo (docs/39): el árbol solo guarda una LISTA de celdas por fila, nunca su posición
horizontal, así que un campo dejado a la derecha de una fila necesita un espaciador propio antes
para no perder ese hueco al volver a cargar el layout. `LayoutGatewayInterface`/`PdoLayoutGateway`
(PDO liso, mismo molde que `EntityFormulaGateway`) leen/escriben; `CompositeEntityMetaProvider`
lo cose al final del pipeline (`withDetailLayout()`), después de fields/relations/fórmulas.
`SchemaSynchronizer::setDetailLayout()` valida la forma completa (ancho 1-12 por celda, suma ≤12
por fila, campo conocido, sin repetidos) antes de persistir; un árbol vacío borra la fila guardada
y vuelve al fallback. `entity/detail.html.twig` y `_form_fields.html.twig` recorren
`meta.detailLayout.rows` en vez de la lista plana de siempre, con `col-{{ cell.width }}` de
Bootstrap/Tabler — el chequeo de seguridad no cambió: un campo que `FieldSecurity`/`DataAccess`
ya sacó de `row`/`fieldsByName` simplemente no se pinta, el layout nunca decide qué se oculta.
Editor nuevo en `/admin/schema/entities/{entity}/layout`, con **GridStack.js** (elegido sobre
SortableJS porque redimensionar el ancho de una celda es parte central del modelo, no un extra)
sobre una grilla de 12 columnas que mapea 1 a 1 con `(x, y, w)`. **Qué falta antes de darlo por
probado** (detalle completo en docs/39): correr `bin/console importmap:require gridstack` (+ su
CSS) — no se pudo instalar desde este entorno, mismo motivo de siempre; aplicar a mano el
`CREATE TABLE xplaya_entity_layout` nuevo (`database/migraciones/` sigue vacía, sin mecanismo de
migraciones incremental todavía); correr `phpunit`/`deptrac` reales — solo se actualizó
`CompositeEntityMetaProviderTest`, sin tests nuevos para `DetailLayout`, `PdoLayoutGateway`,
`SchemaSynchronizer::setDetailLayout()` ni los dos controladores; y probar en vivo el
drag-and-drop/redimensionado/guardado del editor, la superficie más nueva y menos probada de esta
ronda. Detalle completo en docs/38 (diseño) y docs/39 (implementación).

También implementado (docs/37, B009): **etiquetas administrables en las pantallas de
administración de esquema** — lo que docs/27 había dejado pendiente porque son pantallas de
`ROLE_ADMIN`. Las nueve plantillas de `admin/schema/` (`list`, `entity_detail`, `field_edit`,
`field_new`, `field_type_change`, `relation_new`, `type_change_job`, `entity_formula`) ahora
pasan el nombre de cada entidad, campo y relación por `label()`, siguiendo el mismo criterio que
`entity/{list,detail}.html.twig`: la etiqueta administrable es el texto principal, y el nombre
técnico queda visible al lado (en `<code>`) porque un administrador de esquema todavía lo
necesita para identificar con precisión qué está editando. El diagrama en vivo de "Nueva
relación" (`backend/assets/app.js`) también pasó a mostrar la etiqueta de la entidad actual y de
la seleccionada en el `<select>`, vía un nuevo atributo `data-entity-label` y leyendo el texto de
la opción elegida en vez de su `value` — el valor técnico sigue siendo lo que viaja al servidor,
solo cambió lo que se muestra. De paso se encontraron y limpiaron dos archivos que el barrido de
docs/36 no había cubierto (`deptrac.yaml`, `backend/composer.json`) más `backend/assets/app.js`,
los tres con menciones a `docs/NN` en comentarios — regla 14, sin excepciones por ubicación.
Detalle completo en docs/37.

También implementado (docs/36): **sin referencias a `docs/NN` en el código** — barrido de
197 archivos (`packages/xplaya-core/src/`, `backend/`, `database/`) que citaban un `docs/NN` fuera
de un archivo `.md`. La interfaz y el código están pensados para usuarios finales: la trazabilidad
de diseño vive solo en `docs/*.md`, `CLAUDE.md` y `ESTADO.md`, nunca en un comentario, un docblock,
un mensaje de excepción o un hint de formulario. Regla 14 nueva y permanente. Detalle completo en
docs/36.

También implementado (docs/35): **link personalizado en el menú** — un cuarto `kind` en
`xplaya_menu_item`, `'link'`, con una nueva columna `url` (interna, empezando con `/`, o externa,
`http(s)://...`) para enlazar herramientas o páginas que el motor no sirve, sin corresponder a
ninguna entidad ni ruta de Symfony. `Admin\MenuAdministrator::createLink()` (mismo molde que
`createGroup()`, docs/34) valida etiqueta/ícono/URL; `updateItem()` suma un quinto parámetro
opcional para la URL, la única excepción al congelamiento de identidad de regla 11 en este motor —
a diferencia de `entityType`/`routeName`, la URL de un link no apunta a código real, así que
`MenuAdministrator` la deja editable después de creado. `Http\MenuBuilder::hrefFor()` resuelve el
href directo desde `url` en vez de pasar por el Router. Un link externo abre en pestaña nueva desde
`_app_layout.html.twig`. Detalle completo en docs/35.

**Fix B020** (reportado en vivo, docs/35 §Fix): un link nunca se marcaba "activo" en
`Http\MenuBuilder::isActive()` — a proposito para uno EXTERNO (no hay request propia contra la
cual compararlo), pero eso también dejaba sin marcar uno INTERNO, y por lo tanto `anyActive()`
nunca desplegaba el grupo que lo contiene al navegar a su URL, a diferencia de cualquier
`'entity'`/`'route'` del mismo grupo. Ahora `isActive()` delega a `isActiveLink()` para el kind
`'link'`: uno externo sigue sin poder quedar activo, uno interno se compara por PATH exacto
(`parse_url($row['url'], PHP_URL_PATH)` vs `$request->getPathInfo()`, sin barra final) contra la
request actual — no por prefijo, porque un link no tiene noción de sub-rutas como sí tiene una
ruta real con nombre. Solo toca `MenuBuilder.php`; tests nuevos en `MenuBuilderTest`.

También implementado (docs/34, B010): **crear/borrar grupos de menú, mover items entre grupos,
editar ícono/etiqueta/requires_admin** — lo que docs/28 había dejado explícitamente como "SQL a
mano" en su sección "Qué falta". `Admin\MenuAdministrator` (mismo molde que
`PermissionAdministrator`, docs/32: sin imports de Symfony, valida antes de llamar al gateway,
`\InvalidArgumentException` para rechazos y `\LogicException` para id inexistente) suma
`createGroup()`/`updateItem()`/`delete()`/`moveToGroup()` a `MenuGatewayInterface`; `setVisible()`/
`reorder()` (docs/28) siguen sin pasar por él, por no tener ninguna validación de negocio que
centralizar. Deliberada desviación del criterio "sin bloqueo y sin cascada" de docs/30: borrar un
grupo que todavía tiene hijos está bloqueado, porque un item cuyo `parent_id` apunta a un grupo ya
borrado desaparece de todos lados (sidebar y la propia pantalla de administración —
`PdoMenuGateway::nest()` solo desciende a los hijos de un grupo que sigue entre las filas no
borradas), sin ninguna forma de recuperarlo desde la UI — peor que el fallo degradado-pero-visible
que docs/30 sí tolera para campos y relaciones. Detalle completo en docs/34.

También implementado (docs/33): **campos de solo lectura y diff de cambios reales en
formularios** — reporte en vivo de Cristian probando docs/32: marcar un campo como solo lectura
(`can_read=1, can_edit=0`) para un rol no lo mostraba como tal, y como el navegador reenvía el valor
actual de todo input habilitado, cualquier guardado de ese registro fallaba entero con
`FieldNotAllowedException`, incluso tocando solo otros campos. Causa: `EntityFormFields` (docs/14 §3)
era deliberadamente optimista sobre editabilidad, algo inofensivo mientras ningún rol quedaba en esa
situación sobre `Account` — dejó de serlo en cuanto docs/32 hizo esa configuración un click de
distancia. Dos métodos de solo lectura nuevos en `DataAccess`
(`editableFieldNames()`/`creatableFieldNames()`, regla 1 y regla 2 — repiten a propósito la misma
resolución fila+rol de `update()`/`create()` en vez de compartir función, mismo criterio que
`list()`/`maskRow()`) alimentan tres cambios: un campo que el actor no puede leer se omite del
formulario, uno que puede leer pero no editar se muestra de solo lectura sin ningún atributo `name`
(nunca puede viajar en el POST), y `EntityEditPageController::onlyActualChanges()` compara lo
enviado contra la fila actual y no llama a `update()` en absoluto si no hay ninguna diferencia real
(muestra "No realizaste ninguna modificación." en vez de guardar o de fallar). La validación de
servidor no cambió ni una línea — un intento real de escribir un campo no editable sigue rechazado
por `RowMapper::toColumns()` exactamente igual que antes, por pedido explícito de Cristian. Detalle
completo en docs/33.

También implementado (docs/32): **pantalla de administración de permisos** — pedido
explícito de Cristian (B002 de `ESTADO.md`), lo que docs/22 §6 había dejado pendiente: matriz
entidad/acción/alcance por rol, excepciones de campo, y permisos globales, todo lo que hasta ahora
era `INSERT`/`UPDATE` a mano sobre `role_permission`/`role_permission_field`/`role_permission_global`.
Puerto nuevo y deliberadamente separado de `PermissionGatewayInterface` (que es de solo lectura para
`ScopeResolver`/`FieldSecurity` en tiempo de request): `Access/Contract/RolePermissionAdminGatewayInterface.php`
+ `Infrastructure/Persistence/RolePermissionAdminGateway.php` (PDO liso, nueva entrada en
`ConnectionIsolationPass::ALLOWED`), leído/escrito por `Admin/PermissionAdministrator.php` — mismo
molde sin Symfony que `SchemaSynchronizer` (regla 13). Las tres tablas de escritura no tienen
`deleted` en su UNIQUE KEY (docs/02), así que cada guardado es un upsert que revive una fila borrada
lógicamente en vez de duplicarla. Tres pantallas nuevas bajo `/admin/permissions`, gateadas por
`#[IsGranted('ROLE_ADMIN')]` igual que el resto de `/admin/`, con un link "Nuevo rol" hacia el CRUD
genérico de `Role` (docs/22 §1) en vez de duplicarlo. Deliberadamente acotado a roles ya existentes:
sin una vista "efectivo" que combine los varios roles de un usuario (eso es trabajo de
`ScopeResolver`, no de esta pantalla) y sin arreglo retroactivo para roles ya mal configurados, mismo
criterio que docs/22/docs/23. Detalle completo en docs/32.

También implementado (docs/31): **UI para cambio de tipo de campo** —
pedido explícito de Cristian (B008 de `ESTADO.md`), sobre el mismo motor de
docs/10 §8 (*expand and contract*: campo nuevo, backfill, contracción
manual) que hasta ahora solo se operaba por consola
(`xplaya:schema:change-field-type`/`job-status`/`contract-field-type`).
Único método de negocio nuevo: `SchemaSynchronizer::allowedTypeTransitions()`,
una lectura pura que expone `SUPPORTED_TYPE_TRANSITIONS` para que el
`<select>` del formulario nunca ofrezca una conversión que el propio
sincronizador vaya a rechazar. Tres pantallas nuevas — arrancar el cambio,
ver el estado del job (filas procesadas/total, error si `failed`), y
confirmar la contracción una vez `applied` — más un link "Cambiar tipo" en
la tabla de Campos del detalle de entidad, junto a "Editar", visible solo
para un campo administrado, no deprecated y con al menos una conversión
soportada. Nada de la matriz de conversiones, el lock, la cola síncrona de
Messenger o el criterio de "failed es terminal" cambió — es la misma
máquina de docs/10 §8, con una puerta web además de la consola. Detalle
completo en docs/31.

También implementado (docs/30): **editar/borrar una entidad, campo o
relación ya creados** desde el Entity Manager — pedido explícito de
Cristian (B006 de `ESTADO.md`), con cuatro decisiones de alcance resueltas
antes de escribir código (docs/30 §0): editar un campo se limita a lo que
regla 11 permite (valor por defecto, dato personal, relajar NOT NULL a
anulable — nunca nombre lógico ni tipo); borrar una entidad o campo que
una relación todavía usa no bloquea ni se cascadea (comportamiento
avanzado); el campo FK de una relación borrada queda como campo normal;
reactivar algo borrado queda para otra ronda. `deleted = 1` (regla 9) en
las tres tablas del catálogo — ya tenían la columna y las lecturas ya
filtraban por ella, así que no hizo falta ninguna migración. Sin cascada
significa que una relación puede quedar apuntando a algo borrado —
`relationLabels()`/`relatedSections()` ya degradaban bien ese caso por la
jerarquía de excepciones existente (`UnknownEntityException` extiende
`AccessException`); se agregó un `catch` más para el único hueco real
(borrar el campo FK de una relación activa). Detalle completo en docs/30.

También implementado (docs/29): **toolbar de página en tres filas fijas** —
sesión (título + tema + idioma + cerrar sesión) arriba, cuadro de
búsqueda de listas en medio, botones de la entidad ("Nuevo",
"Editar"/"Eliminar", etc.) abajo — pedido explícito de Cristian sobre
`_app_layout.html.twig`, donde los cuatro tipos de control convivían en
el mismo `.btn-list`. Resuelto aplicando Laws of UX (Ley de Proximidad,
Jakob's Law, Hick's/Miller's Law, Fitts's Law) y Atomic Design en vez de
mover posiciones a ojo — detalle completo, con fuentes, en docs/29.
`page_actions` (bloque ya existente en 4 plantillas) solo cambió de
UBICACIÓN; el cuadro de búsqueda de `entity/list.html.twig` pasó a su
propio bloque `toolbar_search`. Cada fila se omite sin dejar hueco en
las 8 de 12 plantillas que no tienen ni búsqueda ni acciones.

También implementado (docs/28): **menú de navegación administrable** —
`xplaya_menu_item` reemplaza la lista fija que `_app_layout.html.twig`
venía acumulando a mano desde docs/14, con dos niveles nada más (un
`kind='group'` sin `parent_id`, e items `'entity'`/`'route'` de nivel
superior o dentro de UN grupo puntual — no hay grupos anidados).
`Access\Contract\MenuGatewayInterface` + `Infrastructure\Persistence\
PdoMenuGateway` (PDO liso, memoizado por request, mismo patrón que
`PdoLabelGateway`) leen/escriben el árbol; `Http\MenuBuilder` lo resuelve
(etiqueta vía `Http\Labels`, URL vía el Router, "activo" vía la request
actual) y esconde un grupo entero si TODOS sus hijos quedaron ocultos o
detrás de un `ROLE_ADMIN` que el usuario no tiene — la única lógica nueva
de esta ronda, el resto es la misma que la plantilla calculaba a mano
hasta docs/27. `GET /admin/menu` (gateado por `ROLE_ADMIN`, mismo eje que
`/admin/schema/entities` — no el motor de permisos por fila/campo) lista
todo con un interruptor mostrar/ocultar por fila y arrastrar-y-soltar
(SortableJS vía `importmap:require`, sin Node) para reordenar — una
instancia de Sortable por lista (nivel superior, y una por cada grupo,
nunca compartiendo `group` de SortableJS) para que un grupo se mueva
entero pero sus hijos nunca se puedan sacar de él arrastrando, que es
literalmente "respetar que sean parte de un grupo". `POST
/admin/menu/reorder` (JSON) nunca confía en que el cliente mandó
exactamente el conjunto de ids que ese padre ya tenía. Como efecto
colateral bienvenido: `SchemaSynchronizer::createEntity()` ahora también
llama a `MenuGatewayInterface::appendEntityItem()` (mismo espíritu que
docs/22/23) — antes de esto, una entidad creada por el Entity Manager no
aparecía en ningún lado de la navegación.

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

**Falta**: gestión de usuarios (alta, equipos) desde una UI — sigue
siendo solo consola (`xplaya:user:set-password`, `xplaya:user:set-admin`).
`Role` sí es administrable por frontend desde docs/22 (CRUD genérico +
`grantsFullEntityAccess`), y desde docs/32 también lo son sus permisos —
matriz de entidad/acción/alcance, excepciones de campo, y permisos
globales, sobre `/admin/permissions` — sin necesitar más SQL a mano sobre
`role_permission`/`role_permission_field`/`role_permission_global`; sigue
faltando una vista "efectivo" que combine los varios roles de un mismo
usuario (eso es trabajo de `ScopeResolver`, no de una pantalla de
administración). El CRUD
humano de registros (docs/14) cubre Account/Contact/Task con picker y
panel de registros relacionados (docs/21) para `BelongsTo`/`HasMany` sin
junction, pero no para `ManyToMany` (docs/21 §5 — necesita un escritor de
junction genérico que no existe), y sin ocultar acciones que el rol no
tiene permitidas. El sistema de etiquetas de docs/04 §7 sí está construido
desde docs/27 (`xplaya_label`, administrable por el mismo CRUD genérico,
con idioma real vía `Http/LocaleContext`), pero solo se conectó en las
pantallas de negocio — las de administración de esquema (`admin/schema/
*.html.twig`) todavía muestran nombres técnicos sin pasar por `label()`.
El menú de navegación es administrable desde docs/28 (mostrar/ocultar,
reordenar arrastrando dentro de su grupo) y, desde docs/34 (B010),
también crear/borrar un grupo, mover un item entre grupos, y editar el
ícono/etiqueta/`requires_admin` de un item — ya no hace falta ningún
`INSERT`/`UPDATE` a mano sobre `xplaya_menu_item` para eso. Sigue sin
limpiarse solo el item de menú de una entidad que se borra (no existe
"borrar entidad" en el Entity Manager todavía), y un grupo nunca puede
anidarse dentro de otro (docs/28: dos niveles nada más, a propósito).
El
Entity Manager real (docs/17, docs/20) cubre crear entidad, agregar campo,
declarar una relación Uno a Muchos/Muchos a Uno (docs/20), Muchos a Muchos
(docs/47, B004, incluidas self-relations desde docs/74, B005), Uno a Uno
(docs/75, B005 - self-relations, Muchos a Muchos y Uno a Uno completan
las tres formas que docs/20 §0.1 había dejado fuera, salvo la self-relation
Muchos a Muchos consigo misma, ver más abajo), y editar/borrar una
entidad, campo o relación ya creados (docs/30 — editar acotado a lo que
regla 11 permite: valor por defecto, dato personal, relajar NOT NULL a
anulable; borrar siempre lógico, regla 9, sin cascada) y cambio de tipo
de campo vía web (docs/31, sobre el mismo *expand and contract* de
docs/10 §8); falta reactivar algo borrado (docs/30 §0.4), catálogo de
valores para `Enum`, y la self-relation Muchos a Muchos consigo misma
(deuda técnica, docs/74 - `JunctionNaming::columnFor()` deriva la
columna del nombre de entidad, nunca de relación).
De `SchemaSynchronizer` (docs/10 §6, §8): concurrencia entre instancias
distintas (el lock de docs/10 §8 es de una sola instancia contra sí misma),
rollback más allá de que `failed` sea terminal, un destino `NOT NULL` en
cambio de tipo, y conversión desde/hacia tipos de texto libre hacia
`Int`/`Decimal`/`DateTime`. Tampoco existen los 6 permisos globales que no son
`assignment` ni `dataPrivacy` (`user`, `export`, `massUpdate`,
`groupEmailAccount`, `followerManagement`, `message`), ni una forma de
exponer `DataPrivacy` fuera de PHP directo (docs/08 §2, última sección). No
inventes que existen.

Setup IA y el campo de archivo (fase 0 de acercar xPlaya a proyectos de despacho,
alertas y cupos): el campo `file` ya existía en el motor (`FieldType::File`,
`FileUploads`, descarga, purga) pero Setup IA lo desconocía y su prompt aún lo
declaraba "no soportado". `SetupPlanValidator::FIELD_TYPES` y
`SetupPlanExecutor::fieldType()` ahora aceptan `type: file` (siempre anulable, sin
`default`, V9), `prompt-contexto.md` lo documenta (un archivo por campo; varias fotos
= entidad hija con relación uno a muchos; la API externa no sube archivos) y la copia
`docs/setup-ia-contexto-xplaya.md` se resincronizó entera, porque estaba atrasada.
Tests nuevos en `SetupPlanValidatorTest` y `SetupPlanExecutorTest` (este último
necesita MariaDB). Sin migración. Sin commitear.

También implementado (docs/120, tramo 1a): **conectores salientes con sistemas externos**. Un administrador declara un sistema (dirección base, red pública o privada, autenticación `none`/`bearer`/`apiKey`/`basic`, credencial cifrada y de solo escritura) y sus operaciones con nombre (método, ruta, parámetros tipados, cuerpo JSON); una regla solo las nombrará (tramo 1b). Solo un administrador de la plataforma puede declarar un conector privado o cambiar su dirección; uno público nunca alcanza la red interna y ninguno alcanza el rango de enlace local. Permiso global `connectorManage` (aplicado, sin rol por defecto). Sin OAuth, mTLS ni SOAP. Tramo 1b: la acción de regla `callConnector` solo encola en `xplaya_outbound_call` (`Access/Connector/ConnectorOutbox.php`, llave de idempotencia única) y `xplaya:connector:dispatch` (cron, cada minuto) envía, reintenta con espera creciente y descarta lo permanente (`Access/Connector/OutboundDispatcher.php`, `database/migraciones/120b-cola-de-llamadas-salientes.sql`). Tramo 1c: pantalla `/admin/connectors/calls` (reenviar/descartar, `Admin/OutboundCallAdministrator.php`, `Http/Controller/ConnectorCall*Controller.php`) y retención `xplaya:connector:purge --days=90` (cron diario, `database/migraciones/120c-retencion-de-llamadas-salientes.sql`). Tramo 1d: operaciones de lectura programada (`Access/Connector/PullConfig.php`, `PullRunner.php`, `Infrastructure/Persistence/PdoPullGateway.php`, `Command/PullConnectorsCommand.php` — cron cada minuto —, pantalla `/admin/connectors/pulls`, `database/migraciones/120d-lecturas-programadas.sql`). Tramo 1e: plantilla `callConnector` en el editor de reglas, `connectors` en la foto de Setup IA (`SchemaSnapshotBuilder`, validación V17 en `SetupPlanValidator`; un plan nunca crea conectores) y envío inmediato en `Http/EventListener/SendQueuedCallsListener.php` (`kernel.terminate`). Tramo 1f: `PUT /api/entities/{type}/external/{campo}/{valor}` crea o actualiza por identificador externo (`Http/Controller/UpsertEntityByExternalIdController.php`). Piezas: `Access/Connector/`, `Access/Contract/{ConnectorGateway,HttpCaller}Interface.php`, `Admin/ConnectorAdministrator.php`, `Infrastructure/Persistence/PdoConnectorGateway.php`, `Infrastructure/Http/SymfonyHttpCaller.php`, `Http/Controller/Connector*Controller.php`, `Resources/views/admin/connectors/*.html.twig`, `database/migraciones/120-conectores-salientes.sql`. Sin commitear.

También implementado (docs/121, Fase 3): **funciones de fecha** `addMinutes`/`addHours`/`addDays`/`diffMinutes`/`diffDays` en fórmulas y reglas (`Access/Text/DateOps.php`, registradas en `Infrastructure/Formula/ComputedFieldFunctions.php`; vacías en vez de error ante una fecha ausente) y la medida de informe `avgMinutes` («Promedio de minutos entre dos fechas», `MeasureFunction::AvgMinutes`, `AggregateMeasure::$fromField`, `DbalEntityGateway::measureExpression()`). Sin cambio de esquema.

También implementado (docs/122, Fase 2): **importación de registros desde CSV** (`Access/Import/{CsvImporter,ImportReport}.php`, `Http/Controller/EntityImport{Page,Template}Controller.php`, `Resources/views/entity/import.html.twig`, permiso global `import`, `database/migraciones/122-importacion-de-csv.sql` solo con etiquetas): cada fila pasa por `DataAccess` con los permisos de quien importa; un campo identificador opcional actualiza sin duplicar. Sin ensayo ni deshacer todavía. Las fases 5 a 8 y las deudas de las hechas están en docs/123.

También implementado (docs/124, Fase 4): **avisos a personas**. La acción de regla `notify` (`to`: asignado/usuarios/equipos/roles/fórmula; `title`/`text`, `email`) escribe en `xplaya_notification` (`Access/Notification/Notifier.php`, `Infrastructure/Persistence/PdoNotificationGateway.php`, en la misma transacción del guardado, llave de idempotencia por persona); bandeja `/notifications` con campana y contador (`Http/Controller/Notification*Controller.php`, `Http/Twig/NotificationExtension.php`) y correo por `xplaya:notification:send` (cron, cada minuto; `Access/Notification/EmailDispatcher.php`, `Infrastructure/Mail/SymfonyMailSender.php`, `MAILER_DSN`/`MAILER_FROM`/`APP_URL`). `database/migraciones/123-avisos-a-personas.sql`. Sin push (el service worker de la Fase 5 es la base). Sin commitear.

También implementado (docs/125, Fase 5, primera parte): **uso en terreno**. Campo Ubicación (`FieldFormat::Location`, `lat,lng`, «Usar mi posición» y enlace al mapa), botón «Tomar foto» en el campo Archivo, PWA instalable (`Http/Controller/PwaController.php`: manifest y service worker sin caché) y orden/filtros por columna en el listado (`EntityListPageController`: `sort`/`dir`/`f`). `database/migraciones/125-uso-en-terreno.sql` (solo etiquetas). Deuda técnica: guardar sin conexión y notificaciones push; las vistas móviles se descartaron. Ícono de instalación = favicon de la marca. Sin commitear.

También implementado (docs/127): **reglas de selección** — qué registros de una entidad se pueden elegir al relacionarlos desde otro (por ejemplo, solo los productos activos para la venta). Varias reglas con nombre por entidad, árbol de condiciones con grupos Y/O anidados, una marcada «por defecto»; cada relación hereda esa, no usa ninguna o usa otra. Filtra el buscador y, si la regla lo pide, rechaza al guardar (`SelectionRuleException`, 422 en la API) solo un vínculo nuevo o cambiado. Piezas: `Access/Selection/`, `Access/Contract/SelectionRuleGatewayInterface.php`, `Infrastructure/Persistence/PdoSelectionRuleGateway.php`, `Admin/SelectionRuleAdministrator.php`, `DataAccess::searchLabel()`/`assertSelectableLinks()`, `Http/Controller/{EntityPickerSearch,SchemaEntitySelectionRules,SchemaEntitySelectionRelations}*Controller.php`, `Resources/views/admin/schema/entity_selection_{rules,relations}.html.twig`, `database/migraciones/127-reglas-de-seleccion.sql`. Sin commitear.

También implementado (docs/131): **campo autonumérico (folio)** y enlace de relaciones al importar CSV. `FieldFormat::Autonumber` con contador en `xplaya_field_sequence` (prefijo, dígitos, siguiente número), asignado al crear antes de las fórmulas, no editable, índice único (columna, `deleted`); el importador respeta un folio traído y resuelve una columna «pertenece a» por id, folio o nombre del destino. Setup IA: tipo `autonumber`. Sin commitear.

También implementado (docs/132): **totales en el registro padre**. Acción de regla `sumToParent` (suma, cuenta o promedia un campo de las líneas y lo escribe en el padre), recalculada siempre desde los registros; dos reglas atómicas por entidad hija (guardar y borrar). Sin commitear.

También implementado (docs/143): **diagrama BPMN de las reglas automáticas** en una vista propia (`/admin/automations/{id}/diagram`, `Http/Controller/AutomationDiagramPageController.php`; el listado las agrupa por entidad y momento): las reglas de la entidad que corren en el mismo momento, en orden, con la actual resaltada, las que encadena en otras entidades y flechas para cambiar el orden. Piezas: `Http/AutomationDiagram.php`, `Http/Controller/AutomationMoveController.php`, `Admin/AutomationAdministrator::move()`, `Resources/views/admin/automations/_diagram.html.twig`, `backend/assets/automation_diagram.js` (`bpmn-js` + `bpmn-auto-layout`; la marca de agua de bpmn.io no se oculta), `database/migraciones/143-diagrama-de-reglas.sql` (solo etiquetas).

También implementado (docs/148): **campo de archivos múltiples** (`FieldType::Files`, hasta 20 por registro), aparte del campo «Archivo», que no cambió. La columna `TEXT` guarda los ids separados por comas (`Access/Meta/FileList.php`) sobre la misma tabla `xplaya_file` y las mismas reglas de acceso; sin cambio de esquema.

Cuando toque subir la LTS de Symfony (todas las instancias suben juntas,
es política del proyecto, no algo a decidir por instancia), seguir el
checklist de docs/06 antes de dar la migración por cerrada.
