-- ============================================================
-- xPlaya - Datos base: lo que toda instalacion necesita para operar
-- (rol Administrador, menu y etiquetas). Se carga despues de schema.sql.
-- El instalador lo ejecuta; no trae usuarios ni datos de ejemplo.
-- ============================================================

-- ------------------------------------------------------------
-- ROLES
-- ------------------------------------------------------------
-- grants_full_entity_access: only Administrator - a new
-- entity created via the Entity Manager gets automatic create/read/edit/
-- delete='all' for whichever role(s) carry this flag, so it is never left
-- unusable the way "pqr" was before this existed.
INSERT INTO xplaya_role (id, name, description, is_synthetic, grants_full_entity_access) VALUES
    ('role-admin',       'Administrator',        'Full access, all entities', 0, 1);

-- Administrator: all CRUD on everything, including the identity entities
INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level)
SELECT 'role-admin', e.entity_type, a.action, 'all'
FROM (SELECT 'User' AS entity_type UNION SELECT 'Team' UNION SELECT 'Role' UNION SELECT 'Label' UNION SELECT 'Task') e
JOIN (SELECT 'create' AS action UNION SELECT 'read' UNION SELECT 'edit' UNION SELECT 'delete') a ON 1=1;

-- ------------------------------------------------------------
-- ROLE-LEVEL PERMISSIONS - the third axis
--
-- These hang off no entity. An ABSENT row means "not set", and grants
-- nothing: unlike a field, a role-level permission has nothing enclosing it
-- to inherit from. So a role that never mentions assignment can only
-- self-assign, which is the intended default.
--
-- Only 'assignment' is enforced today. The rest of the catalogue exists in
-- the model (see GlobalPermission) but has no subject yet: there is no
-- export, no mass update, no email, no messaging, and the data-privacy
-- operations are not built.
-- ------------------------------------------------------------
INSERT INTO xplaya_role_permission_global (role_id, permission, value) VALUES
    ('role-admin',       'assignment',  'all'),
    ('role-admin',       'dataPrivacy', 'yes'),
    ('role-admin',       'actionAnswer', 'yes');

-- ------------------------------------------------------------
-- LABELS - migra el contenido de Resources/i18n/{es_ES,en_US}/
-- Account.json (el "worked example" original, nunca antes leido por
-- ningun mecanismo de resolucion) a xplaya_label, la fuente real y
-- administrable desde el navegador que lo reemplaza. Antes de esto, el
-- formulario de Account mostraba el fallback humanize() para cada campo
-- ('Credit limit', literal, aun con la instancia en español) - estas filas
-- son lo que hace que se vea 'Línea de crédito' en su lugar.
-- ------------------------------------------------------------
-- IDs cortos a proposito (VARCHAR(24) como cualquier id de este archivo,
-- ver el header del archivo): 'label-account-description-es' se paso de
-- largo y truncaba en la primera carga de fixtures - lo mismo le pasaba a
-- creditLimit/assignedUserId/createdAt/modifiedAt. Esquema: 'lbl-{entidad
-- de 3 letras}[-{campo abreviado}]-{locale de 2 letras}'.
INSERT INTO xplaya_label (id, label_key, locale, label) VALUES
    ('lbl-tsk-pl-es', 'Task.plural',    'es_ES', 'Tareas'),
    ('lbl-tsk-pl-en', 'Task.plural',    'en_US', 'Tasks'),
    ('lbl-rol-pl-es', 'Role.plural',    'es_ES', 'Roles'),
    ('lbl-rol-pl-en', 'Role.plural',    'en_US', 'Roles'),
    ('lbl-lab-pl-es', 'Label.plural',   'es_ES', 'Etiquetas'),
    ('lbl-lab-pl-en', 'Label.plural',   'en_US', 'Labels');

-- Etiquetas en español de los campos de Task (las en_US ya estan mas abajo).
-- Sin ellas el formulario mostraba los nombres tecnicos ("Name", "Parent id").
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('lbl-tsk-es', 'Task', 'es_ES', 'Tarea'),
    ('lbl-tsk-nm-es', 'Task.name', 'es_ES', 'Nombre'),
    ('lbl-tsk-desc-es', 'Task.description', 'es_ES', 'Descripción'),
    ('lbl-tsk-st-es', 'Task.status', 'es_ES', 'Estado'),
    ('lbl-tsk-end-es', 'Task.dateEnd', 'es_ES', 'Fecha final'),
    ('lbl-tsk-ptype-es', 'Task.parentType', 'es_ES', 'Tipo de registro padre'),
    ('lbl-tsk-pid-es', 'Task.parentId', 'es_ES', 'Registro padre'),
    ('lbl-tsk-par-es', 'Task.parent', 'es_ES', 'Registro padre'),
    ('lbl-tsk-case-es', 'Task.caseCode', 'es_ES', 'Código del caso'),
    ('lbl-tsk-asg-es', 'Task.assignedUserId', 'es_ES', 'Usuario asignado'),
    ('lbl-tsk-cat-es', 'Task.createdAt', 'es_ES', 'Fecha de creación'),
    ('lbl-tsk-mat-es', 'Task.modifiedAt', 'es_ES', 'Fecha de modificación'),
    ('lbl-tsk-cby-es', 'Task.createdById', 'es_ES', 'Creado por'),
    ('lbl-tsk-mby-es', 'Task.modifiedById', 'es_ES', 'Modificado por');

-- Etiquetas de User, para el alta de usuarios por navegador.
INSERT INTO xplaya_label (id, label_key, locale, label) VALUES
    ('lbl-usr-es', 'User', 'es_ES', 'Usuario'),
    ('lbl-usr-en', 'User', 'en_US', 'User'),
    ('lbl-usr-pl-es', 'User.plural', 'es_ES', 'Usuarios'),
    ('lbl-usr-pl-en', 'User.plural', 'en_US', 'Users'),
    ('lbl-usr-nm-es', 'User.name', 'es_ES', 'Nombre'),
    ('lbl-usr-nm-en', 'User.name', 'en_US', 'Name'),
    ('lbl-usr-em-es', 'User.email', 'es_ES', 'Correo'),
    ('lbl-usr-em-en', 'User.email', 'en_US', 'Email'),
    ('lbl-usr-ut-es', 'User.userType', 'es_ES', 'Tipo de usuario'),
    ('lbl-usr-ut-en', 'User.userType', 'en_US', 'User type'),
    ('lbl-usr-ia-es', 'User.isActive', 'es_ES', 'Activo'),
    ('lbl-usr-ia-en', 'User.isActive', 'en_US', 'Active');

-- ------------------------------------------------------------
-- MENU DE NAVEGACION
--
-- Migra 1:1 la lista que _app_layout.html.twig tenia escrita a mano hasta
-- ahora: Inicio, Account/Contact/Task de nivel superior, y el grupo
-- "Administración" con Entidades/Roles/Etiquetas adentro. Nada
-- cambia visualmente para quien ya usaba la app - de aca en mas se edita
-- desde /admin/menu en vez de editando esta plantilla.
--
-- Ids cortos a proposito (VARCHAR(24), ver el header de este archivo y el
-- de xplaya_label mas arriba: la vez pasada un id largo trunco y tumbo la
-- suite entera en reloadFixtures()).
-- ------------------------------------------------------------
INSERT INTO xplaya_menu_item
    (id, parent_id, kind, entity_type, route_name, active_route_prefix, label_key, label_default, icon, requires_admin, visible, sort_order)
VALUES
    ('menu-inicio',         NULL,          'route',  NULL,       'xplaya_dashboard',          NULL,                   'Dashboard.nav',   'Inicio',          'home',          0, 1, 0),
    ('menu-task',           NULL,          'entity', 'Task',     NULL,                        NULL,                   'Task.plural',     'Tareas',          'checkbox',      0, 1, 3),
    ('menu-admin',          NULL,          'group',  NULL,       NULL,                        NULL,                   'Admin.nav',       'Administración',  'settings',      1, 1, 4),
    ('menu-admin-entities', 'menu-admin',  'route',  NULL,       'xplaya_admin_schema_list',  'xplaya_admin_schema',  'Admin.entities',  'Entidades',       'list-details',  1, 1, 0),
    ('menu-admin-roles',    'menu-admin',  'entity', 'Role',     NULL,                        NULL,                   'Role.plural',     'Roles',           'shield-lock',   1, 1, 1),
    ('menu-admin-labels',   'menu-admin',  'entity', 'Label',    NULL,                        NULL,                   'Label.plural',    'Etiquetas',       'tags',          1, 1, 2),
    ('menu-admin-menu',     'menu-admin',  'route',  NULL,       'xplaya_admin_menu_list',    NULL,                   'Admin.menu',      'Menú',            'menu-2',        1, 1, 3),
    ('menu-admin-perms',    'menu-admin',  'route',  NULL,       'xplaya_admin_permissions_list', 'xplaya_admin_permissions', 'Admin.permissions', 'Permisos',    'lock',          1, 1, 4);

-- La vista lista de Moneda ("codigo" como listFields[0]) ya se siembra en
-- database/schema.sql (seccion 5d); repetirla aca chocaba con su PRIMARY KEY
-- al cargar schema.sql + seed_demo.sql, que es lo que hace cada test de
-- integracion (Duplicate entry 'Moneda' for key 'xplaya_entity_list_layout').

-- Alta automatica de permisos que SchemaSynchronizer::createEntity()
-- dispara para todo rol con grants_full_entity_access=1
-- (DefaultRolePermissionGateway::grantFullEntityAccess()) - Moneda se
-- sembro directo en database/schema.sql en vez de por ese metodo (ver el
-- docblock de la seccion 5d de ese archivo), asi que este alta manual la
-- reemplaza a mano: sin esto, Moneda quedaria sembrada pero INACCESIBLE
-- para cualquier actor, el motor de permisos por fila/campo es
-- independiente de ROLE_ADMIN (Symfony). 'role-admin' es, hoy, el unico
-- rol con ese flag (ver el INSERT INTO xplaya_role de arriba).
INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level, created_at, modified_at, deleted)
VALUES
    ('role-admin', 'Moneda', 'create', 'all', NOW(), NOW(), 0),
    ('role-admin', 'Moneda', 'read',   'all', NOW(), NOW(), 0),
    ('role-admin', 'Moneda', 'edit',   'all', NOW(), NOW(), 0),
    ('role-admin', 'Moneda', 'delete', 'all', NOW(), NOW(), 0);

-- Actividad de los registros: solo lectura, para informes (la lectura es la unica accion que acepta).
INSERT IGNORE INTO xplaya_role_permission (role_id, entity_type, action, access_level, created_at, modified_at, deleted)
VALUES ('role-admin', 'RecordActivity', 'read', 'all', NOW(), NOW(), 0);

-- Mismo alta manual para Parametro (database/schema.sql, seccion 5f).
INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level, created_at, modified_at, deleted)
VALUES
    ('role-admin', 'Parameter', 'create', 'all', NOW(), NOW(), 0),
    ('role-admin', 'Parameter', 'read',   'all', NOW(), NOW(), 0),
    ('role-admin', 'Parameter', 'edit',   'all', NOW(), NOW(), 0),
    ('role-admin', 'Parameter', 'delete', 'all', NOW(), NOW(), 0);

INSERT INTO xplaya_menu_item
    (id, parent_id, kind, entity_type, route_name, active_route_prefix, label_key, label_default, icon, requires_admin, visible, sort_order)
VALUES
    ('menu-admin-settings', 'menu-admin', 'route', NULL, 'xplaya_admin_settings', NULL, 'Admin.settings', 'Configuración general', 'settings-2', 1, 1, 5);

-- Setup IA (B051): la pantalla donde se pega, valida y ejecuta un plan de
-- configuracion (docs/78). Solo administradores. active_route_prefix cubre
-- sus rutas hijas (validate/start/step/resume/reset).
INSERT INTO xplaya_menu_item
    (id, parent_id, kind, entity_type, route_name, active_route_prefix, label_key, label_default, icon, requires_admin, visible, sort_order)
VALUES
    ('menu-admin-setup-ia', 'menu-admin', 'route', NULL, 'xplaya_admin_setup_ia', 'xplaya_admin_setup_ia', 'Admin.setupIa', 'Setup IA', 'sparkles', 1, 1, 6);

-- Reglas automaticas: la pantalla donde se crean, activan y reintentan
-- (solo administradores). active_route_prefix cubre todas sus rutas.
INSERT INTO xplaya_menu_item
    (id, parent_id, kind, entity_type, route_name, active_route_prefix, label_key, label_default, icon, requires_admin, visible, sort_order)
VALUES
    ('menu-admin-automations', 'menu-admin', 'route', NULL, 'xplaya_admin_automations', 'xplaya_admin_automation', 'Admin.automations', 'Reglas automáticas', 'bolt', 1, 1, 7);

-- Actividad de todos los registros (solo administradores).
INSERT IGNORE INTO xplaya_menu_item
    (id, parent_id, kind, entity_type, route_name, active_route_prefix, label_key, label_default, icon, requires_admin, visible, sort_order)
VALUES
    ('menu-admin-activity', 'menu-admin', 'route', NULL, 'xplaya_admin_activity', 'xplaya_admin_activity', 'Admin.activity', 'Actividad', 'history', 1, 1, 12);

-- Plantillas de impresion: la pantalla donde un administrador define, por
-- entidad, las plantillas que imprimen un registro a PDF. active_route_prefix
-- cubre todas sus rutas.
INSERT INTO xplaya_menu_item
    (id, parent_id, kind, entity_type, route_name, active_route_prefix, label_key, label_default, icon, requires_admin, visible, sort_order)
VALUES
    ('menu-admin-print-tpl', 'menu-admin', 'route', NULL, 'xplaya_admin_print_templates', 'xplaya_admin_print_template', 'Admin.printTemplates', 'Plantillas de impresión', 'printer', 1, 1, 8);

-- Conectores con sistemas externos: direcciones, credenciales y operaciones
-- con nombre que las reglas pueden pedir.
INSERT INTO xplaya_menu_item
    (id, parent_id, kind, entity_type, route_name, active_route_prefix, label_key, label_default, icon, requires_admin, visible, sort_order)
VALUES
    ('menu-admin-connectors', 'menu-admin', 'route', NULL, 'xplaya_admin_connectors', 'xplaya_admin_connector', 'Admin.connectors', 'Conectores', 'plug-connected', 1, 1, 13);

-- Ayuda contextual: pantalla donde quien tiene el permiso helpManage (o un
-- administrador) edita las ayudas. active_route_prefix cubre todas sus rutas.
INSERT INTO xplaya_menu_item
    (id, parent_id, kind, entity_type, route_name, active_route_prefix, label_key, label_default, icon, requires_admin, visible, sort_order)
VALUES
    ('menu-admin-help', 'menu-admin', 'route', NULL, 'xplaya_admin_help', 'xplaya_admin_help', 'Admin.help', 'Ayuda', 'help-circle', 1, 1, 9);

-- Informes y tableros: solo un administrador los crea. active_route_prefix
-- cubre todas sus rutas.
INSERT INTO xplaya_menu_item
    (id, parent_id, kind, entity_type, route_name, active_route_prefix, label_key, label_default, icon, requires_admin, visible, sort_order)
VALUES
    ('menu-admin-reports', 'menu-admin', 'route', NULL, 'xplaya_admin_reports', 'xplaya_admin_report', 'Admin.reports', 'Informes', 'chart-bar', 1, 1, 10),
    ('menu-admin-dashboards', 'menu-admin', 'route', NULL, 'xplaya_admin_dashboards', 'xplaya_admin_dashboard', 'Admin.dashboards', 'Tableros', 'layout-dashboard', 1, 1, 11);

-- ------------------------------------------------------------
-- Etiquetas en inglés (en_US) de las entidades del sistema, sus campos y el menú.
-- INSERT IGNORE: no pisa ninguna etiqueta en_US que ya exista (por ejemplo una
-- que un administrador editó desde Etiquetas); solo agrega las que faltan.
-- Es repetible sin efecto la segunda vez. Los ids van derivados de la clave para
-- caber en VARCHAR(24).
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-eaeb30f9f18e0c50', 'Task', 'en_US', 'Task'),
    ('en-688b5e8afc7fa22e', 'Task.plural', 'en_US', 'Tasks'),
    ('en-f0cf92f8040731f9', 'Task.name', 'en_US', 'Name'),
    ('en-5b6ecffeadd75214', 'Task.description', 'en_US', 'Description'),
    ('en-95fb43cb489c7975', 'Task.status', 'en_US', 'Status'),
    ('en-610da07829e335d7', 'Task.dateEnd', 'en_US', 'Due date'),
    ('en-7040f2819b693168', 'Task.parentType', 'en_US', 'Parent type'),
    ('en-d1359af593e4d028', 'Task.parentId', 'en_US', 'Parent'),
    ('en-bb274ce2380b999f', 'Task.parent', 'en_US', 'Parent'),
    ('en-7a9b9a72308a5509', 'Task.caseCode', 'en_US', 'Case code'),
    ('en-118797511e7b2414', 'Task.assignedUserId', 'en_US', 'Assigned user'),
    ('en-cbc5cde7ae4fb08b', 'Task.createdAt', 'en_US', 'Created at'),
    ('en-1d5a6515f0da5a28', 'Task.modifiedAt', 'en_US', 'Modified at'),
    ('en-a0a3a1e456d933f9', 'Task.createdById', 'en_US', 'Created by'),
    ('en-81b18b919c32ca9c', 'Task.modifiedById', 'en_US', 'Modified by'),
    ('en-dc42b02484f0ee70', 'Task.teams', 'en_US', 'Teams'),
    ('en-8f9bfe9d1345237c', 'User', 'en_US', 'User'),
    ('en-f34b110f7828ffbc', 'User.plural', 'en_US', 'Users'),
    ('en-2926d6b0eb3e112f', 'User.name', 'en_US', 'Name'),
    ('en-bae0c9ffe7ee7b9c', 'User.email', 'en_US', 'Email'),
    ('en-9aff5592d0966a29', 'User.userType', 'en_US', 'User type'),
    ('en-92190f1d214426eb', 'User.isAdmin', 'en_US', 'Administrator'),
    ('en-b13b1b3eb2967955', 'User.isActive', 'en_US', 'Active'),
    ('en-4afb59604fa57036', 'User.createdAt', 'en_US', 'Created at'),
    ('en-cd69718f2cabf9e3', 'User.modifiedAt', 'en_US', 'Modified at'),
    ('en-e98202f17fb2b7d9', 'User.teams', 'en_US', 'Teams'),
    ('en-082a4ea5872da348', 'User.roles', 'en_US', 'Roles'),
    ('en-ac848fa228f49ba2', 'Team', 'en_US', 'Team'),
    ('en-6da9d900f53a7879', 'Team.plural', 'en_US', 'Teams'),
    ('en-24564f041bf07d8d', 'Team.name', 'en_US', 'Name'),
    ('en-e4454222424dea92', 'Team.description', 'en_US', 'Description'),
    ('en-572d633840b6d029', 'Team.createdAt', 'en_US', 'Created at'),
    ('en-1c34b308ba1acb62', 'Team.modifiedAt', 'en_US', 'Modified at'),
    ('en-f981571ef6c1e5b2', 'Team.users', 'en_US', 'Users'),
    ('en-bbbabdbe1b262f75', 'Role', 'en_US', 'Role'),
    ('en-ec5925bee5c6169c', 'Role.plural', 'en_US', 'Roles'),
    ('en-cc47c96b9133cb62', 'Role.name', 'en_US', 'Name'),
    ('en-8aab8edd5deb56cd', 'Role.description', 'en_US', 'Description'),
    ('en-aae43274498460c0', 'Role.isSynthetic', 'en_US', 'Synthetic'),
    ('en-58934ff43894c428', 'Role.grantsFullEntityAccess', 'en_US', 'Grants full access to every entity'),
    ('en-6fa34c1b5cd9a30e', 'Role.createdAt', 'en_US', 'Created at'),
    ('en-fe86267010853fe3', 'Role.modifiedAt', 'en_US', 'Modified at'),
    ('en-cad176cb0c340c8b', 'Role.users', 'en_US', 'Users'),
    ('en-b021df6aac4654c4', 'Label', 'en_US', 'Label'),
    ('en-ea6a6e4b6cc7e82c', 'Label.plural', 'en_US', 'Labels'),
    ('en-a3fe4f70cc032419', 'Label.labelKey', 'en_US', 'Label key'),
    ('en-2c8fca833d767d5e', 'Label.locale', 'en_US', 'Language'),
    ('en-8d20a2c81dbffa54', 'Label.label', 'en_US', 'Text'),
    ('en-1c0210b2e5cd860f', 'Label.createdAt', 'en_US', 'Created at'),
    ('en-d16bebceefc4af2b', 'Label.modifiedAt', 'en_US', 'Modified at'),
    ('en-fb7dddaaa775c082', 'Moneda', 'en_US', 'Currency'),
    ('en-c14babc18d92319c', 'Moneda.plural', 'en_US', 'Currencies'),
    ('en-86fe67a290ec0dee', 'Moneda.name', 'en_US', 'Name'),
    ('en-daeafada69560ed7', 'Moneda.detail', 'en_US', 'Detail'),
    ('en-f6c148988a11a880', 'Moneda.codigo', 'en_US', 'Code'),
    ('en-e898f7162c44a007', 'Moneda.tasaConversion', 'en_US', 'Exchange rate'),
    ('en-83f499a540b13230', 'Parameter', 'en_US', 'Parameter'),
    ('en-70494f31aae38510', 'Parameter.plural', 'en_US', 'Parameters'),
    ('en-4732f45d7e130590', 'Parameter.name', 'en_US', 'Name'),
    ('en-9be87c3946b88393', 'Parameter.detail', 'en_US', 'Detail'),
    ('en-b7b79e02cc4bd547', 'Parameter.code', 'en_US', 'Code'),
    ('en-a86dfaf72fce349e', 'Parameter.value', 'en_US', 'Value'),
    ('en-da9b02f0ebd6db7f', 'Dashboard.nav', 'en_US', 'Home'),
    ('en-bcf561c5574a0979', 'Admin.nav', 'en_US', 'Administration'),
    ('en-6d873993eae89d66', 'Admin.entities', 'en_US', 'Entities'),
    ('en-fb04d1c7d7b42634', 'Admin.menu', 'en_US', 'Menu'),
    ('en-595d786771066cbe', 'Admin.permissions', 'en_US', 'Permissions'),
    ('en-4e8b757eab432e73', 'Admin.settings', 'en_US', 'General settings'),
    ('en-73b068485a5891b5', 'Admin.setupIa', 'en_US', 'AI Setup'),
    ('en-da2431ce0ac04ce9', 'Admin.automations', 'en_US', 'Automation rules'),
    ('en-05669dd897b2fc1c', 'Admin.printTemplates', 'en_US', 'Print templates'),
    ('en-af203d6d5bb7cad4', 'Admin.help', 'en_US', 'Help'),
    ('en-b4f1c1ecb1163976', 'Admin.reports', 'en_US', 'Reports'),
    ('en-cb71a694c2cb334b', 'Admin.dashboards', 'en_US', 'Dashboards');

-- Textos de la interfaz de la lista de entidades y del detalle de una entidad (Esquema).
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-b284903b031996d8', 'Ui.schema.administration', 'en_US', 'Administration'),
    ('en-1947e39cbd5a2fe2', 'Ui.schema.schema', 'en_US', 'Schema'),
    ('en-ef0ba1216b3c6eed', 'Ui.schema.newEntity', 'en_US', 'New entity'),
    ('en-2f34d70f9637fa6d', 'Ui.schema.entity', 'en_US', 'Entity'),
    ('en-b3e38a5b7381d82f', 'Ui.schema.table', 'en_US', 'Table'),
    ('en-1ba6c178b9c6a239', 'Ui.schema.scope', 'en_US', 'Scope'),
    ('en-4a35cad9e4ff3641', 'Ui.schema.fields', 'en_US', 'Fields'),
    ('en-46f5b5541e399a86', 'Ui.schema.viewRecords', 'en_US', 'View records'),
    ('en-02ec0a632b161498', 'Ui.schema.noEntities', 'en_US', 'No entities'),
    ('en-fbda2951fcd55b97', 'Ui.schema.tabUser', 'en_US', 'User'),
    ('en-b34b87aba5a334de', 'Ui.schema.tabSystem', 'en_US', 'System'),
    ('en-023f563f602969f0', 'Ui.schema.formulas', 'en_US', 'Formulas'),
    ('en-447b7b32b0b71a2a', 'Ui.schema.configured', 'en_US', 'configured'),
    ('en-42f41fc751b99abe', 'Ui.schema.layoutDetail', 'en_US', 'Detail'),
    ('en-a3445cc52d8f8ce5', 'Ui.schema.layoutList', 'en_US', 'List'),
    ('en-1e7d90ae0d267327', 'Ui.schema.layoutSearch', 'en_US', 'Search'),
    ('en-f315e119296558e8', 'Ui.schema.layoutSmallList', 'en_US', 'Compact list (Parent view)'),
    ('en-4e8f52c982ea7509', 'Ui.schema.layoutSmallDetail', 'en_US', 'Compact detail (create/edit modal)'),
    ('en-9b90164ec919ca40', 'Ui.schema.layoutRelations', 'en_US', 'Relations (Parent view)'),
    ('en-905bcd784db2f082', 'Ui.schema.dependencies', 'en_US', 'Dependencies'),
    ('en-10e9a5d3337d98b7', 'Ui.schema.newRelation', 'en_US', 'New relation'),
    ('en-f0b24da4af841038', 'Ui.schema.addField', 'en_US', 'Add field'),
    ('en-c58e43943d0aae7b', 'Ui.schema.enableFirst', 'en_US', 'Enable customization first'),
    ('en-626bbdc4f69463f9', 'Ui.schema.options', 'en_US', 'Options'),
    ('en-809b2f92f5cb24fc', 'Ui.schema.deleteEntity', 'en_US', 'Delete entity'),
    ('en-05d726033f0c55db', 'Ui.schema.confirmDeleteEntity', 'en_US', 'Delete the entity "%name%"? The table and data are NOT deleted (soft delete), but relations that still use it are left orphaned.'),
    ('en-980da705867d09f3', 'Ui.schema.codeDefined', 'en_US', 'is defined in code (EntityRegistry). To add fields to it from here you must enable customization first — it does not delete or change anything that already exists, it only allows adding new fields.'),
    ('en-a7826ce831bc7b6e', 'Ui.schema.enableCustomization', 'en_US', 'Enable customization'),
    ('en-7e2ca59466c9aa68', 'Ui.schema.customizationDisabled', 'en_US', 'has customization disabled — fields already added keep working, but new fields cannot be added until it is re-enabled (button at the top right).'),
    ('en-35011d006f5c1a4c', 'Ui.schema.noFields', 'en_US', 'has no fields. Until it has one, its records cannot be created: the "New" button does not appear even if your role has permission.'),
    ('en-d532948d80fb6b73', 'Ui.schema.addFieldHint', 'en_US', 'Add a field with the button above.'),
    ('en-13d8da3912fa7679', 'Ui.schema.scopeWord', 'en_US', 'scope'),
    ('en-61f46470a42c9df0', 'Ui.schema.editableByDefault', 'en_US', 'editable by default'),
    ('en-4ac8f222fba80ea6', 'Ui.schema.relations', 'en_US', 'Relations'),
    ('en-14dbbe7adcccdf10', 'Ui.schema.link', 'en_US', 'Link'),
    ('en-fc135782a2f59e14', 'Ui.schema.type', 'en_US', 'Type'),
    ('en-18976e757d6b7d7e', 'Ui.schema.relatedEntity', 'en_US', 'Related entity'),
    ('en-7c225b76eaa40ecb', 'Ui.schema.confirmDeleteRelation', 'en_US', 'Delete this relation? The field it created is not deleted.'),
    ('en-20cf30886415d121', 'Ui.schema.delete', 'en_US', 'Delete'),
    ('en-0e4de81e4f9e4251', 'Ui.schema.field', 'en_US', 'Field'),
    ('en-94bd775069a6465e', 'Ui.schema.column', 'en_US', 'Column'),
    ('en-0b9527b2eaef898f', 'Ui.schema.nullable', 'en_US', 'Nullable'),
    ('en-142f24d061d75a06', 'Ui.schema.visibility', 'en_US', 'Visibility'),
    ('en-050851a36b56af90', 'Ui.schema.personalData', 'en_US', 'Personal data'),
    ('en-5a6e97334b7cd4dc', 'Ui.schema.readOnly', 'en_US', 'Read only'),
    ('en-c21a1c22e01c8898', 'Ui.schema.formulaFilledTitle', 'en_US', 'This field is filled by the entity formula'),
    ('en-b8f34538dcbbbed0', 'Ui.schema.formulaFilled', 'en_US', 'Calculated by the formula'),
    ('en-5c05d2a774664ae7', 'Ui.schema.edit', 'en_US', 'Edit'),
    ('en-3afcd582d48cb554', 'Ui.schema.values', 'en_US', 'Values'),
    ('en-077d2c50616176fa', 'Ui.schema.changeType', 'en_US', 'Change type'),
    ('en-f4c3acba8e5cb39f', 'Ui.schema.confirmDeleteField', 'en_US', 'Delete the field "%name%"? The column and its data are NOT deleted (soft delete).'),
    ('en-ff8b925a5c16a8ef', 'Ui.schema.yes', 'en_US', 'yes'),
    ('en-d5d668773860b37a', 'Ui.schema.no', 'en_US', 'no'),
    ('en-e778464c451daa3a', 'Ui.schema.filterEntities', 'en_US', 'Filter entities…'),
    ('en-d1694c7cb89bcadc', 'Ui.schema.filterFields', 'en_US', 'Filter fields…'),
    ('en-0f094dd8e65cc05a', 'Ui.schema.anyPolymorphic', 'en_US', 'any (polymorphic)');

-- Textos de la interfaz (pantallas de administración, registros, tableros, login).
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-78806dfdf5c4247f', 'Ui.ayuda', 'en_US', 'Help'),
    ('en-0a84efee0f157530', 'Ui.cambiarTema', 'en_US', 'Change theme'),
    ('en-6f7e66a586cc87d9', 'Ui.idioma', 'en_US', 'Language'),
    ('en-a17742e89e89ac92', 'Ui.cerrarSesion', 'en_US', 'Log out'),
    ('en-03b2e7fdd5c133a0', 'Ui.miUsuario', 'en_US', 'My user'),
    ('en-593e64f650e02bc9', 'Ui.menuDeSesion', 'en_US', 'Session menu'),
    ('en-4c4fe6bf8e61dab5', 'Ui.cambiarEntreTemaClaroYOscuro', 'en_US', 'Switch between light and dark theme'),
    ('en-9c4706b74ee93474', 'Ui.cerrarLaAyuda', 'en_US', 'Close help'),
    ('en-fb4146242a57420f', 'Ui.volver', 'en_US', 'Back'),
    ('en-b741509a07f2ba9d', 'Ui.guardar', 'en_US', 'Save'),
    ('en-c140a427fb6186b8', 'Ui.laReglaNoSeGuardo', 'en_US', 'The rule was not saved:'),
    ('en-e2dd2d30e3060325', 'Ui.nombre', 'en_US', 'Name'),
    ('en-f0b374433b69bb3c', 'Ui.entidad', 'en_US', 'Entity'),
    ('en-b49f8f80700a94cc', 'Ui.eligeUnaEntidad', 'en_US', '— Choose an entity —'),
    ('en-1b231917a9d18159', 'Ui.cuandoCorre', 'en_US', 'When it runs'),
    ('en-42bcec8a05c0aa73', 'Ui.modoDeEjecucion', 'en_US', 'Execution mode'),
    ('en-119e73220630540f', 'Ui.atomicaDentroDelGuardadoSiFalla', 'en_US', 'Atomic: inside the save, so if it fails everything is rolled back'),
    ('en-a75910996720dda9', 'Ui.eventualDespuesDeGuardarSiFalla', 'en_US', 'Eventual: after saving, if it fails, the record stays saved'),
    ('en-087b4ceb70176204', 'Ui.condiciones', 'en_US', 'Conditions'),
    ('en-f21024e9b3993124', 'Ui.insertarPlantillaAlFinal', 'en_US', 'Insert template at the end:'),
    ('en-3f74df05cf14e6f7', 'Ui.vistaDelFlujo', 'en_US', 'Flow view'),
    ('en-7b3c78e1caea68d3', 'Ui.acciones', 'en_US', 'Actions'),
    ('en-4845b0ec44a5e813', 'Ui.esteRegistroUOtraEntidad', 'en_US', 'This record or another entity:'),
    ('en-80441e599d9b721d', 'Ui.ofrecerAcciones', 'en_US', 'offer actions'),
    ('en-64174f18a55d5dec', 'Ui.registrosRelacionados', 'en_US', 'Related records:'),
    ('en-f8ff44f8c974a095', 'Ui.condicionesEnJson', 'en_US', 'Conditions in JSON'),
    ('en-6ae7bd56c28ccbdf', 'Ui.elCampoEsIgualAlValor', 'en_US', 'The field equals the value'),
    ('en-cf42d7b741b906c3', 'Ui.elCampoEsDistintoDelValor', 'en_US', 'The field differs from the value'),
    ('en-d1bf1071613dc8cd', 'Ui.elCampoEstaVacio', 'en_US', 'The field is empty'),
    ('en-a956faf20bcd0df6', 'Ui.elCampoNoEstaVacio', 'en_US', 'The field is not empty'),
    ('en-887e516d7c165cf6', 'Ui.elCampoCambioEnEsteGuardado', 'en_US', 'The field changed in this save'),
    ('en-5b25f79f2e90fec0', 'Ui.elCampoNoCambioEnEste', 'en_US', 'The field did not change in this save'),
    ('en-4caeab5568ab0a65', 'Ui.elValorAnteriorDelCampoEra', 'en_US', 'The previous value of the field was this'),
    ('en-db80ec440847b5d8', 'Ui.elValorAnteriorDelCampoNo', 'en_US', 'The previous value of the field was not this'),
    ('en-36c57c19998d0fd0', 'Ui.seCumpleUnaExpresion', 'en_US', 'An expression is met'),
    ('en-7298b6718e74ad47', 'Ui.accionesEnJson', 'en_US', 'Actions in JSON'),
    ('en-9dbe2a034f955999', 'Ui.insertaAlFinalCreaUnRegistro', 'en_US', 'Inserts at the end: creates a record of another entity'),
    ('en-5c687596ca5f197b', 'Ui.asignaCamposDeEsteRegistroO', 'en_US', 'Assigns fields of this record or of a relation'),
    ('en-287c4612e161dd54', 'Ui.ofreceBotonesDeAccionEnEste', 'en_US', 'Offers action buttons on this record: assigns the list of available actions to the buttons field'),
    ('en-e3a028053ce13faf', 'Ui.sumaORestaAUnCampo', 'en_US', 'Adds to or subtracts from a numeric field'),
    ('en-32786b61fcc11b42', 'Ui.agregaUnComentarioAlHistorial', 'en_US', 'Adds a comment to the history'),
    ('en-47a08f8ebd64c5f5', 'Ui.bloqueaEsteRegistroNadieLoEdita', 'en_US', 'Locks this record: nobody can edit or delete it'),
    ('en-c45928f23eda5361', 'Ui.desbloqueaEsteRegistro', 'en_US', 'Unlocks this record'),
    ('en-91f5c3acd2bd09ae', 'Ui.rechazaElGuardadoConUnMensaje', 'en_US', 'Rejects the save with a message'),
    ('en-97f247b2fa826383', 'Ui.repiteAccionesPorCadaRegistroDe', 'en_US', 'Repeats actions for each record of a relation'),
    ('en-bcbb3418289aa8a8', 'Ui.asignaCamposDeLosRegistrosDe', 'en_US', 'Assigns fields of the records of a relation'),
    ('en-dc8e50109c949c9c', 'Ui.sumaORestaAUnCampo2', 'en_US', 'Adds to or subtracts from a numeric field of a related record'),
    ('en-cd2b19d2dc131922', 'Ui.agregaUnComentarioAlHistorialDe', 'en_US', 'Adds a comment to the history of a related record'),
    ('en-0518f4307a1de9a5', 'Ui.bloqueaLosRegistrosDeUnaRelacion', 'en_US', 'Locks the records of a relation'),
    ('en-ea3c67528f0afd04', 'Ui.desbloqueaLosRegistrosDeUnaRelacion', 'en_US', 'Unlocks the records of a relation'),
    ('en-9085efcb5d50684b', 'Ui.ejecuciones', 'en_US', 'Runs'),
    ('en-6be59b34789d1e8d', 'Ui.nuevaRegla', 'en_US', 'New rule'),
    ('en-6d9343837127c48a', 'Ui.regla', 'en_US', 'Rule'),
    ('en-27d0f8415d46187c', 'Ui.evento', 'en_US', 'Event'),
    ('en-4dd1fcb9ca3bea0a', 'Ui.modo', 'en_US', 'Mode'),
    ('en-2c59c27270eca390', 'Ui.origen', 'en_US', 'Origin'),
    ('en-c9fe55b09e82c78c', 'Ui.estado', 'en_US', 'Status'),
    ('en-3101d0e4e3cccd87', 'Ui.activa', 'en_US', 'Active'),
    ('en-f4500229f19c3446', 'Ui.desactivada', 'en_US', 'Disabled'),
    ('en-bd72ae58e7f8715d', 'Ui.editar', 'en_US', 'Edit'),
    ('en-75fdbde4c78212de', 'Ui.borrar', 'en_US', 'Delete'),
    ('en-7e8cc7bdb215482a', 'Ui.todaviaNoHayReglasAutomaticas', 'en_US', 'There are no automatic rules yet'),
    ('en-25d15460be57c2a6', 'Ui.creaLaPrimeraOPideselaAl', 'en_US', 'Create the first one, or ask the setup assistant (Setup AI).'),
    ('en-efdc67706aa66beb', 'Ui.reglas', 'en_US', 'Rules'),
    ('en-a258f83595a3c96d', 'Ui.todas', 'en_US', 'All'),
    ('en-8af4474f1574d54c', 'Ui.cuando', 'en_US', 'When'),
    ('en-6d01864f6218d4c8', 'Ui.registro', 'en_US', 'Record'),
    ('en-855b7de8a2921786', 'Ui.detalle', 'en_US', 'Detail'),
    ('en-5bdf0f7038a09773', 'Ui.paso', 'en_US', 'Step'),
    ('en-c81570d79c928f1a', 'Ui.pasoS', 'en_US', 'step(s)'),
    ('en-1f805f3cf04a7402', 'Ui.sinEjecuciones', 'en_US', 'No runs'),
    ('en-16858dcaa82fae29', 'Ui.unaEjecucionSeRegistraCadaVez', 'en_US', 'A run is recorded every time a rule meets its conditions.'),
    ('en-0f129b40f475c652', 'Ui.filtrarPorEstado', 'en_US', 'Filter by status'),
    ('en-4fc0a3ac217636ac', 'Ui.elTableroNoSeGuardo', 'en_US', 'The dashboard was not saved:'),
    ('en-c985be703c80708f', 'Ui.quienLoVe', 'en_US', 'Who can see it'),
    ('en-93370a47d911576e', 'Ui.todaviaNoHayRoles', 'en_US', 'There are no roles yet.'),
    ('en-3fd54f7b245b98d1', 'Ui.distribucion', 'en_US', 'Layout'),
    ('en-1c7218834d742014', 'Ui.guardarDistribucion', 'en_US', 'Save layout'),
    ('en-3b49ac8817a109f2', 'Ui.agregarUnPanel', 'en_US', 'Add a panel'),
    ('en-a194a4c5ef915d8b', 'Ui.tipoDePanel', 'en_US', 'Panel type'),
    ('en-3778f8dd480b9cf6', 'Ui.informe', 'en_US', 'Report'),
    ('en-883b978063b35993', 'Ui.permitirVerElDetalle', 'en_US', 'Allow viewing the detail'),
    ('en-442d3edf5ab6515f', 'Ui.agregar', 'en_US', 'Add'),
    ('en-d8be891484672595', 'Ui.primeroCreaUn', 'en_US', 'First create a'),
    ('en-0373ad683bf81d93', 'Ui.informe2', 'en_US', 'report'),
    ('en-ac8342c55e1cf754', 'Ui.paraPoderMostrarloAqui', 'en_US', 'to be able to show it here.'),
    ('en-579c52c419cbc480', 'Ui.guardaElTableroParaPoderAgregarle', 'en_US', 'Save the dashboard to be able to add panels to it.'),
    ('en-c93c3a1cd97c5ffa', 'Ui.informes', 'en_US', 'Reports'),
    ('en-c848307a78acd4be', 'Ui.nuevoTablero', 'en_US', 'New dashboard'),
    ('en-13182457ed511e49', 'Ui.tablero', 'en_US', 'Dashboard'),
    ('en-b55f6a40c98e9362', 'Ui.paneles', 'en_US', 'Panels'),
    ('en-3651387d0ebdad82', 'Ui.todaviaNoHayTableros', 'en_US', 'There are no dashboards yet'),
    ('en-689b216ccd3d1c1c', 'Ui.creaUnoYAgregaleInformesComo', 'en_US', 'Create one and add reports to it as panels.'),
    ('en-72a0743e850808a2', 'Ui.exportar', 'en_US', 'Export'),
    ('en-d162f756da4c4127', 'Ui.laAyudaNoSeGuardo', 'en_US', 'The help was not saved:'),
    ('en-bff06f95a02c580c', 'Ui.contenidoYaml', 'en_US', 'Content (YAML)'),
    ('en-873acda389d507c0', 'Ui.campos', 'en_US', 'Fields'),
    ('en-5f82bdcf8469765f', 'Ui.identidadDeLaAyudaMinusculasNumeros', 'en_US', 'Help identity: lowercase letters, numbers and hyphens. It cannot be changed.'),
    ('en-29c7330e7c46df2b', 'Ui.tituloYUnaLineaQueDice', 'en_US', 'Title and a line saying what it is for.'),
    ('en-863c692e89b1fcd1', 'Ui.idsDeRolQueLaVen', 'en_US', 'Role ids that can see it, for example'),
    ('en-f621eb355e34e808', 'Ui.vacioTodos', 'en_US', '. Empty = everyone.'),
    ('en-6690846e4e3c5992', 'Ui.pantallasExtraDondeSeOfreceComo', 'en_US', 'Extra screens where it is offered, such as'),
    ('en-77b5a508a0ebdfe6', 'Ui.losContextosDeLosPasosSe', 'en_US', '. The contexts of the steps are added automatically.'),
    ('en-8e219665377622e0', 'Ui.listaDePasosCon', 'en_US', 'List of steps with'),
    ('en-3f4a6abb63444c37', 'Ui.ySiQuieres', 'en_US', 'and, if you want,'),
    ('en-a6b1a7b42086f57f', 'Ui.enElTexto', 'en_US', '). In the text:'),
    ('en-f584e4ca76b2dc06', 'Ui.negrita', 'en_US', '**bold**'),
    ('en-008c45c84bcbe7f3', 'Ui.cursiva', 'en_US', '*italic*'),
    ('en-67a472bd3191b16b', 'Ui.codigo', 'en_US', '`code`'),
    ('en-790abb2ec56286d0', 'Ui.claveDeLaAyudaQueSigue', 'en_US', 'Key of the help that follows.'),
    ('en-7e40b2fa35a87e6e', 'Ui.nuevaAyuda', 'en_US', 'New help'),
    ('en-7d2fb11e65a09762', 'Ui.clave', 'en_US', 'Key'),
    ('en-c1b23cc7eeadceef', 'Ui.titulo', 'en_US', 'Title'),
    ('en-bdfbbb1bd9505536', 'Ui.versionSemilla', 'en_US', 'Seed version'),
    ('en-cbe8efca76f59be2', 'Ui.ediciones', 'en_US', 'Edits'),
    ('en-a6cf89ed26e93412', 'Ui.todos', 'en_US', 'All'),
    ('en-7e7306343a325528', 'Ui.todaviaNoHayAyudas', 'en_US', 'There is no help yet'),
    ('en-7b13d6ebecca1dd6', 'Ui.creaLaPrimeraOImportaUn', 'en_US', 'Create the first one or import a seed file with'),
    ('en-c4d83cc9f606db9b', 'Ui.menu', 'en_US', 'Menu'),
    ('en-28d6c0dc919c1fe5', 'Ui.editarItem', 'en_US', '/ Edit item'),
    ('en-d56f7e629678f795', 'Ui.cancelar', 'en_US', 'Cancel'),
    ('en-ae563b29525db985', 'Ui.tipo', 'en_US', 'Type:'),
    ('en-863fdb2b55b22a2f', 'Ui.entidad2', 'en_US', 'Entity:'),
    ('en-62e784aafaa0b0e1', 'Ui.ruta', 'en_US', 'Route:'),
    ('en-2448653c724cc7cc', 'Ui.claveDeEtiqueta', 'en_US', 'Label key:'),
    ('en-a195aace89fbe74c', 'Ui.etiqueta', 'en_US', 'Label'),
    ('en-5f759ea0388b2d5c', 'Ui.icono', 'en_US', 'Icon'),
    ('en-f340e0a90e133dc4', 'Ui.soloVisibleParaAdministradores', 'en_US', 'Only visible to administrators'),
    ('en-103ae058792ee2c1', 'Ui.rutaInternaOHttps', 'en_US', '/internal-path or https://…'),
    ('en-b67059c97071991f', 'Ui.nivelSuperior', 'en_US', 'Top level'),
    ('en-b3853c687402c345', 'Ui.moverAGrupo', 'en_US', 'Move to group'),
    ('en-e9efdab9a5f9c114', 'Ui.nuevoGrupo', 'en_US', 'New group'),
    ('en-07b74b246d038deb', 'Ui.soloAdmin', 'en_US', 'Admin only'),
    ('en-39ec0f2e1f734de5', 'Ui.crearGrupo', 'en_US', 'Create group'),
    ('en-f50b72a3d509973e', 'Ui.nuevoLinkPersonalizado', 'en_US', 'New custom link'),
    ('en-5b3ad05935a9ffbf', 'Ui.pEjFolder', 'en_US', 'e.g. folder'),
    ('en-fdab5c8aa8562187', 'Ui.crearLink', 'en_US', 'Create link'),
    ('en-714e3239fff8f1c4', 'Ui.grupo', 'en_US', 'group'),
    ('en-b4333d696b01cdea', 'Ui.soloAdministradores', 'en_US', 'Administrators only'),
    ('en-4e6ecfc20f72219e', 'Ui.sinItemsEnEsteGrupo', 'en_US', 'No items in this group.'),
    ('en-1167b4d88357d1f2', 'Ui.sinItemsDeMenu', 'en_US', 'No menu items'),
    ('en-a62343cdc4f082e4', 'Ui.pEjLink', 'en_US', 'e.g. link'),
    ('en-66a046db9f51fc20', 'Ui.permisos', 'en_US', 'Permissions'),
    ('en-a976dfb047df568d', 'Ui.excepcionesDeCampo', 'en_US', '/ Field exceptions ·'),
    ('en-4f430ad54816fb42', 'Ui.campo', 'en_US', 'Field'),
    ('en-d2dc66fc7310b515', 'Ui.hereda', 'en_US', 'Inherits'),
    ('en-5bbbf72131d2d6ef', 'Ui.sinAcceso', 'en_US', 'No access'),
    ('en-bfacc494dadd5404', 'Ui.soloLectura', 'en_US', 'Read only'),
    ('en-fec32a5d20a99b9d', 'Ui.lecturaYEdicion', 'en_US', 'Read and edit'),
    ('en-1b9387b257909755', 'Ui.noTieneCamposAsegurables', 'en_US', 'has no securable fields'),
    ('en-56924bc02db81d50', 'Ui.guardarExcepciones', 'en_US', 'Save exceptions'),
    ('en-c5bc5c026e2ba531', 'Ui.nuevoRol', 'en_US', 'New role'),
    ('en-7f802622b705dbb5', 'Ui.rol', 'en_US', 'Role'),
    ('en-d98e444979a60f03', 'Ui.descripcion', 'en_US', 'Description'),
    ('en-8ba24f41a5e7b9ce', 'Ui.accesoCompletoAutomatico', 'en_US', 'automatic full access'),
    ('en-2ac43ffad390c7cc', 'Ui.rolDeServicio', 'en_US', 'service role'),
    ('en-56db9b539ee52f21', 'Ui.administrarPermisos', 'en_US', 'Manage permissions'),
    ('en-98e262ba874abdc2', 'Ui.sinRoles', 'en_US', 'No roles'),
    ('en-6b6732bace9425da', 'Ui.editarRol', 'en_US', 'Edit role'),
    ('en-b4035529d833cfcd', 'Ui.matrizDePermisosPorEntidad', 'en_US', 'Permission matrix by entity'),
    ('en-2067782c2ac58ac8', 'Ui.equipo', 'en_US', 'Team'),
    ('en-d203975a10f96f29', 'Ui.propios', 'en_US', 'Own'),
    ('en-36d49cea0f6d50e4', 'Ui.cambioSinGuardar', 'en_US', 'Unsaved change'),
    ('en-75ebed2f02705d8a', 'Ui.excepcionesDeCampo2', 'en_US', 'Field exceptions'),
    ('en-c7d6068c5c3ee31c', 'Ui.guardarMatriz', 'en_US', 'Save matrix'),
    ('en-96cf3ba4613d80d7', 'Ui.leyendaDeColores', 'en_US', 'Color legend'),
    ('en-e8e83fcb0f8cd39d', 'Ui.permisosGlobales', 'en_US', 'Global permissions'),
    ('en-1f62aab93e3e32bc', 'Ui.permiso', 'en_US', 'Permission'),
    ('en-15c02135400e6e2e', 'Ui.valor', 'en_US', 'Value'),
    ('en-ef001b6653c84e15', 'Ui.sinEstablecer', 'en_US', 'Not set'),
    ('en-8d84dfef0d40fff2', 'Ui.aplicado', 'en_US', 'applied'),
    ('en-d1fd6debd8b20624', 'Ui.sinImplementarAun', 'en_US', 'not implemented yet'),
    ('en-84e997f371267cf5', 'Ui.guardarPermisosGlobales', 'en_US', 'Save global permissions'),
    ('en-8a7a55bdda3d870b', 'Ui.declaradoEnElModeloPeroTodavia', 'en_US', 'Declared in the model, but no function consults it yet.'),
    ('en-ef195e6b7393a466', 'Ui.vistaPrevia', 'en_US', 'Preview'),
    ('en-c1a8b70174c7522e', 'Ui.laPlantillaNoSeGuardo', 'en_US', 'The template was not saved:'),
    ('en-0e8520fe7b66e555', 'Ui.papel', 'en_US', 'Paper'),
    ('en-1438099fe0993510', 'Ui.orientacion', 'en_US', 'Orientation'),
    ('en-cdd2dffb16872305', 'Ui.vertical', 'en_US', 'Portrait'),
    ('en-3094aa9feecbd50a', 'Ui.horizontal', 'en_US', 'Landscape'),
    ('en-2bb38c0f4bb25895', 'Ui.altoDeLaCabeceraMm', 'en_US', 'Header height (mm)'),
    ('en-85b35db9519cf004', 'Ui.altoDelPieMm', 'en_US', 'Footer height (mm)'),
    ('en-e46a0afcb6d20637', 'Ui.nombreDelArchivo', 'en_US', 'File name'),
    ('en-667f75afbf834535', 'Ui.cabecera', 'en_US', 'Header'),
    ('en-3c43c8ec28b34a12', 'Ui.cuerpo', 'en_US', 'Body'),
    ('en-18d0fffd7e52e2d4', 'Ui.insertarPlantillaBase', 'en_US', 'Insert base template'),
    ('en-28970a02b6ddb7a0', 'Ui.pieDePagina', 'en_US', 'Page footer'),
    ('en-8fe7ce0c68b447c1', 'Ui.quePuedesEscribir', 'en_US', 'What you can write'),
    ('en-2c11bfa78b7944be', 'Ui.eligeUnaEntidadParaVerSus', 'en_US', 'Choose an entity to see its fields.'),
    ('en-1e0ea852111bad80', 'Ui.formatos', 'en_US', 'Formats'),
    ('en-508a78064b67c50a', 'Ui.seAplicanConUnaBarra', 'en_US', 'They are applied with a pipe:'),
    ('en-c030bbf0b9a181b8', 'Ui.numeros', 'en_US', 'Numbers:'),
    ('en-4e102818346a59d3', 'Ui.1234MilDoscientosTreintaYCuatro', 'en_US', '(1234 → “one thousand two hundred thirty-four pesos”)'),
    ('en-0a4b802ddda45f54', 'Ui.texto', 'en_US', 'Text:'),
    ('en-51f12380cfc7e43e', 'Ui.fechas', 'en_US', 'Dates:'),
    ('en-402e80cf31ed4687', 'Ui.listas', 'en_US', 'Lists:'),
    ('en-82950167f118b350', 'Ui.otros', 'en_US', 'Other:'),
    ('en-dcbe4d32381de52a', 'Ui.recorrerVarios', 'en_US', 'Loop over several:'),
    ('en-2c246e4529e237ae', 'Ui.tambienEstan', 'en_US', 'There are also'),
    ('en-610566de54d5c0c3', 'Ui.unCampoQueNoPuedesLeer', 'en_US', '. A field you cannot read comes out empty.'),
    ('en-dc19f29e4511236a', 'Ui.nuevaPlantilla', 'en_US', 'New template'),
    ('en-a545681821e3e095', 'Ui.plantilla', 'en_US', 'Template'),
    ('en-0b3587d259e6e853', 'Ui.todaviaNoHayPlantillasDeImpresion', 'en_US', 'There are no print templates yet'),
    ('en-4d0379a68e6a0f28', 'Ui.creaLaPrimeraEligesLaEntidad', 'en_US', 'Create the first one: you choose the entity and start from a base template with all its fields.'),
    ('en-77ba5c6b5b5e85ce', 'Ui.condicionCampo', 'en_US', 'Condition: field'),
    ('en-2af4a7b4be9180cc', 'Ui.valorAdmiteListaSeparadaPorComas', 'en_US', 'Value (accepts a comma-separated list)'),
    ('en-901a4f67b9221b6f', 'Ui.funcionDeAgregacion', 'en_US', 'Aggregation function'),
    ('en-15c4ed76e51387da', 'Ui.campoNumericoSumAvg', 'en_US', 'Numeric field (SUM / AVG)'),
    ('en-330ef481d1e013e7', 'Ui.identificadorDeLaMetrica', 'en_US', 'Metric identifier'),
    ('en-fa04dc5e741924ba', 'Ui.formatoDelValor', 'en_US', 'Value format'),
    ('en-dfcfceb4cbe61971', 'Ui.condicionDelNumeradorCampo', 'en_US', 'Numerator condition: field'),
    ('en-0d9b75dbb0ce3f1a', 'Ui.condicionDelDenominadorCampo', 'en_US', 'Denominator condition: field'),
    ('en-92f6928f10113fc3', 'Ui.sobreQueEntidadQuieresElInforme', 'en_US', 'Which entity do you want the report on?'),
    ('en-a2acf95553bde964', 'Ui.elInformeNoSeGuardo', 'en_US', 'The report was not saved:'),
    ('en-71a73d1622fd2805', 'Ui.tipoDeVisualizacion', 'en_US', 'Visualization type'),
    ('en-1704c055a62895cc', 'Ui.metricas', 'en_US', 'Metrics'),
    ('en-c0865d128e29492a', 'Ui.agregarMetrica', 'en_US', 'Add metric'),
    ('en-26e3cc52ce885811', 'Ui.dimensiones', 'en_US', 'Dimensions'),
    ('en-7a615bb6061b87d6', 'Ui.agruparPorEjeX', 'en_US', 'Group by (X axis)'),
    ('en-81c7328fccf37625', 'Ui.granularidadSiEsFecha', 'en_US', 'Granularity (if it is a date)'),
    ('en-cb4c75a1859387a7', 'Ui.desglosarPorSeries', 'en_US', 'Break down by (series)'),
    ('en-05a77684253c82f4', 'Ui.nivelesDelDesgloseOpcional', 'en_US', 'Breakdown levels (optional)'),
    ('en-6aaa910cbcf5dae1', 'Ui.columnasDelListado', 'en_US', 'List columns'),
    ('en-aa5797aff2825949', 'Ui.filtrosYAlcance', 'en_US', 'Filters and scope'),
    ('en-1512dfbb629ba801', 'Ui.agregarCondicion', 'en_US', 'Add condition'),
    ('en-4d170a47382b61fd', 'Ui.campoDeFechaParaElPeriodo', 'en_US', 'Date field for the period'),
    ('en-8b0d642e83c4e86d', 'Ui.limiteDeGrupos', 'en_US', 'Group limit'),
    ('en-b1dea957b710bb92', 'Ui.limiteDeFilas', 'en_US', 'Row limit'),
    ('en-a86e6e049b7cf297', 'Ui.dondeSeMuestra', 'en_US', 'Where it is shown'),
    ('en-a27be5e7110a21f5', 'Ui.quitar', 'en_US', 'Remove'),
    ('en-e105c5189dbf7cdc', 'Ui.todaviaNoSeMuestraFueraDe', 'en_US', 'It is not shown outside dashboards yet.'),
    ('en-86cd1ef8ea93b26b', 'Ui.lugar', 'en_US', 'Place'),
    ('en-f960668c462fb3fe', 'Ui.colocar', 'en_US', 'Place'),
    ('en-0a54042e4bf95059', 'Ui.quitarCondicion', 'en_US', 'Remove condition'),
    ('en-dae704a5b18766c0', 'Ui.ejTotalvendido', 'en_US', 'E.g. TotalSold'),
    ('en-008daf15931996d8', 'Ui.empiezaConLetraSoloLetrasSin', 'en_US', 'Starts with a letter, only letters without accents, numbers and underscore'),
    ('en-60d64095a218d4a9', 'Ui.quitarMetrica', 'en_US', 'Remove metric'),
    ('en-19f914a8b9d202b6', 'Ui.nuevoInforme', 'en_US', 'New report'),
    ('en-4df87801cc67f087', 'Ui.grafico', 'en_US', 'Chart'),
    ('en-b5706ba4526737e1', 'Ui.todaviaNoHayInformes', 'en_US', 'There are no reports yet'),
    ('en-d9a987ecae82fc76', 'Ui.creaElPrimeroEligesLaEntidad', 'en_US', 'Create the first one: you choose the entity and what you want to measure.'),
    ('en-beaa1ed9b2b4f564', 'Ui.asiVeEsteInformeUnaPersona', 'en_US', 'This is how a person with your same permissions sees this report, over the data of'),
    ('en-8219239fb58e5f5b', 'Ui.noSeGuardoNadaCierraEsta', 'en_US', '. Nothing was saved. Close this tab to go back to the form.'),
    ('en-15ba60bad877434f', 'Ui.elInformeTodaviaNoPuedeEjecutarse', 'en_US', 'The report cannot run yet:'),
    ('en-eeaa91026267943d', 'Ui.verLasCifras', 'en_US', 'View the figures'),
    ('en-691b373b08ad6fd0', 'Ui.efecto', 'en_US', 'Effect'),
    ('en-93e8d504e601486a', 'Ui.mostrar', 'en_US', 'Show'),
    ('en-9f337636f7bf6fd8', 'Ui.obligatorio', 'en_US', 'Required'),
    ('en-69baaf598372a209', 'Ui.campoAfectado', 'en_US', 'Affected field'),
    ('en-e0e6efe152048d3e', 'Ui.eligeUnCampo', 'en_US', '— Choose a field —'),
    ('en-e61d77ada97671c3', 'Ui.soloSiElCampo', 'en_US', 'Only if the field'),
    ('en-52b846c1bad811f8', 'Ui.condicion', 'en_US', 'Condition'),
    ('en-4591ff7224ae038c', 'Ui.quitarRegla', 'en_US', 'Remove rule'),
    ('en-82b1f07bf39b8674', 'Ui.dependencias', 'en_US', '/ Dependencies'),
    ('en-936c9a983d7807fd', 'Ui.estaEntidadTodaviaNoTieneDependencias', 'en_US', 'This entity has no dependencies yet. Use "Add rule" to create the first one.'),
    ('en-6556414879619e0d', 'Ui.agregarRegla', 'en_US', 'Add rule'),
    ('en-54d7622448ad4c3a', 'Ui.formulas', 'en_US', '/ Formulas'),
    ('en-cac16e8334c5a8ae', 'Ui.guardarFormulas', 'en_US', 'Save formulas'),
    ('en-bb5acf25131ce248', 'Ui.formulaAlCrearOGuardar', 'en_US', 'Formula (on create or save)'),
    ('en-c13107fe90357a19', 'Ui.layoutDetalle', 'en_US', '/ Layout / Detail'),
    ('en-9dd0aab0b3ae10e7', 'Ui.agregarSeparador', 'en_US', 'Add separator'),
    ('en-850161bcaf49feca', 'Ui.camposDisponibles', 'en_US', 'Available fields'),
    ('en-e13668c5b2b78a34', 'Ui.todosLosCamposYaEstanEn', 'en_US', 'All fields are already in the layout.'),
    ('en-f0f5b0be6fd56800', 'Ui.ningunCampoCoincideConElFiltro', 'en_US', 'No field matches the filter.'),
    ('en-46d666d40b5c6044', 'Ui.filtrarCampos', 'en_US', 'Filter fields...'),
    ('en-475b8b4540fcb1f8', 'Ui.agregarALaGrilla', 'en_US', 'Add to the grid'),
    ('en-e3f0e0c74fce0f97', 'Ui.layoutLista', 'en_US', '/ Layout / List'),
    ('en-b8cd701f1a595f53', 'Ui.columnasDeLaLista', 'en_US', 'List columns'),
    ('en-604c6acbdf12c4e1', 'Ui.sinColumnasElegidasLaListaQueda', 'en_US', 'No columns chosen - the list stays empty until you add one from the right.'),
    ('en-6fadca7ac8399d17', 'Ui.noQuedanCamposDisponiblesYaEstan', 'en_US', 'No fields left - they are all in the list already.'),
    ('en-b7e925709b80eac1', 'Ui.restablecerAlValorPorDefecto', 'en_US', 'Reset to default'),
    ('en-bf643eb91c9cf0d9', 'Ui.anchoDeColumnaEj120pxO', 'en_US', 'Column width: e.g. 120px or 20%'),
    ('en-2ca971cb96ddace0', 'Ui.subir', 'en_US', 'Move up'),
    ('en-4f02f136e4816884', 'Ui.bajar', 'en_US', 'Move down'),
    ('en-c93f77e01cb4f238', 'Ui.layoutRelaciones', 'en_US', '/ Layout / Relations'),
    ('en-f7f99397b32b0247', 'Ui.noTieneNingunaRelacionConPanel', 'en_US', 'has no relation with a related-records panel (only foreign-key relations or many-to-many ones created from the Entity Manager count).'),
    ('en-4f2954b15cd15ea4', 'Ui.orden', 'en_US', 'Order'),
    ('en-e6bf1c4f749aedf5', 'Ui.relacion', 'en_US', 'Relation'),
    ('en-1e44808c0e06d700', 'Ui.botonNuevo', 'en_US', '"New" button'),
    ('en-539b738a771a018f', 'Ui.botonSeleccionarRegistrosRelacionados', 'en_US', '"Select related records" button'),
    ('en-42b7790fb26f136d', 'Ui.heredar', 'en_US', 'Inherit'),
    ('en-e16a8035c8581974', 'Ui.ocultar', 'en_US', 'Hide'),
    ('en-b86ecee80b47d1a2', 'Ui.noAplica', 'en_US', 'Not applicable'),
    ('en-f6461128abd01637', 'Ui.mostrarElPanel', 'en_US', 'Show the panel'),
    ('en-a50f15029d564ede', 'Ui.layoutBusqueda', 'en_US', '/ Layout / Search'),
    ('en-61369929e2e87fe1', 'Ui.layoutDetalleCompacto', 'en_US', '/ Layout / Compact detail'),
    ('en-0e98242b6aef45bb', 'Ui.layoutListaCompacta', 'en_US', '/ Layout / Compact list'),
    ('en-f375e75e0ecea20a', 'Ui.botonesEnElPanelDelPadre', 'en_US', 'Buttons in the parent panel'),
    ('en-862bb848249f74b5', 'Ui.mostrarNuevo', 'en_US', 'Show "New:'),
    ('en-20a34b16a8355e5c', 'Ui.mostrarSeleccionarRegistrosRelacionados', 'en_US', 'Show "Select related records"'),
    ('en-50078e899899f638', 'Ui.columnasDeLaTablaCompacta', 'en_US', 'Compact table columns'),
    ('en-6b2b1cdbfd88edd5', 'Ui.sinColumnasElegidasLaTablaCompacta', 'en_US', 'No columns chosen - the compact table stays empty until you add one from the right.'),
    ('en-0f8d7f086986f503', 'Ui.noQuedanCamposDisponiblesYaEstan2', 'en_US', 'No fields left - they are all in the compact table already.'),
    ('en-3a651292897ca282', 'Ui.crearEntidad', 'en_US', 'Create entity'),
    ('en-77db2b6d556b7cc7', 'Ui.nombreEnPlural', 'en_US', 'Plural name'),
    ('en-96e53f88381f5944', 'Ui.nombreLogico', 'en_US', 'Logical name'),
    ('en-4da5559019b432e0', 'Ui.tablaFisica', 'en_US', 'Physical table'),
    ('en-8f50a8e92f4684de', 'Ui.alcanceOwnAgregaAssigneduserid', 'en_US', '"own" scope (adds assignedUserId)'),
    ('en-7ce31f2998f87dee', 'Ui.alcanceTeam', 'en_US', '"team" scope'),
    ('en-ce8f28e23040de32', 'Ui.editablePorDefectoListadoMandaDirecto', 'en_US', 'Editable by default (the list goes straight to Edit)'),
    ('en-fabd93e269232adc', 'Ui.pEjProducto', 'en_US', 'e.g. Product'),
    ('en-625ffc33d5d6ca8f', 'Ui.pEjProductos', 'en_US', 'e.g. Products'),
    ('en-967dd1731dbf7937', 'Ui.pEjProducto2', 'en_US', 'e.g. product'),
    ('en-925ee6982c6c8fe1', 'Ui.esquema', 'en_US', 'Schema'),
    ('en-5b5b94bd0dbc9f31', 'Ui.opciones', 'en_US', '/ Options'),
    ('en-d82dd2f406b52757', 'Ui.alcance', 'en_US', 'Scope'),
    ('en-4b132de5260d16b8', 'Ui.comportamiento', 'en_US', 'Behavior'),
    ('en-8a7e64b8b6d03020', 'Ui.editar2', 'en_US', '/ Edit'),
    ('en-72e60a71d550a6a3', 'Ui.estaDeprecatedCambioDeTipoSu', 'en_US', 'is deprecated (type change) — its column and data are still there, but it can no longer be edited. If you need to change something, do it on the new field that replaced it.'),
    ('en-0f6bca488eb98833', 'Ui.etiqueta2', 'en_US', 'Label:'),
    ('en-4a183d63504c8755', 'Ui.nombreLogico2', 'en_US', 'Logical name:'),
    ('en-3d249c9b683e094d', 'Ui.columna', 'en_US', 'Column:'),
    ('en-00e4f563cc317323', 'Ui.textoDeAyudaOpcional', 'en_US', 'Help text (optional)'),
    ('en-e5bbb88cfa14bce4', 'Ui.columnasDeLaMatriz', 'en_US', 'Matrix columns'),
    ('en-5b93a2c3d8af1086', 'Ui.botonesDeAccion', 'en_US', 'Action buttons'),
    ('en-ffcc7f1bb02d28e9', 'Ui.siempreIncluye', 'en_US', 'Always includes'),
    ('en-2cd797e952d9867f', 'Ui.aquiVanSoloLasColumnasExtra', 'en_US', '. Only the extra columns go here.'),
    ('en-2e3c633e50efb53c', 'Ui.unaColumnaPorLineaNombreEtiqueta', 'en_US', 'One column per line: name,Label,type (texto, número or sí/no). To add one, write a new line, to delete one, remove its line (its data stops being shown). Changing the label keeps the data, changing the name is the same as deleting and adding. The type of an existing column does not change.'),
    ('en-50c9de03c819c45f', 'Ui.patronDeValidacionOpcional', 'en_US', 'Validation pattern (optional)'),
    ('en-d4dd6917feba000d', 'Ui.valorPorDefectoCalculadoOpcional', 'en_US', 'Calculated default value (optional)'),
    ('en-467005910503223f', 'Ui.esteCampoLoCalculaLa', 'en_US', 'This field is calculated by the'),
    ('en-629df3f6ee86a2d1', 'Ui.formulaDeLaEntidad', 'en_US', 'entity formula'),
    ('en-585904f9dc766dac', 'Ui.siDejasDeMarcarloLasPersonas', 'en_US', ': if you uncheck it, people will be able to edit it, but the formula will overwrite it on save.'),
    ('en-62f74c82142f02b5', 'Ui.valorPorDefecto', 'en_US', 'Default value'),
    ('en-086cb6ad08ab7751', 'Ui.datoPersonal', 'en_US', 'Personal data'),
    ('en-521ba988734b2ba8', 'Ui.requerido', 'en_US', 'Required'),
    ('en-6c3c60e5c78cfdc8', 'Ui.valorDeRespaldoOpcional', 'en_US', 'Fallback value (optional)'),
    ('en-1021e1119e935220', 'Ui.sinColor', 'en_US', 'No color'),
    ('en-32ffad1f7d9503c7', 'Ui.valoresDe', 'en_US', 'Values of'),
    ('en-55842c8b2551a1e5', 'Ui.valores', 'en_US', '/ Values'),
    ('en-b252c8c6c0d6b52c', 'Ui.elCampo', 'en_US', 'The field'),
    ('en-7262b8f5e6d7569d', 'Ui.estaDeprecadoSuCatalogoDeValores', 'en_US', 'is deprecated - its value catalog is read-only.'),
    ('en-c79ec2c2a8889adb', 'Ui.origenDeLasOpciones', 'en_US', 'Source of the options'),
    ('en-c07177aa90edeb5f', 'Ui.poblarLaListaDesde', 'en_US', 'Fill the list from'),
    ('en-e0e489dc090e65da', 'Ui.catalogoManualValoresCargadosAbajo', 'en_US', '— Manual catalog (values entered below) —'),
    ('en-11f38eea96a54cfa', 'Ui.colorPersonalizadoEnHexadecimalPEj', 'en_US', 'Custom color in hexadecimal, e.g. #1a73e8'),
    ('en-cfffaa0444be6509', 'Ui.colorPersonalizado', 'en_US', 'Custom color'),
    ('en-cdc8776b396b46cc', 'Ui.guardarLaRespuestaEn', 'en_US', 'Save the answer in'),
    ('en-a354283850720c24', 'Ui.listaComunSinBotones', 'en_US', '— Plain list (no buttons) —'),
    ('en-9d59aed7afd25df9', 'Ui.valores2', 'en_US', 'Values'),
    ('en-6595988cf59a40ac', 'Ui.sinValoresCargados', 'en_US', 'No values entered.'),
    ('en-01fcbcc4f6f725f6', 'Ui.sinValoresCargadosTodaviaElCampo', 'en_US', 'No values entered yet — the field behaves as free text until you add the first one.'),
    ('en-89508e3f51e3af50', 'Ui.agregarValor', 'en_US', 'Add value'),
    ('en-3e985d35fd5462df', 'Ui.colorOpcional', 'en_US', 'Color (optional)'),
    ('en-0233e0bead59fc38', 'Ui.pEjNoIniciada', 'en_US', 'e.g. Not started'),
    ('en-8b3d28d8a7648846', 'Ui.pEjNotStarted', 'en_US', 'e.g. not_started'),
    ('en-db3ca3740accde14', 'Ui.nuevoCampo', 'en_US', '/ New field'),
    ('en-0c180ec8901742a2', 'Ui.agregarCampo', 'en_US', 'Add field'),
    ('en-5148d8f40b325910', 'Ui.todaviaNoAceptaCamposNuevosEs', 'en_US', 'does not accept new fields yet. It is an entity defined in code ('),
    ('en-39e95b603c95e767', 'Ui.hayQueHabilitarLaPersonalizacionPrimero', 'en_US', ') — customization must be enabled first, from'),
    ('en-f3c4b0a311d707d1', 'Ui.suPaginaDeDetalle', 'en_US', 'its detail page'),
    ('en-42f09b4989fece78', 'Ui.laPersonalizacionDe', 'en_US', 'Customization of'),
    ('en-d417e58fd3c0ec08', 'Ui.estaDeshabilitadaRehabilitalaDesde', 'en_US', 'is disabled. Re-enable it from'),
    ('en-392ae4441d860fd8', 'Ui.paraPoderAgregarCamposDeNuevo', 'en_US', 'to be able to add fields again.'),
    ('en-d6c54a8ef785b2ef', 'Ui.nombreDelCampo', 'en_US', 'Field name'),
    ('en-64dd258d14d9486b', 'Ui.nombreDelCampoEnPlural', 'en_US', 'Field name in plural'),
    ('en-8b50365c164de6e9', 'Ui.columnaFisica', 'en_US', 'Physical column'),
    ('en-c57c6bb10204c654', 'Ui.tipo2', 'en_US', 'Type'),
    ('en-c5ec46ecc70c5ffe', 'Ui.unaColumnaPorLineaNombreEtiqueta2', 'en_US', 'One column per line: name,Label,type (texto, número or sí/no).'),
    ('en-8e355e6aef696c21', 'Ui.usarComoBotonesDeAccionAgrega', 'en_US', 'Use as action buttons (adds the columns code, label and selected)'),
    ('en-5b4433c59221675c', 'Ui.precision', 'en_US', 'Precision'),
    ('en-880996626c49f965', 'Ui.valorPorDefectoOpcional', 'en_US', 'Default value (optional)'),
    ('en-1012b88e4adea6fc', 'Ui.pEjDireccionDeCorreo', 'en_US', 'e.g. Email address'),
    ('en-c341cfaab49bf2ad', 'Ui.pEjDireccionesDeCorreo', 'en_US', 'e.g. Email addresses'),
    ('en-22ba5508e412f056', 'Ui.pEjTaxid', 'en_US', 'e.g. taxId'),
    ('en-f3ae07296adac301', 'Ui.pEjTaxId', 'en_US', 'e.g. tax_id'),
    ('en-c87005979b748699', 'Ui.cambiarTipoDe', 'en_US', '/ Change type of'),
    ('en-a2e56fc37e3bc0c6', 'Ui.iniciarCambioDeTipo', 'en_US', 'Start type change'),
    ('en-945885fe6c78bd61', 'Ui.yaEstaDeprecatedNoSePuede', 'en_US', 'is already deprecated — its type cannot be changed again. If you need another change, do it on the new field that replaced it.'),
    ('en-bc28da9a93449373', 'Ui.elTipoActualDe', 'en_US', 'The current type of'),
    ('en-91bf7c4e19c93249', 'Ui.todaviaNoTieneNingunaConversionSoportada', 'en_US', ') has no supported conversion yet — the matrix of allowed conversions is deliberately small, so as not to risk a'),
    ('en-40955c33283d544d', 'Ui.queFalleOTrunqueEnSilencio', 'en_US', 'that fails or truncates silently row by row.'),
    ('en-6f27842ba3638ae6', 'Ui.estoArrancaUn', 'en_US', 'This starts an'),
    ('en-22f177802aa53437', 'Ui.seCreaUnCampoNuevoSe', 'en_US', ': a new field is created, the data is copied in the background, and only when you confirm does the old field become'),
    ('en-2560f6ab97fc7701', 'Ui.suColumnaYSusDatosNunca', 'en_US', '— its column and data are never deleted. The logical name and type of'),
    ('en-9f95315aaba30f6e', 'Ui.quedanComoEstanParaSiempreEsta', 'en_US', 'stay as they are forever, this is the only door to a different type. The logical name and column of the new field are generated automatically, combining'),
    ('en-cd3407cb829d1352', 'Ui.conElTipoQueElijasPor', 'en_US', 'with the type you choose (for example, to'),
    ('en-b15e842395f05767', 'Ui.daria', 'en_US', 'would give'),
    ('en-60ac5bb09bc77cd0', 'Ui.columna2', 'en_US', '/ column'),
    ('en-670a7edf1297b669', 'Ui.loUnicoQueEligesAquiEs', 'en_US', ') — the only thing you choose here is the type.'),
    ('en-db562c1897a4ed26', 'Ui.campoActual', 'en_US', 'Current field:'),
    ('en-11a102b3da3e9873', 'Ui.columnaActual', 'en_US', 'Current column:'),
    ('en-bd5e1a31192974b9', 'Ui.tipoActual', 'en_US', 'Current type:'),
    ('en-5a73301f382e058a', 'Ui.nuevoTipo', 'en_US', 'New type'),
    ('en-35dfe2ee87c4e12d', 'Ui.nuevaRelacion', 'en_US', '/ New relation'),
    ('en-069668c0fa9962a8', 'Ui.crearRelacion', 'en_US', 'Create relation'),
    ('en-706750f2d7d51494', 'Ui.noHayOtraEntidadConLa', 'en_US', 'There is no other entity to relate with'),
    ('en-9a224912f4f0f9f6', 'Ui.todavia', 'en_US', 'yet.'),
    ('en-1b1676fffd917939', 'Ui.estaEntidad', 'en_US', 'This entity'),
    ('en-341f8512c9411b09', 'Ui.tipoDeRelacion', 'en_US', 'Relation type'),
    ('en-facc8c491642630f', 'Ui.muchosAUno', 'en_US', 'Many to one'),
    ('en-cdb16abf1023358d', 'Ui.unoAMuchos', 'en_US', 'One to many'),
    ('en-65defea8e5868ae7', 'Ui.muchosAMuchos', 'en_US', 'Many to many'),
    ('en-024272ba23b4923e', 'Ui.unoAUnoEstaEntidadTiene', 'en_US', 'One to one (this entity holds the key)'),
    ('en-afbee005c50a9f57', 'Ui.unoAUnoLaOtraEntidad', 'en_US', 'One to one (the other entity holds the key)'),
    ('en-dffaebea8eb16f2d', 'Ui.entidadRelacionada', 'en_US', 'Related entity'),
    ('en-2d054928d12d5310', 'Ui.nombreDelCampoEn', 'en_US', 'Field name in'),
    ('en-98d58ebf09b86a5b', 'Ui.apuntaA', 'en_US', ', points to'),
    ('en-92ce08e107bf63c9', 'Ui.nombreDeLaColeccionEn', 'en_US', 'Collection name in'),
    ('en-f8cca2cba34af9ec', 'Ui.agrupaLos', 'en_US', ', groups the'),
    ('en-4fe0afc876dcd39f', 'Ui.relacionados', 'en_US', 'related'),
    ('en-44e7f3ae4cae6f26', 'Ui.columnaFisicaClaveForanea', 'en_US', 'Physical column (foreign key)'),
    ('en-95046455f2a48c32', 'Ui.pEjPadre', 'en_US', 'e.g. parent'),
    ('en-5c2a3cfd266a67a3', 'Ui.pEjHijos', 'en_US', 'e.g. children'),
    ('en-6b5d5733fbb131bf', 'Ui.pEjPadreId', 'en_US', 'e.g. parent_id'),
    ('en-c00b9074d95aadaf', 'Ui.nombreDeLaTablaPuenteNueva', 'en_US', 'Name of the junction table (new)'),
    ('en-da08c0d9913c5c1b', 'Ui.completaElFormularioParaVerUn', 'en_US', 'Fill in the form to see a summary of the relation.'),
    ('en-9d9bc58be1077ebd', 'Ui.pEjAccountTag', 'en_US', 'e.g. account_tag'),
    ('en-edf1b10347b06742', 'Ui.cambioDeTipo', 'en_US', '/ Type change'),
    ('en-7740978b1320414b', 'Ui.estado2', 'en_US', 'Status:'),
    ('en-24fc9e5273f87323', 'Ui.filas', 'en_US', 'Rows:'),
    ('en-2edb246e5460f0ca', 'Ui.failedEsTerminalNoSeReintenta', 'en_US', '"Failed" is terminal — it is not retried or undone by itself. The new field stays there, unused, to recover, start a new type change from'),
    ('en-067543deb8d60fbe', 'Ui.laEntidad', 'en_US', 'the entity'),
    ('en-8f2badbd7f2ca5b8', 'Ui.elBackfillSigueEnCursoRecarga', 'en_US', 'The backfill is still running — reload this page to see progress.'),
    ('en-86831dfe192b5efe', 'Ui.backfillTerminadoElCampoViejoTodavia', 'en_US', 'Backfill finished. The old field is still active — confirm to retire it (the contraction is never automatic).'),
    ('en-019d9e5959615867', 'Ui.confirmarYRetirarCampoViejo', 'en_US', 'Confirm and retire old field'),
    ('en-e0c765ec473221f3', 'Ui.volverA', 'en_US', '← Back to'),
    ('en-79773117be757c36', 'Ui.monedaBase', 'en_US', 'Base currency'),
    ('en-245fe686b92e9849', 'Ui.monedaBaseDelSistema', 'en_US', 'System base currency'),
    ('en-f4ae404f1a6d5ab4', 'Ui.sinConfigurar', 'en_US', '— Not configured —'),
    ('en-0ab9e6d2e4bb16a6', 'Ui.todaviaNoHayNingunaMonedaCargada', 'en_US', 'There is no currency loaded yet — add the first one from'),
    ('en-791ea0da1aa5c79b', 'Ui.monedas', 'en_US', 'Currencies'),
    ('en-fdfc45a8ef5add27', 'Ui.yVuelveAquiParaElegirlaComo', 'en_US', 'and come back here to choose it as the base.'),
    ('en-1fb33682b6cca696', 'Ui.fechaYHora', 'en_US', 'Date and time'),
    ('en-61582822c21a574d', 'Ui.ajustesTabGeneral', 'en_US', 'General'),
    ('en-44e7462d4332a48f', 'Ui.ajustesTabSistema', 'en_US', 'System'),
    ('en-88df5a0cf41a0ead', 'Ui.formatoDeFecha', 'en_US', 'Date format'),
    ('en-3848029983b42aca', 'Ui.formatoDeHora', 'en_US', 'Time format'),
    ('en-82205e5c855c06b7', 'Ui.zonaHorariaDelSistema', 'en_US', 'System time zone'),
    ('en-a25542a14fe73c93', 'Ui.zonaDelServidor', 'en_US', 'Server time zone'),
    ('en-5ea268fd12f26a9f', 'Ui.proximamente', 'en_US', 'Coming soon'),
    ('en-8549602fb9ce481a', 'Ui.otrosValoresGlobalesIdiomaCantidadDe', 'en_US', 'Other global values — language, number of decimals, currency format, thousands/decimal separator — will be added here as they are implemented.'),
    ('en-fa3c35e7bfb2b152', 'Ui.1Instruccion', 'en_US', '1. Instruction'),
    ('en-1f5c8f164f922e4d', 'Ui.generarPlanConIa', 'en_US', 'Generate plan with AI'),
    ('en-e35ba10cfd553183', 'Ui.ia', 'en_US', 'AI:'),
    ('en-48146b328765f38f', 'Ui.2PlanRevisaloYModificalo', 'en_US', '2. Plan: review and edit it'),
    ('en-9ce0783259f93236', 'Ui.validar', 'en_US', 'Validate'),
    ('en-c703ee8a9cf49237', 'Ui.vistaDelPlan', 'en_US', 'Plan view'),
    ('en-45aac1e764a13a99', 'Ui.aceptarYEjecutar', 'en_US', 'Accept and run'),
    ('en-61a1a6525412a7bf', 'Ui.reanudarConElPlanEditado', 'en_US', 'Resume with the edited plan'),
    ('en-f1c42d9d41937a38', 'Ui.reintentarSinCambios', 'en_US', 'Retry unchanged'),
    ('en-43a66b24a38d8387', 'Ui.nuevoPlan', 'en_US', 'New plan'),
    ('en-1925e7475cf7e275', 'Ui.aceptarYEjecutarSeHabilitaCuando', 'en_US', '"Accept and run" is enabled when the plan passes validation. Every change you make to the text validates it again.'),
    ('en-106de96b314005ec', 'Ui.3Ejecucion', 'en_US', '3. Execution'),
    ('en-cbf72f92eacbfd38', 'Ui.operacion', 'en_US', 'Operation'),
    ('en-090d118b837b4956', 'Ui.losCambiosDeEsquemaNoSe', 'en_US', 'Schema changes cannot be undone: if an operation fails, the previous ones stay applied. Fix the plan (without touching the operations already done) and resume.'),
    ('en-6aa00d4b1f109b0d', 'Ui.planesEjecutados', 'en_US', 'Executed plans'),
    ('en-ae9680dc4aa94472', 'Ui.aunNoSeHaEjecutadoNingun', 'en_US', 'No plan has been executed yet.'),
    ('en-7631661f1990fd49', 'Ui.verJson', 'en_US', 'View JSON'),
    ('en-4963e57d73c06da4', 'Ui.copiarJson', 'en_US', 'Copy JSON'),
    ('en-213dbe6950f58f56', 'Ui.ejSistemaDeInventarioConProductos', 'en_US', 'E.g.: inventory system with products, suppliers and stock movements'),
    ('en-4efc4b82b0b7bea6', 'Ui.planEnJson', 'en_US', 'Plan in JSON'),
    ('en-a832ffc5f9744c0e', 'Ui.sinRegistros', 'en_US', 'No records.'),
    ('en-cc9b9fc72e449dfb', 'Ui.mostrando', 'en_US', 'Showing'),
    ('en-9be3b1458aaec7fc', 'Ui.de', 'en_US', 'of'),
    ('en-8c677f2e1b226b35', 'Ui.grupo2', 'en_US', 'Group'),
    ('en-73269f4833184f02', 'Ui.serie', 'en_US', 'Series'),
    ('en-bab04893949e7527', 'Ui.otros2', 'en_US', 'Others'),
    ('en-7ed5aa928bbb2705', 'Ui.sinValor', 'en_US', '(no value)'),
    ('en-a04b51af608fdfbd', 'Ui.sinDatos', 'en_US', 'No data.'),
    ('en-752d2734863337d4', 'Ui.cargando', 'en_US', 'Loading…'),
    ('en-a6bd9ec50410f67c', 'Ui.bienvenido', 'en_US', 'Welcome'),
    ('en-47dc849347a461b7', 'Ui.periodo', 'en_US', 'Period'),
    ('en-ede833bebe722d08', 'Ui.aplicar', 'en_US', 'Apply'),
    ('en-b9d667c393fc0da2', 'Ui.esteTableroTodaviaNoTienePaneles', 'en_US', 'This dashboard has no panels yet'),
    ('en-c24e41ce5aff8bf5', 'Ui.cuentas', 'en_US', 'Accounts'),
    ('en-55ce4ac990681698', 'Ui.verListado', 'en_US', 'View list'),
    ('en-697d05d77bffcf2f', 'Ui.contactos', 'en_US', 'Contacts'),
    ('en-32368fe04f12e852', 'Ui.tareas', 'en_US', 'Tasks'),
    ('en-be9ea8607b631317', 'Ui.historial', 'en_US', 'History'),
    ('en-c6b4f95fb3627483', 'Ui.comentar', 'en_US', 'Comment'),
    ('en-d06a361dca95b5b9', 'Ui.sinActividadTodavia', 'en_US', 'No activity yet.'),
    ('en-98fc36b73ba2c957', 'Ui.escribeUnComentario', 'en_US', 'Write a comment...'),
    ('en-14fca17a08e720bc', 'Ui.porLaRegla', 'en_US', 'by the rule «'),
    ('en-ea14992489b3d001', 'Ui.creo', 'en_US', 'created'),
    ('en-a8eb1650c407db91', 'Ui.actualizo', 'en_US', 'updated'),
    ('en-816b66f1d74f9b7f', 'Ui.elimino', 'en_US', 'deleted'),
    ('en-e343762132cc3b35', 'Ui.eliminar', 'en_US', 'Delete'),
    ('en-6a87d16648569057', 'Ui.verMas', 'en_US', 'See more'),
    ('en-5da42339af89ac91', 'Ui.redirigiendo', 'en_US', 'Redirecting…'),
    ('en-d723370a7f6fd683', 'Ui.registroCreado', 'en_US', 'Record created'),
    ('en-3094574de26e28e2', 'Ui.obligatorio2', 'en_US', '(required)'),
    ('en-4b230556d2ff3462', 'Ui.buscar', 'en_US', 'Search'),
    ('en-460a59efb15e2c3f', 'Ui.seleccionar', 'en_US', 'Select'),
    ('en-c4d78697de11b91b', 'Ui.sinSeleccionar', 'en_US', 'Not selected'),
    ('en-10b57df2a425ed31', 'Ui.escribeParaBuscar', 'en_US', 'Type to search...'),
    ('en-eda9adbc6e0112ad', 'Ui.crearNuevo', 'en_US', 'Create new'),
    ('en-ed4c0f3440ff851f', 'Ui.agregarFila', 'en_US', 'Add row'),
    ('en-51c03fdffda955d8', 'Ui.quitarFila', 'en_US', 'Remove row'),
    ('en-7268210426ae90d9', 'Ui.imprimir', 'en_US', 'Print'),
    ('en-610881c448b5edbf', 'Ui.bloqueadoPorElEstadoActualDe', 'en_US', 'Locked by the current state of this record'),
    ('en-31178ae448845c18', 'Ui.bloqueado', 'en_US', 'Locked'),
    ('en-45bcb57d6d8c90ba', 'Ui.seleccionarRegistrosRelacionados', 'en_US', 'Select related records'),
    ('en-fed186f82db2db63', 'Ui.estaRelacionEstaBloqueada', 'en_US', 'This relation is locked'),
    ('en-845d1d4390570f74', 'Ui.mientras', 'en_US', 'while'),
    ('en-cc02d65dd643972d', 'Ui.sinRegistrosRelacionadosTodavia', 'en_US', 'No related records yet.'),
    ('en-e66a2a99d77d27fe', 'Ui.editarRegistroDe', 'en_US', 'Edit record of'),
    ('en-b640d2080655c427', 'Ui.soloDisponibles', 'en_US', 'Only available'),
    ('en-6853f85cc9756c77', 'Ui.usuario', 'en_US', 'User'),
    ('en-8c6626d0d0156445', 'Ui.contrasena', 'en_US', 'Password'),
    ('en-656f414d68e4d4b8', 'Ui.losDeTipoServicioSeAutentican', 'en_US', '"Service" users authenticate with an API token, not a password.'),
    ('en-c60aa74d70a3e2cf', 'Ui.administrador', 'en_US', 'Administrator'),
    ('en-5c3352ff5770afbf', 'Ui.accedeATodosLosDatosY', 'en_US', 'Accesses all data and all administration screens without needing roles. Only applies to "Regular" users.'),
    ('en-113cf3c835024d1e', 'Ui.equipos', 'en_US', 'Teams'),
    ('en-555910dd852cd3d9', 'Ui.registroAnterior', 'en_US', 'Previous record'),
    ('en-827da8b65c0358dd', 'Ui.registroSiguiente', 'en_US', 'Next record'),
    ('en-7c1db4eb7dd63246', 'Ui.esteRegistroEstaBloqueadoNoSe', 'en_US', 'This record is locked: it cannot be modified or deleted until it is unlocked.'),
    ('en-1b94f9fb71d85a92', 'Ui.usuarioAsignado', 'en_US', 'Assigned user:'),
    ('en-5977069db0d77f30', 'Ui.creado', 'en_US', 'Created:'),
    ('en-afef6ed061e4fc1c', 'Ui.modificado', 'en_US', 'Modified:'),
    ('en-b9b8d861b5124c37', 'Ui.equipos2', 'en_US', 'Teams:'),
    ('en-c7f398387a7bf13b', 'Ui.sinEquipos', 'en_US', 'No teams'),
    ('en-bcbc8dc02042dcc2', 'Ui.cambiarUsuarioAsignado', 'en_US', 'Change assigned user'),
    ('en-052aed513b37e63c', 'Ui.cambiarEquipos', 'en_US', 'Change teams'),
    ('en-154572bc736b55f1', 'Ui.sinAsignar', 'en_US', 'Unassigned'),
    ('en-2a56e062d489464d', 'Ui.respuesta', 'en_US', 'Answer:'),
    ('en-3a6d580863c59bb6', 'Ui.eligeUnaAccion', 'en_US', 'Choose an action:'),
    ('en-96d5dec47a91a65e', 'Ui.acciones2', 'en_US', 'Actions:'),
    ('en-3403877b101fca4d', 'Ui.sinResponder', 'en_US', 'Unanswered'),
    ('en-5eebb60baf8d1884', 'Ui.si', 'en_US', 'Yes'),
    ('en-2f649d1519a9268d', 'Ui.nuevo', 'en_US', 'New'),
    ('en-64e989da675c1f7d', 'Ui.exportarSeleccionados', 'en_US', 'Export selected'),
    ('en-998df3de9eef7b2b', 'Ui.ejecutarFormula', 'en_US', 'Run formula'),
    ('en-1d626462e35c569a', 'Ui.bloquearSeleccionados', 'en_US', 'Lock selected'),
    ('en-e996620ed155ec43', 'Ui.desbloquearSeleccionados', 'en_US', 'Unlock selected'),
    ('en-068e9d22b1a1f15d', 'Ui.eliminarSeleccionados', 'en_US', 'Delete selected'),
    ('en-3f32fc3c84de4aa9', 'Ui.limpiar', 'en_US', 'Clear'),
    ('en-7b9672405a24f8a8', 'Ui.noHayRegistrosParaMostrar', 'en_US', 'There are no records to show'),
    ('en-9f77e0d34ebcb536', 'Ui.ningunoCoincideCon', 'en_US', 'None matches “'),
    ('en-5b10fbcca90e5bdf', 'Ui.oNingunoAlcanzaATuRol', 'en_US', 'Or none is within your role’s reach.'),
    ('en-f23754ab927a1498', 'Ui.buscar2', 'en_US', 'Search…'),
    ('en-25315295e9ffd61c', 'Ui.seleccionarTodos', 'en_US', 'Select all'),
    ('en-6abcf40658ee54a8', 'Ui.seleccionarRegistro', 'en_US', 'Select record'),
    ('en-7a24dc5b62cafae8', 'Ui.registroBloqueado', 'en_US', 'Locked record'),
    ('en-936de3178d04ce44', 'Ui.anterior', 'en_US', 'Previous'),
    ('en-e919aecc7b0167c6', 'Ui.siguiente', 'en_US', 'Next'),
    ('en-bcf157a215820721', 'Ui.crear', 'en_US', 'Create'),
    ('en-330c74d07be827af', 'Ui.iniciarSesion', 'en_US', 'Log in'),
    ('en-76b0bbf2d415921d', 'Ui.emailOContrasenaIncorrectos', 'en_US', 'Incorrect email or password.');

-- Filtro del panel de ayuda.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-4dc876700a265d3d', 'Ui.filtrarLosPasos', 'en_US', 'Filter the steps'),
    ('en-3a6a859299b060ba', 'Ui.limpiarFiltro', 'en_US', 'Clear filter');

-- Textos en inglés de la creación y edición de botones de acción.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-b30be5254cfc6885', 'Ui.botonesIntro', 'en_US', 'Action buttons appear above the record detail so someone can answer with one click (approve, reject…). After creating the field, an automation rule decides which buttons are shown. You do not need to write anything else here.'),
    ('en-f4b290c3037b9bdc', 'Ui.datosExtraDeCadaBoton', 'en_US', 'Extra data for each button (optional)'),
    ('en-ef359f6446fcf76f', 'Ui.datosExtraAyuda1', 'en_US', 'Only if each button must store its own data. Write one line per item: name,Label,type (text, number or boolean). For example'),
    ('en-8c39774e28173350', 'Ui.datosExtraAyuda2', 'en_US', 'to color the button, or'),
    ('en-3364205f45351939', 'Ui.datosExtraAyuda3', 'en_US', 'to store an amount. The buttons themselves are not written here.'),
    ('en-fa6ccf621f4e9bdc', 'Ui.botonesSiempreIncluye', 'en_US', 'It always includes code, label and selected, only the extra data goes here. The buttons are offered by an automation rule.'),
    ('en-820c610ff37f9292', 'Ui.datosExtraEditarAyuda', 'en_US', 'One line per item: name,Label,type (text, number or boolean). To add one, write a new line, to delete one, remove its line (its data stops being shown). Changing the label keeps the data, changing the name is the same as deleting and adding. The type of an existing column does not change.'),
    ('en-e5bbb88cfa14bce4', 'Ui.columnasDeLaMatriz', 'en_US', 'Matrix columns');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-6f817f64f852db18', 'Ui.inteligenciaArtificial', 'en_US', 'Artificial intelligence'),
    ('en-62ebc02e97f7ede9', 'Ui.proveedorDeIa', 'en_US', 'Provider'),
    ('en-e623d0289565aa36', 'Ui.modeloDeIa', 'en_US', 'Model'),
    ('en-e3cbfc3ff3b0127e', 'Ui.claveDeApi', 'en_US', 'Key (API key)'),
    ('en-cb55562559ba96ad', 'Ui.claveGuardada', 'en_US', 'Key saved - type another one to replace it'),
    ('en-e618501a80b7a0f4', 'Ui.pegaLaClave', 'en_US', 'Paste the key here'),
    ('en-e10125869fcd5439', 'Ui.borrarLaClaveGuardada', 'en_US', 'Delete the saved key'),
    ('en-4e095101f5f9977b', 'Ui.iaAyuda', 'en_US', 'Used by Setup IA. The key is stored encrypted and is never shown again. Until you save a key here, the one configured on the server is used.');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-91cc10818359109b', 'Ui.archivoSubiendo', 'en_US', 'Uploading...'),
    ('en-bb387d09a13084ff', 'Ui.archivoQuitar', 'en_US', 'Remove file'),
    ('en-ff14fc86c38e1c36', 'Ui.almacenamientoDeArchivos', 'en_US', 'File storage'),
    ('en-973a207a34843e9a', 'Ui.destinoDeArchivos', 'en_US', 'Where files are kept'),
    ('en-8f2954b402bd069b', 'Ui.carpetaDelServidor', 'en_US', 'Server folder'),
    ('en-2fd718f305670dd3', 'Ui.amazonS3', 'en_US', 'Amazon S3 or compatible'),
    ('en-e5f5f68145527d13', 'Ui.tamanoMaximoMb', 'en_US', 'Maximum size (MB)'),
    ('en-bf6c286f23428691', 'Ui.tiposPermitidos', 'en_US', 'Allowed file types'),
    ('en-59439ef49871551a', 'Ui.tiposPermitidosAyuda', 'en_US', 'Extensions separated by commas. Empty uses a safe default list.'),
    ('en-4b8974c5a3baa4f4', 'Ui.bucket', 'en_US', 'Bucket'),
    ('en-c996f9802cb0a855', 'Ui.regionS3', 'en_US', 'Region'),
    ('en-052fb86c765e62e3', 'Ui.endpointOpcional', 'en_US', 'Endpoint (only if not Amazon)'),
    ('en-1327d7c74d6f2cd8', 'Ui.carpetaPrefijo', 'en_US', 'Folder inside the bucket'),
    ('en-24aa077aa92c7514', 'Ui.claveDeAcceso', 'en_US', 'Access key'),
    ('en-4cddfc43f1fe98f9', 'Ui.claveSecreta', 'en_US', 'Secret key'),
    ('en-2e26189255a68a0b', 'Ui.almacenamientoAyuda', 'en_US', 'Applies to File fields. With Server folder the files stay outside the public folder. The secret key is stored encrypted and is never shown again.');

-- Logo y favicon (en_US)
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-679f60a3fe29f7b4', 'Ui.logoYFavicon', 'en_US', 'Logo and favicon'),
    ('en-a31bdd5647ba90d8', 'Ui.logoFondoClaro', 'en_US', 'Logo (light background)'),
    ('en-18debafef6f9e456', 'Ui.logoFondoClaroAyuda', 'en_US', 'Used in the side menu and on the sign-in screen with the light theme.'),
    ('en-54f69ee08fd8effc', 'Ui.logoFondoOscuro', 'en_US', 'Logo (dark background)'),
    ('en-66f3ce0b80d0981e', 'Ui.logoFondoOscuroAyuda', 'en_US', 'Used in the side menu and on the sign-in screen with the dark theme.'),
    ('en-971e1be524e060ea', 'Ui.favicon', 'en_US', 'Favicon'),
    ('en-e93b127c87cc98f9', 'Ui.faviconAyuda', 'en_US', 'The icon on the browser tab. Square works best.'),
    ('en-adda336abdde7ed2', 'Ui.volverAlPredeterminado', 'en_US', 'Go back to the default'),
    ('en-9305464b3a28d2d9', 'Ui.imagenesAyuda', 'en_US', 'PNG, JPG, GIF, WEBP, SVG (the favicon also accepts ICO). Maximum 1 MB.');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-dc587b5224b202f4', 'Ui.programacion', 'en_US', 'Schedule'),
    ('en-d96c6e9ece1c0211', 'Ui.cadaQuinceMinutos', 'en_US', 'Every 15 minutes'),
    ('en-22eafb023c2e0695', 'Ui.cadaHora', 'en_US', 'Every hour'),
    ('en-51ea0def117547f6', 'Ui.todosLosDiasA', 'en_US', 'Every day at 08:00'),
    ('en-96499abe704722c2', 'Ui.deLunesAViernesA', 'en_US', 'Monday to Friday at 08:00'),
    ('en-c96f1f7660076097', 'Ui.cadaLunesA', 'en_US', 'Every Monday at 08:00'),
    ('en-b6ffca0d8579d8e2', 'Ui.elPrimeroDeCadaMes', 'en_US', 'The first of every month at 08:00'),
    ('en-4cb5e8e9f8897449', 'Ui.personalizada', 'en_US', 'Custom'),
    ('en-5582e29ab6c5e9de', 'Ui.expresionCron', 'en_US', 'Expression (minute hour day month weekday)'),
    ('en-f4193c846b70fd40', 'Ui.cuantasVecesPorRegistro', 'en_US', 'How many times it acts on each record'),
    ('en-1c30cc73a70fb8b6', 'Ui.unaSolaVez', 'en_US', 'Only once'),
    ('en-8566410a96a785df', 'Ui.comoMaximoUnaVezAlDia', 'en_US', 'At most once a day'),
    ('en-c367477a7c902a7e', 'Ui.cadaVezQueLlegaLaHora', 'en_US', 'Every time the schedule fires'),
    ('en-5ab24486664f2e28', 'Ui.programadaAyuda', 'en_US', 'It runs on its own, without anyone saving anything, over all the records of the entity that meet the conditions. For time conditions use a formula, for example now() > dueDate.'),
    ('en-3028b971501a7791', 'Ui.proximaEjecucion', 'en_US', 'Next run'),
    ('en-71fb5e192159a002', 'Ui.ultimaEjecucion', 'en_US', 'Last run'),
    ('en-c293fdef3d5d199c', 'Ui.cronDetenido', 'en_US', 'The scheduler has not run in the last 5 minutes, so scheduled rules are not running. Check that the server cron calls "php bin/console xplaya:automation:run-scheduled" every minute.'),
    ('en-b83b8a9249178c3e', 'Ui.proxima', 'en_US', 'Next'),
    ('en-f4d81b8e04ee7cdf', 'Ui.ejecutarAhora', 'en_US', 'Run now'),
    ('en-26e11f6b74e4519b', 'Ui.ejecutarAhoraConfirmar', 'en_US', 'It will run now over all the records that meet the conditions. Continue?');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-22032300ca65b213', 'Ui.zonaHorariaDeLaRegla', 'en_US', 'Times are read in the system time zone:');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-d59d2973dd1cae03', 'Ui.estadoDelRegistro', 'en_US', 'Record state'),
    ('en-9a0d55de874d8870', 'Ui.registroRecienCreado', 'en_US', 'Just created (not saved yet)'),
    ('en-9869fe8afcf024b9', 'Ui.registroYaGuardado', 'en_US', 'Already saved'),
    ('en-e16a8035c8581974', 'Ui.ocultar', 'en_US', 'Hide');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('es-0acd3bfff745f93e', 'RecordActivity', 'es_ES', 'Actividad'),
    ('en-b65c2b2f8a4d30a0', 'RecordActivity', 'en_US', 'Activity'),
    ('es-f015e92e54759878', 'RecordActivity.plural', 'es_ES', 'Actividad'),
    ('en-93c86da258a593fa', 'RecordActivity.plural', 'en_US', 'Activity'),
    ('es-511dbd15c82b9d17', 'RecordActivity.parentType', 'es_ES', 'Entidad'),
    ('en-eb347580b8b57a2b', 'RecordActivity.parentType', 'en_US', 'Entity'),
    ('es-162d6bd221d03934', 'RecordActivity.parentId', 'es_ES', 'Registro'),
    ('en-8cb95ffa195234b3', 'RecordActivity.parentId', 'en_US', 'Record'),
    ('es-4bd699285bff8923', 'RecordActivity.kind', 'es_ES', 'Movimiento'),
    ('en-781eb6935390c4a1', 'RecordActivity.kind', 'en_US', 'Action'),
    ('es-3c72eede14069400', 'RecordActivity.actorUserId', 'es_ES', 'Persona'),
    ('en-d352d4c584635b38', 'RecordActivity.actorUserId', 'en_US', 'Person'),
    ('es-685f9b39f54d0f75', 'RecordActivity.body', 'es_ES', 'Detalle'),
    ('en-528a271fbb7f04f9', 'RecordActivity.body', 'en_US', 'Detail'),
    ('es-f47571750c97b813', 'RecordActivity.createdAt', 'es_ES', 'Fecha'),
    ('en-93db793506c65cad', 'RecordActivity.createdAt', 'en_US', 'Date');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-ac98e493a7c61f75', 'Ui.registroEliminado', 'en_US', 'Deleted'),
    ('en-b1e222246c79afa2', 'Ui.registroNoDisponible', 'en_US', 'Not available');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-a4118eeeb0bda8c3', 'Ui.actividad', 'en_US', 'Activity'),
    ('en-4b653f1da63a4fcf', 'Ui.actividadDeLosRegistros', 'en_US', 'Record activity'),
    ('en-ca3921073b0e784a', 'Ui.comentario', 'en_US', 'Comment'),
    ('en-a265b738b6dc824c', 'Ui.comentarioDeRegla', 'en_US', 'Comment from a rule'),
    ('en-03da5cc482bdae10', 'Ui.filtrar', 'en_US', 'Filter'),
    ('en-e50be46276f2d6a2', 'Ui.movimiento', 'en_US', 'Action'),
    ('en-f5b4704f27e09661', 'Ui.persona', 'en_US', 'Person'),
    ('en-a2ba0f974b9ade16', 'Admin.activity', 'en_US', 'Activity');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-cca17d4418b637f6', 'Ui.requisitosDelSistema', 'en_US', 'System requirements'),
    ('en-ef339a33299921f8', 'Ui.revisarDeNuevo', 'en_US', 'Check again'),
    ('en-8e08664e97951497', 'Ui.reqGrupoPhp', 'en_US', 'PHP'),
    ('en-cb008a2041f2817a', 'Ui.reqGrupoExtensiones', 'en_US', 'PHP extensions'),
    ('en-0f64e6f1375242aa', 'Ui.reqGrupoLimites', 'en_US', 'Limits'),
    ('en-1c05f0f3fcc92d22', 'Ui.reqGrupoCarpetas', 'en_US', 'Folders'),
    ('en-e0c92a1f3911b4ab', 'Ui.reqGrupoEntorno', 'en_US', 'Environment'),
    ('en-a3e55bd1adff85fe', 'Ui.reqPalabraInstalada', 'en_US', 'Installed'),
    ('en-cc0528b455ef062a', 'Ui.reqPalabraFalta', 'en_US', 'Missing'),
    ('en-d062e31483325189', 'Ui.reqPalabraSinLimite', 'en_US', 'Unlimited'),
    ('en-23e6ff98bdcdd139', 'Ui.reqPalabraPermitido', 'en_US', 'Allowed'),
    ('en-1e58486f5d1a22b6', 'Ui.reqPalabraDesactivado', 'en_US', 'Disabled by the server'),
    ('en-8360a1cc282ceb9e', 'Ui.reqPalabraEscribible', 'en_US', 'Writable'),
    ('en-229bb82f9320a3dd', 'Ui.reqPalabraNoEscribible', 'en_US', 'Not writable'),
    ('en-60621f8fe57ac579', 'Ui.reqPalabraProdDebug', 'en_US', 'prod + debug'),
    ('en-55e20810e8a70317', 'Ui.reqPalabraDevDebug', 'en_US', 'dev + debug'),
    ('en-5d9840006c0680a4', 'Ui.reqHayErrores', 'en_US', 'Some requirements are missing'),
    ('en-19367c3e215bab5e', 'Ui.reqHayAvisos', 'en_US', 'It works, but something should be adjusted'),
    ('en-be4b337ef37d9a20', 'Ui.reqTodoCorrecto', 'en_US', 'The server meets everything'),
    ('en-8a2ac857e644b660', 'Ui.reqCorrectos', 'en_US', 'passed'),
    ('en-3ed6ecdbd4933e30', 'Ui.reqAvisos', 'en_US', 'warnings'),
    ('en-85c6c3f6aa58b593', 'Ui.reqErrores', 'en_US', 'errors'),
    ('en-dd5c39988df3bad3', 'Ui.reqRequisito', 'en_US', 'Requirement'),
    ('en-30c54c8102239023', 'Ui.reqActual', 'en_US', 'Current'),
    ('en-a3690557b945b4a3', 'Ui.reqEsperado', 'en_US', 'Expected'),
    ('en-3e75b133f612f59a', 'Ui.reqEstado', 'en_US', 'Status'),
    ('en-6884dd2bb1c117ac', 'Ui.reqCorrecto', 'en_US', 'OK'),
    ('en-7ab34f3ddeeaae49', 'Ui.reqAviso', 'en_US', 'Warning'),
    ('en-70e9621f1a28080b', 'Ui.reqError', 'en_US', 'Missing'),
    ('en-1d2cb5d42e360686', 'Ui.reqAyudaGeneral', 'en_US', 'This reads the PHP configuration of the server and does not change it. PHP limits are changed by your hosting provider or in the php.ini file.'),
    ('en-5a3d523aafba72fc', 'Ui.reqTitulo_phpVersion', 'en_US', 'PHP version'),
    ('en-e906659cd70c7c06', 'Ui.reqTitulo_maxExecutionTime', 'en_US', 'Maximum execution time'),
    ('en-928bdc206bc2f47c', 'Ui.reqTitulo_setTimeLimit', 'en_US', 'Extend the time per request'),
    ('en-e41194d5d2273445', 'Ui.reqTitulo_memoryLimit', 'en_US', 'Memory per request'),
    ('en-cc0fb56dee602ba9', 'Ui.reqTitulo_upload_max_filesize', 'en_US', 'Maximum size of an uploaded file'),
    ('en-3e2242028e213021', 'Ui.reqTitulo_post_max_size', 'en_US', 'Maximum size of a submission'),
    ('en-6716ffeb50132384', 'Ui.reqTitulo_mode', 'en_US', 'Run mode'),
    ('en-54742e08a4eaf176', 'Ui.reqAyuda_phpVersion', 'en_US', 'xPlaya needs PHP 8.2 or higher. Ask your hosting provider to change the version.'),
    ('en-4442d985f6046dbd', 'Ui.reqAyuda_ext_pdo_mysql', 'en_US', 'Connection to the MariaDB or MySQL database.'),
    ('en-69f529471046f010', 'Ui.reqAyuda_ext_mbstring', 'en_US', 'Handling of text with accents and special letters.'),
    ('en-92630cadf93dcad4', 'Ui.reqAyuda_ext_dom', 'en_US', 'Printing records to PDF.'),
    ('en-7b8dedc3f11ec28b', 'Ui.reqAyuda_ext_xml', 'en_US', 'Reading XML and the print templates.'),
    ('en-b67007ffc1bfdce5', 'Ui.reqAyuda_ext_ctype', 'en_US', 'Text validation used by Symfony.'),
    ('en-74887fd221f73878', 'Ui.reqAyuda_ext_json', 'en_US', 'Data exchange with the browser and the API.'),
    ('en-4407441ebfd7ab24', 'Ui.reqAyuda_ext_openssl', 'en_US', 'Encryption of the stored keys (AI and file storage).'),
    ('en-537f955c6b0d0f71', 'Ui.reqAyuda_ext_curl', 'en_US', 'Calls to the Setup IA AI service and to external services.'),
    ('en-2341c382cffc67a5', 'Ui.reqAyuda_ext_gd', 'en_US', 'Images inside the PDF print templates.'),
    ('en-8333d350c3080ce5', 'Ui.reqAyuda_ext_intl', 'en_US', 'Regional formats for numbers and dates.'),
    ('en-163b620c1175375b', 'Ui.reqAyuda_ext_zip', 'en_US', 'Installing and updating dependencies with Composer.'),
    ('en-3ad0c5fd6f862552', 'Ui.reqAyuda_ext_bcmath', 'en_US', 'Exact decimal calculations.'),
    ('en-2b1be23e31c83cdb', 'Ui.reqAyuda_ext_opcache', 'en_US', 'Speeds up every page: without it each visit reads the code again.'),
    ('en-6a2551858c2a1b31', 'Ui.reqAyuda_maxExecutionTime', 'en_US', 'Setup IA can take one or two minutes to answer. With a lower limit the server cuts the request and the screen fails. Raise it (max_execution_time) in the PHP configuration or ask your provider.'),
    ('en-b49d9f9043119cf5', 'Ui.reqAyuda_setTimeLimit', 'en_US', 'xPlaya asks for more time by itself for long tasks (such as Setup IA). If the server disables set_time_limit it cannot, and the general limit above applies.'),
    ('en-e3bfe7e28fd49eff', 'Ui.reqAyuda_memoryLimit', 'en_US', 'Generating PDFs, exporting large lists and running Setup IA plans use memory. With less than 256M they can fail on large records or documents (memory_limit).'),
    ('en-7611a280ff5055b7', 'Ui.reqAyuda_upload_max_filesize', 'en_US', 'File fields: a file larger than this limit is rejected before it reaches xPlaya.'),
    ('en-76256199ab42c172', 'Ui.reqAyuda_post_max_size', 'en_US', 'A form larger than this limit arrives empty. It must be equal to or greater than the maximum size of a file.'),
    ('en-3b030748faa28ef3', 'Ui.reqAyuda_folder_var_cache', 'en_US', 'Compiled templates and catalog, and temporary print files. The web server user must be able to write here.'),
    ('en-0d6337c77f60afef', 'Ui.reqAyuda_folder_var_log', 'en_US', 'System error log. The web server user must be able to write here.'),
    ('en-a6274b851d1449d4', 'Ui.reqAyuda_folder_var_files', 'en_US', 'Uploaded files when storage is set to Server folder. It is created automatically if its parent folder is writable.'),
    ('en-74b460f7b1aca2ba', 'Ui.reqAyuda_mode', 'en_US', 'On a real site use APP_ENV=prod and APP_DEBUG=0: debug mode shows internal details and slows the system down.');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-1ebb65849f70d491', 'Ui.pantallaCompleta', 'en_US', 'Full screen'),
    ('en-c1bada26731d5d72', 'Ui.salirDePantallaCompleta', 'en_US', 'Exit full screen'),
    ('en-82d2e80394759a95', 'Ui.volverAlListado', 'en_US', 'Back to list');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-431662172fa17772', 'Ui.hechoATuMedida', 'en_US', 'Made to measure, with');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-9fdf9832c7578921', 'Admin.connectors', 'en_US', 'Connectors'),
    ('en-caa670bf8df27f7c', 'Ui.conectores', 'en_US', 'Connectors'),
    ('en-9d29404b0de34c7a', 'Ui.nuevoConector', 'en_US', 'New connector'),
    ('en-246a821b72ef55c3', 'Ui.conector', 'en_US', 'Connector'),
    ('en-3b4d4f920382286b', 'Ui.direccion', 'en_US', 'Address'),
    ('en-4144ed587fbb1cc4', 'Ui.red', 'en_US', 'Network'),
    ('en-ac200f48cb81b2bc', 'Ui.redPrivada', 'en_US', 'Private'),
    ('en-935ddd4671292d8a', 'Ui.redPublica', 'en_US', 'Public'),
    ('en-c4f68d14850cd2e2', 'Ui.autenticacion', 'en_US', 'Authentication'),
    ('en-3de17bbe46325920', 'Ui.operaciones', 'en_US', 'Operations'),
    ('en-c9fe55b09e82c78c', 'Ui.estado', 'en_US', 'Status'),
    ('en-ce0572a94f1b94c9', 'Ui.authBearer', 'en_US', 'Token (Bearer)'),
    ('en-8c2d6c5ef51906bd', 'Ui.authApiKey', 'en_US', 'Key in header'),
    ('en-dff63f4b4ade8ead', 'Ui.authBasic', 'en_US', 'User and password'),
    ('en-f639df96c949148b', 'Ui.authNinguna', 'en_US', 'None'),
    ('en-c62dfc37512a74b1', 'Ui.activo', 'en_US', 'Active'),
    ('en-da6e7827fd334fc3', 'Ui.desactivado', 'en_US', 'Disabled'),
    ('en-9972afcc01ab2b8b', 'Ui.borrarElConector', 'en_US', 'Delete the connector and all its operations?'),
    ('en-e12b285248c3cf3a', 'Ui.todaviaNoHayConectores', 'en_US', 'There are no connectors yet'),
    ('en-87ec1354c5254459', 'Ui.conectorAyuda', 'en_US', 'A connector is an external system xPlaya can talk to. You declare it once, with its address, its credential and the allowed operations.'),
    ('en-0cb5bb41c862b706', 'Ui.editarConector', 'en_US', 'Edit connector'),
    ('en-f49a8764ab7d94b8', 'Ui.elConectorNoSeGuardo', 'en_US', 'The connector was not saved:'),
    ('en-1838e8d05ed36baa', 'Ui.sistemaExterno', 'en_US', 'External system'),
    ('en-d6bb5610bc12980d', 'Ui.nombreTecnico', 'en_US', 'Technical name'),
    ('en-994a24fe67dff21c', 'Ui.nombreTecnicoAyuda', 'en_US', 'Rules use it. It cannot be changed later.'),
    ('en-07adae1bf4a4c62b', 'Ui.direccionBase', 'en_US', 'Base address'),
    ('en-8dfd7729ae8a513f', 'Ui.direccionBaseAyuda', 'en_US', 'Every call of this connector goes to this address and to no other.'),
    ('en-3bb778ae5aaa636c', 'Ui.redAyuda', 'en_US', 'Private allows internal network addresses. Only a platform administrator can declare it.'),
    ('en-623bdf3f9f3d16b7', 'Ui.rutaDePrueba', 'en_US', 'Test path'),
    ('en-3e0e79c46274a067', 'Ui.rutaDePruebaAyuda', 'en_US', 'A path that only reads (GET). Without it the root is tested.'),
    ('en-f02b9190564949a7', 'Ui.tiempoMaximo', 'en_US', 'Time limit (s)'),
    ('en-a6e2d78f31df6324', 'Ui.intentos', 'en_US', 'Attempts'),
    ('en-27d640b0b11d14c5', 'Ui.cabecerasFijas', 'en_US', 'Fixed headers'),
    ('en-bbab5a4a5ee34aa8', 'Ui.cabecerasFijasAyuda', 'en_US', 'One per line, "Name: value". Do not put credentials here: they go in Authentication.'),
    ('en-cdd3ef2a244b15ac', 'Ui.conectorActivo', 'en_US', 'Active'),
    ('en-ae563b29525db985', 'Ui.tipo', 'en_US', 'Type'),
    ('en-e3043e4b101bc43e', 'Ui.nombreDeLaCabecera', 'en_US', 'Header name'),
    ('en-dd10b27eb30f2db5', 'Ui.soloClaveEnCabecera', 'en_US', 'Only for "Key in header".'),
    ('en-6853f85cc9756c77', 'Ui.usuario', 'en_US', 'User'),
    ('en-54f0b335f0ce7695', 'Ui.soloUsuarioYContrasena', 'en_US', 'Only for "User and password".'),
    ('en-dac8ec3a4acf1708', 'Ui.credencial', 'en_US', 'Credential (token, key or password)'),
    ('en-b8fe13bd905963e3', 'Ui.credencialGuardada', 'en_US', 'A credential is already saved. Leave it blank to keep it.'),
    ('en-1d974e015dceab64', 'Ui.credencialAyuda', 'en_US', 'It is stored encrypted and never shown again.'),
    ('en-8b82052f42a93fe2', 'Ui.probarConexion', 'en_US', 'Test connection'),
    ('en-af4cc6bb811bf8b9', 'Ui.probarConexionAyuda', 'en_US', 'Makes a GET call to the test path, with the saved credential, and tells you what the system answered. It changes nothing on the other side.'),
    ('en-f7a607b01188176a', 'Ui.nuevaOperacion', 'en_US', 'New operation'),
    ('en-cbf72f92eacbfd38', 'Ui.operacion', 'en_US', 'Operation'),
    ('en-65724e26c09000a6', 'Ui.llamada', 'en_US', 'Call'),
    ('en-d051ec538fcb2ffe', 'Ui.parametros', 'en_US', 'Parameters'),
    ('en-af0e509d634c9fc9', 'Ui.borrarLaOperacion', 'en_US', 'Delete the operation?'),
    ('en-d0473cccf7e48213', 'Ui.todaviaNoHayOperaciones', 'en_US', 'There are no operations yet'),
    ('en-d3a1638d5954a3cd', 'Ui.operacionesAyuda', 'en_US', 'An operation is the only thing a rule can ask this system: a method, a path and the values it receives.'),
    ('en-cd20b408be2dd567', 'Ui.editarOperacion', 'en_US', 'Edit operation'),
    ('en-3a1cf2a0b4fef48c', 'Ui.laOperacionNoSeGuardo', 'en_US', 'The operation was not saved:'),
    ('en-111975abddf14bf7', 'Ui.codigoTecnico', 'en_US', 'Technical code'),
    ('en-44d0df50fdb105e5', 'Ui.codigoTecnicoAyuda', 'en_US', 'Rules name it. It cannot be changed later.'),
    ('en-58726a014d985638', 'Ui.metodo', 'en_US', 'Method'),
    ('en-62e784aafaa0b0e1', 'Ui.ruta', 'en_US', 'Path'),
    ('en-637f217dcecba691', 'Ui.rutaAyuda', 'en_US', 'Starts with "/". Whatever is between braces is a parameter.'),
    ('en-a01ea0dbf89a64de', 'Ui.parametrosAyuda', 'en_US', 'One line per parameter: name,type (string, number or boolean). Add ,optional if it may be missing.'),
    ('en-b8ff39f640502abc', 'Ui.parametrosDeUrl', 'en_US', 'URL parameters'),
    ('en-64d085332b55fb8e', 'Ui.parametrosDeUrlAyuda', 'en_US', 'One line per parameter: name=value. A value that is only {parameter} is not sent when it is empty.'),
    ('en-39228498feffbfa7', 'Ui.cuerpoJson', 'en_US', 'Body (JSON)'),
    ('en-d2b03f43f4f85456', 'Ui.cuerpoJsonAyuda', 'en_US', 'One line per item: path=value. Dots build levels (resource.id). A value that is only {parameter} keeps its type, with more text it is a string. Only for POST, PUT and PATCH.'),
    ('en-8ee2d5f1063e2876', 'Ui.codigosDeExito', 'en_US', 'Success codes'),
    ('en-3706558c7be67220', 'Ui.codigosDeExitoAyuda', 'en_US', 'Blank: any 2xx.'),
    ('en-7d1f0c0fe1f2b61b', 'Ui.probarOperacion', 'en_US', 'Test the operation'),
    ('en-885fca18848c86be', 'Ui.sinParametros', 'en_US', 'This operation takes no parameters.'),
    ('en-ef195e6b7393a466', 'Ui.vistaPrevia', 'en_US', 'Preview'),
    ('en-f826c20a7c78b768', 'Ui.enviarDePrueba', 'en_US', 'Send as a test'),
    ('en-aaed6627064f2140', 'Ui.probarOperacionAyuda', 'en_US', 'The preview shows what would be sent, without sending it. Only GET operations can be sent as a test, so nothing changes on the other side.'),
    ('en-1008574c768cdfe7', 'Ui.seEnvio', 'en_US', 'Sent'),
    ('en-059ef22393f9a14e', 'Ui.seEnviaria', 'en_US', 'Would be sent'),
    ('en-2a56e062d489464d', 'Ui.respuesta', 'en_US', 'Response');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-2e4b2bc493fbf942', 'Ui.llamadasSalientes', 'en_US', 'Outgoing calls'),
    ('en-c25d08743b370c3e', 'Ui.llamadaPendiente', 'en_US', 'Pending'),
    ('en-fa4b603b55455991', 'Ui.llamadaEnviando', 'en_US', 'Sending'),
    ('en-247806f397ad9dfa', 'Ui.llamadaReintentando', 'en_US', 'Waiting to retry'),
    ('en-ec7592366d54706d', 'Ui.llamadaDescartada', 'en_US', 'Dropped'),
    ('en-82aca823b52ebdbf', 'Ui.llamadaEnviada', 'en_US', 'Sent'),
    ('en-a6cf89ed26e93412', 'Ui.todos', 'en_US', 'All'),
    ('en-6d01864f6218d4c8', 'Ui.registro', 'en_US', 'Record'),
    ('en-855b7de8a2921786', 'Ui.detalle', 'en_US', 'Detail'),
    ('en-be66de4cf88bf3e6', 'Ui.proximoIntento', 'en_US', 'Next attempt'),
    ('en-f033f9bc0caeb921', 'Ui.verDetalle', 'en_US', 'View detail'),
    ('en-67894d7114d975ed', 'Ui.contenidoVaciado', 'en_US', 'The content of this call was emptied because of its age.'),
    ('en-e3d66224d64d56bb', 'Ui.rutaEnviada', 'en_US', 'Path'),
    ('en-55249c58dd47c926', 'Ui.cuerpoEnviado', 'en_US', 'Body sent'),
    ('en-18432ef3443ed285', 'Ui.terminada', 'en_US', 'Finished'),
    ('en-0b28ca157628a15a', 'Ui.reenviar', 'en_US', 'Send again'),
    ('en-7bdee8937a546ea0', 'Ui.descartarLaLlamada', 'en_US', 'Discard the call? It will not be sent.'),
    ('en-601a7cbb01fe7ef0', 'Ui.descartar', 'en_US', 'Discard'),
    ('en-d036c8e37df44284', 'Ui.noHayLlamadas', 'en_US', 'There are no calls to show'),
    ('en-a986d444f883459a', 'Ui.llamadasAyuda', 'en_US', 'Every notice a rule asks to send to an external system appears here, with how it went.'),
    ('en-936de3178d04ce44', 'Ui.anterior', 'en_US', 'Previous'),
    ('en-e919aecc7b0167c6', 'Ui.siguiente', 'en_US', 'Next'),
    ('en-8af4474f1574d54c', 'Ui.cuando', 'en_US', 'When'),
    ('en-3f32fc3c84de4aa9', 'Ui.limpiar', 'en_US', 'Clear'),
    ('en-03da5cc482bdae10', 'Ui.filtrar', 'en_US', 'Filter');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-51105f908362b0e5', 'Ui.lecturasProgramadas', 'en_US', 'Scheduled reads'),
    ('en-af5427aba46402c6', 'Ui.lecturaCorrecta', 'en_US', 'Correct'),
    ('en-8b7fd8a5c1fb18f7', 'Ui.lecturaConAvisos', 'en_US', 'With warnings'),
    ('en-7db41b253a8dc5c4', 'Ui.lecturaFallida', 'en_US', 'Failed'),
    ('en-ba00fa834a0a23cf', 'Ui.recibeEn', 'en_US', 'Receives in'),
    ('en-4d73339c9543eaa7', 'Ui.proximaLectura', 'en_US', 'Next read'),
    ('en-6591a81e97c98f98', 'Ui.ultimasLecturas', 'en_US', 'Latest reads'),
    ('en-18b879a252f64881', 'Ui.conectorDesactivado', 'en_US', 'Connector turned off'),
    ('en-5ef831cae591b3a4', 'Ui.leyendoAhora', 'en_US', 'Reading now'),
    ('en-c51028abfa6acf7c', 'Ui.desdeLaUltimaLectura', 'en_US', 'Asks for what is new since'),
    ('en-2930f8f32f3fc630', 'Ui.alProximoMinuto', 'en_US', 'On the next cron pass'),
    ('en-df38a5e7df9805d8', 'Ui.leidos', 'en_US', 'read'),
    ('en-834e5e68cfd6d341', 'Ui.creados', 'en_US', 'created'),
    ('en-82af9f17ea22d7b4', 'Ui.actualizados', 'en_US', 'updated'),
    ('en-8699c81a78127f2b', 'Ui.sinCambios', 'en_US', 'Unchanged'),
    ('en-54247262616a02c9', 'Ui.advertencias', 'en_US', 'Warnings'),
    ('en-bb52f5d2d605078b', 'Ui.errores', 'en_US', 'Errors'),
    ('en-ffdcdcc8f0dc8755', 'Ui.manual', 'en_US', 'manual'),
    ('en-9f931ff27460e829', 'Ui.quedoMasPorLeer', 'en_US', 'There was more to read: it will continue in the next read.'),
    ('en-a2323b9040861b39', 'Ui.leerAhora', 'en_US', 'Read now'),
    ('en-4ae987c4bcab1816', 'Ui.noHayLecturas', 'en_US', 'There are no scheduled reads'),
    ('en-ce60c0cc96fad2d2', 'Ui.lecturasAyuda', 'en_US', 'In a connector, create an operation of type "Scheduled read" to bring records from another system.'),
    ('en-8242ecffa2cc5985', 'Ui.lecturaProgramadaCorta', 'en_US', 'Read'),
    ('en-4dc2211c04d10fb2', 'Ui.tipoDeOperacion', 'en_US', 'Operation type'),
    ('en-92245014916620b1', 'Ui.operacionDeEnvio', 'en_US', 'Send: a rule asks for it to notify the other system'),
    ('en-203311cca021f53f', 'Ui.operacionDeLectura', 'en_US', 'Scheduled read: brings records from the other system'),
    ('en-4b324665ddc281f2', 'Ui.tipoDeOperacionAyuda', 'en_US', 'It cannot be changed later.'),
    ('en-39a47122352e5285', 'Ui.configuracionDeLectura', 'en_US', 'Read configuration (JSON)'),
    ('en-c48f53946a938b4b', 'Ui.configuracionDeLecturaAyuda', 'en_US', 'Each item is created or updated by looking it up with the external id. A value with no translation in valueMap is not saved and is reported as a warning. This operation must be GET and takes no parameters.');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-ce939b3388de8de5', 'Ui.otrosSistemas', 'en_US', 'Other systems:'),
    ('en-75ac99dcc797eee9', 'Ui.avisaAUnSistemaExterno', 'en_US', 'Notifies an external system: asks for an operation of a connector');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-b26c4a82a815e4a8', 'Ui.importar', 'en_US', 'Import'),
    ('en-260622ecabec2257', 'Ui.encabezadosSinCampo', 'en_US', 'Headers with no field:'),
    ('en-116c6663459aafcc', 'Ui.resultadoDeLaImportacion', 'en_US', 'Import result'),
    ('en-f21d6ecf7fc52f47', 'Ui.filasLeidas', 'en_US', 'Rows read'),
    ('en-e085b9455e73a5a9', 'Ui.registrosCreados', 'en_US', 'Created'),
    ('en-be538899625c4cb0', 'Ui.registrosActualizados', 'en_US', 'Updated'),
    ('en-b2bf342b9f3284ac', 'Ui.filasRechazadas', 'en_US', 'Rejected'),
    ('en-193592226c377127', 'Ui.columnasIgnoradas', 'en_US', 'These columns match no field and were not imported:'),
    ('en-f0b5d09e0987cc4a', 'Ui.filasRechazadasDetalle', 'en_US', 'Rejected rows'),
    ('en-ac7876861ef00594', 'Ui.fila', 'en_US', 'Row'),
    ('en-302d0a7c8f03adad', 'Ui.motivo', 'en_US', 'Reason'),
    ('en-a184b7062f31940f', 'Ui.soloPrimerasRechazadas', 'en_US', 'The first 200 are shown.'),
    ('en-96be22e51ca41a7d', 'Ui.corrigeYVuelveAImportar', 'en_US', 'Fix those rows and import the file again: if you choose a field that identifies the record, rows already loaded are updated, not duplicated.'),
    ('en-f8ed5188de8636f5', 'Ui.cargarDesdeCsv', 'en_US', 'Load from a CSV file'),
    ('en-6c33af7c7d0d40da', 'Ui.archivoCsv', 'en_US', 'CSV file'),
    ('en-485328d0df57d23a', 'Ui.importarAyudaArchivo', 'en_US', 'The first row holds the headers, matched by the field''s visible name. Up to %d rows per file.'),
    ('en-d760c5e673bc0998', 'Ui.campoQueIdentificaElRegistro', 'en_US', 'Field that identifies the record (optional)'),
    ('en-f261c517b17e2dd6', 'Ui.siempreCrearRegistros', 'en_US', 'None: always create new records'),
    ('en-e47a0249a0c9482e', 'Ui.importarAyudaClave', 'en_US', 'If you choose one, a row whose value already exists updates that record instead of creating another.'),
    ('en-88c3fc3a04a95364', 'Ui.descargarPlantilla', 'en_US', 'Download template'),
    ('en-1066fa538d9f9d3a', 'Ui.importarNota1', 'en_US', 'An empty cell does not erase the value a record already has.'),
    ('en-0af42fc2dca12cfa', 'Ui.importarNota2', 'en_US', 'In a list field you can type the visible name or the code, in a yes/no field, "yes" or "no", dates can be 31-12-2026 or 2026-12-31.'),
    ('en-b7c1025cb7397d5f', 'Ui.importarNota3', 'en_US', 'Each row is saved with your permissions, as if you typed it by hand. Rows with errors are reported and the rest are loaded.'),
    ('en-1d2d3564d65beeb6', 'Ui.campoNumericoSumAvgFin', 'en_US', 'Numeric field (SUM / AVG) or end date'),
    ('en-41c1ab90b1f47ee2', 'Ui.fechaDeInicioPromedioMinutos', 'en_US', 'Start date (average of minutes only)');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-a298f4298bb6dba0', 'Ui.avisos', 'en_US', 'Notices'),
    ('en-986503cedf8edd15', 'Ui.marcarTodosLeidos', 'en_US', 'Mark all as read'),
    ('en-a5e4ec8d4e36215c', 'Ui.sinLeer', 'en_US', 'Unread'),
    ('en-a6cf89ed26e93412', 'Ui.todos', 'en_US', 'All'),
    ('en-cdf433beceddec73', 'Ui.noTienesAvisosSinLeer', 'en_US', 'You have no unread notices.'),
    ('en-93ff0eeed2199a76', 'Ui.noTienesAvisos', 'en_US', 'You have no notices.'),
    ('en-c05dbfdd7cb40981', 'Ui.abrirRegistro', 'en_US', 'Open record'),
    ('en-502a5344f45b0adf', 'Ui.marcarLeido', 'en_US', 'Mark as read'),
    ('en-936de3178d04ce44', 'Ui.anterior', 'en_US', 'Previous'),
    ('en-e919aecc7b0167c6', 'Ui.siguiente', 'en_US', 'Next'),
    ('en-b538f1bd2f2640cd', 'Ui.avisaAPersonas', 'en_US', 'Notifies people: leaves a notice in their inbox and, if you want, sends them an e-mail');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-38b1d43a4f45ac1b', 'Ui.usarMiPosicion', 'en_US', 'Use my location'),
    ('en-cc33b29dc1c58adb', 'Ui.tomarFoto', 'en_US', 'Take photo'),
    ('en-97482b6cbf554d69', 'Ui.filtrarPorColumna', 'en_US', 'Filter by column'),
    ('en-392aa74c8c4a26f6', 'Ui.aplicarFiltros', 'en_US', 'Apply filters'),
    ('en-06c11aba1feb74a5', 'Ui.quitarFiltros', 'en_US', 'Clear filters');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-99367331f6929d18', 'Ui.reglasPorRelacion', 'en_US', 'Rules per relation'),
    ('en-86fa4dce962628e2', 'Ui.reglasDeSeleccion', 'en_US', 'Selection rules'),
    ('en-3bd9ff6604f420ab', 'Ui.schema.layoutSelectionRules', 'en_US', 'Selection rules'),
    ('en-9abca83ac9538273', 'Ui.schema.layoutSelectionRelations', 'en_US', 'Rules per relation (Parent view)'),
    ('en-c4ddd5e75494e364', 'Ui.sinRelacionesParaElegir', 'en_US', 'This entity has no relations where a record of another entity is chosen.'),
    ('en-0d4a19f597a0ad43', 'Ui.reglasPorRelacionAyuda', 'en_US', 'Choose which selection rule limits the records that can be chosen in each relation. Rules belong to the entity being chosen (the one in the Related entity column). Records already linked are not changed.'),
    ('en-dffaebea8eb16f2d', 'Ui.entidadRelacionada', 'en_US', 'Related entity'),
    ('en-59da6b08de386644', 'Ui.reglaDeSeleccion', 'en_US', 'Selection rule'),
    ('en-42b7790fb26f136d', 'Ui.heredar', 'en_US', 'Inherit'),
    ('en-00213f94d9468c67', 'Ui.heredarSinRegla', 'en_US', 'Inherit (the related entity has no default rule)'),
    ('en-5ee4ec32928352ad', 'Ui.sinRegla', 'en_US', 'No rule'),
    ('en-6be59b34789d1e8d', 'Ui.nuevaRegla', 'en_US', 'New rule'),
    ('en-f9dffa49e9d92d63', 'Ui.reglasDeSeleccionAyuda', 'en_US', 'A rule limits which records of this entity can be chosen when linking them from another record. It does not change the list or records already linked.'),
    ('en-10344d95c0eda0dd', 'Ui.sinReglasDeSeleccion', 'en_US', 'There are no rules for this entity yet.'),
    ('en-6c586e0d3786c13d', 'Ui.porDefecto', 'en_US', 'Default'),
    ('en-321fa4301973749d', 'Ui.rechazaAlGuardar', 'en_US', 'Rejects on save'),
    ('en-f7275b8d6700402c', 'Ui.confirmarBorrarRegla', 'en_US', 'Delete this rule? Relations that used it go back to inheriting.'),
    ('en-9018ba90e13344d4', 'Ui.nombreDeLaRegla', 'en_US', 'Rule name'),
    ('en-087b4ceb70176204', 'Ui.condiciones', 'en_US', 'Conditions'),
    ('en-9c36a3973064fbcc', 'Ui.tambienRechazarAlGuardar', 'en_US', 'Also reject on save (API, CSV import)'),
    ('en-0192dcf73e7fda3c', 'Ui.reglaPorDefectoDeLaEntidad', 'en_US', 'Default rule: inherited by relations pointing to this entity'),
    ('en-78d61e4c84d56af6', 'Ui.selTodas', 'en_US', 'All conditions (AND)'),
    ('en-ded6687703dfef8b', 'Ui.selAlguna', 'en_US', 'Any condition (OR)'),
    ('en-98cbb457538ec277', 'Ui.selAgregarCondicion', 'en_US', 'Add condition'),
    ('en-6134430659cebbd4', 'Ui.selAgregarGrupo', 'en_US', 'Add group'),
    ('en-381095f492a0df41', 'Ui.selQuitar', 'en_US', 'Remove'),
    ('en-6a49da502ceb3494', 'Ui.selElegirCampo', 'en_US', 'Choose field…'),
    ('en-c2be6d7b18470ef5', 'Ui.selValoresSeparados', 'en_US', 'Separate values with commas'),
    ('en-7e5a115215f9cb90', 'Ui.selY', 'en_US', 'and'),
    ('en-7acfa07dedf4b987', 'Ui.selO', 'en_US', 'or'),
    ('en-62a036cc09c6d0f6', 'Ui.selSinCondiciones', 'en_US', 'No conditions yet.'),
    ('en-6885712bab99e57e', 'Ui.selOpEquals', 'en_US', 'equals'),
    ('en-18a43c33dfbd816b', 'Ui.selOpNotEquals', 'en_US', 'is not'),
    ('en-5831da0fa3a3bc18', 'Ui.selOpIn', 'en_US', 'is one of'),
    ('en-97e1658d10bf4da6', 'Ui.selOpNotIn', 'en_US', 'is none of'),
    ('en-4089cddafe7d1f08', 'Ui.selOpEmpty', 'en_US', 'is empty'),
    ('en-ea732c7522418364', 'Ui.selOpNotEmpty', 'en_US', 'is not empty'),
    ('en-34fbedc547eb8c73', 'Ui.selOpGreaterThan', 'en_US', 'is greater than'),
    ('en-636f4246f6d90700', 'Ui.selOpLessThan', 'en_US', 'is less than');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-71aad794aa7aa8ac', 'Ui.crearReglasEn', 'en_US', 'Create rules in');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-86d56a983aaaf596', 'Ui.prefijoOpcional', 'en_US', 'Prefix (optional)'),
    ('en-fa98c17cb5208864', 'Ui.digitosDelNumero', 'en_US', 'Number digits'),
    ('en-6f2be42ddd037300', 'Ui.siguienteNumero', 'en_US', 'Next number'),
    ('en-2f1dcc36e07553ec', 'Ui.folioAutomaticoAyuda', 'en_US', 'The system numbers each new record and the folio cannot be changed afterwards. If you already have folios in another system, enter the number to continue from.'),
    ('en-e24c1b2855a2872f', 'Ui.folioCambioAyuda', 'en_US', 'Changes apply to records created from now on. Folios already assigned are not modified. A number that is already in use is skipped.'),
    ('en-419fda41ec769aad', 'Ui.importarNotaRelacion', 'en_US', 'In a column that points to another record (for example, the quote of an order) you can write its folio or its name. It must already exist and be unique.');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-57fa9fe37b952e6a', 'Ui.recalculaUnTotalEnElPadre', 'en_US', 'Recalculates in the parent record the sum (or count, or average) of a field of this record and its siblings');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-23b3db6faa26d3da', 'Ui.leyendaEntidad', 'en_US', 'Entity'),
    ('en-e925446f745ca0b6', 'Ui.leyendaCampo', 'en_US', 'Field'),
    ('en-475bcb94da832d90', 'Ui.leyendaRelacion', 'en_US', 'Relation'),
    ('en-19944a3388f7fdba', 'Ui.leyendaReglas', 'en_US', 'Rules, reports and printing'),
    ('en-46c7201973126ba3', 'Ui.leyendaDiseno', 'en_US', 'Layout'),
    ('en-c2b72c65b66dac0c', 'Ui.leyendaModulo', 'en_US', 'Module');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-e8bf166a12f87f22', 'Ui.grillaCampoObligatorio', 'en_US', 'Required field'),
    ('en-e6008c0839cb6082', 'Ui.grillaValorNoValido', 'en_US', 'Invalid value'),
    ('en-d29150993908a08a', 'Ui.grillaGuardado', 'en_US', 'Changes saved'),
    ('en-2d0f23bc09eb4b4f', 'Ui.grillaSinCambios', 'en_US', 'There are no changes to save'),
    ('en-b9394ce4ee399f0a', 'Ui.grillaAlgunasFilasNoSeGuardaron', 'en_US', 'Some rows were not saved'),
    ('en-16f14fffbe4d9e01', 'Ui.grillaConfirmarQuitar', 'en_US', 'Delete the marked rows when saving?'),
    ('en-a17f115998ea8e27', 'Ui.grillaQuitarFila', 'en_US', 'Remove row'),
    ('en-b231537d8e9b3140', 'Ui.grillaAgregarFila', 'en_US', 'Add row'),
    ('en-aaf0bc80813da64c', 'Ui.grillaGuardarCambios', 'en_US', 'Save changes'),
    ('en-634f6a17f3a818ea', 'Ui.grillaEditable', 'en_US', 'Editable grid'),
    ('en-578d29eecb4a99de', 'Ui.grillaEditableAyuda', 'en_US', 'The child records are edited directly in a grid, without opening each one. Each field decides which columns can be edited.');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-1586779e8beb0927', 'Ui.editarGrilla', 'en_US', 'Edit grid'),
    ('en-fb0933850c388a96', 'Ui.confirmarEliminarRegistro', 'en_US', 'Delete this record?');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-27d73173b9a23653', 'Ui.distribucionSinMenu', 'en_US', 'No side menu'),
    ('en-143424071240ecae', 'Ui.distribucionHistorialFlotante', 'en_US', 'Floating history'),
    ('en-8732d73ea85b4e88', 'Ui.distribucionSinMenuNiHistorial', 'en_US', 'No menu or history');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-b41cc39172f5c264', 'Ui.copiarDeDetalle', 'en_US', 'Copy from Detail'),
    ('en-1a76ada3f6e48dcc', 'Ui.copiarDeLista', 'en_US', 'Copy from List'),
    ('en-7bce1fe87b164a9f', 'Ui.ordenPorDefecto', 'en_US', 'Default order'),
    ('es-7bce1fe87b164a9f', 'Ui.ordenPorDefecto', 'es_ES', 'Orden por defecto'),
    ('en-18efb379dc23bbad', 'Ui.sinOrdenFijado', 'en_US', 'Not sorted: click to sort by this column'),
    ('es-18efb379dc23bbad', 'Ui.sinOrdenFijado', 'es_ES', 'Sin orden: haz clic para ordenar por esta columna'),
    ('en-b581de96568f243b', 'Ui.ordenAscendente', 'en_US', 'Ascending order'),
    ('es-b581de96568f243b', 'Ui.ordenAscendente', 'es_ES', 'Orden ascendente'),
    ('en-65ac91014699116a', 'Ui.ordenDescendente', 'en_US', 'Descending order'),
    ('es-65ac91014699116a', 'Ui.ordenDescendente', 'es_ES', 'Orden descendente'),
    ('en-963b291a597473bb', 'Ui.copiadoRevisaYGuarda', 'en_US', 'Copied: review it and press Save to apply it.'),
    ('en-79ac87bae24d539d', 'Ui.recuperarElPlanAnterior', 'en_US', 'Restore the previous plan'),
    ('es-79ac87bae24d539d', 'Ui.recuperarElPlanAnterior', 'es_ES', 'Recuperar el plan anterior'),
    ('en-47168b2bf29cb93b', 'Ui.sueltaElArchivoJson', 'en_US', 'Drop the JSON file to load the plan'),
    ('es-47168b2bf29cb93b', 'Ui.sueltaElArchivoJson', 'es_ES', 'Suelta el archivo JSON para cargar el plan'),
    ('en-5a2e5a3f6de9f674', 'Ui.planCargadoDesde', 'en_US', 'Plan loaded from'),
    ('es-5a2e5a3f6de9f674', 'Ui.planCargadoDesde', 'es_ES', 'Plan cargado desde'),
    ('en-8b92f17b9b107529', 'Ui.elArchivoNoEsJson', 'en_US', 'The file must have a .json extension.'),
    ('es-8b92f17b9b107529', 'Ui.elArchivoNoEsJson', 'es_ES', 'El archivo debe tener extensión .json.'),
    ('en-cce5504c843a709f', 'Ui.elArchivoSuperaUnMegabyte', 'en_US', 'The file is larger than 1 MB.'),
    ('es-cce5504c843a709f', 'Ui.elArchivoSuperaUnMegabyte', 'es_ES', 'El archivo supera 1 MB.'),
    ('en-b8fd6f097ba6509a', 'Ui.noSePudoLeerElArchivo', 'en_US', 'The file could not be read.'),
    ('es-b8fd6f097ba6509a', 'Ui.noSePudoLeerElArchivo', 'es_ES', 'No se pudo leer el archivo.');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('lbl-mon-simbolo-es', 'Moneda.simbolo', 'es_ES', 'Símbolo'),
    ('en-a8ce976d0e2b361d', 'Moneda.simbolo', 'en_US', 'Symbol');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-2e7ff816731e2337', 'Ui.selectorDeMoneda', 'en_US', 'Currency selector'),
    ('en-2011ff0a807ab5f6', 'Ui.moneda', 'en_US', 'Currency'),
    ('en-f6e2f7e065161eaf', 'Ui.etiquetaALaIzquierda', 'en_US', 'Label on the left'),
    ('en-b3d5445090f5bc27', 'Ui.campoConEnlace', 'en_US', 'Links to the record'),
    ('en-6b0ad4c942c509b8', 'Ui.campoDeRegistroRelacionado', 'en_US', 'Field of a related record'),
    ('en-b73dd39da2d6863b', 'Ui.campoDeRegistroRelacionadoAyuda', 'en_US', 'Shows a value from the record this one points to. View only, never edited, and each person sees it only if they can read that record.'),
    ('en-e6bf1c4f749aedf5', 'Ui.relacion', 'en_US', 'Relation'),
    ('en-46983ed5a2fc91a8', 'Ui.campoORelacion', 'en_US', 'Field or relation'),
    ('en-4f430ad54816fb42', 'Ui.campo', 'en_US', 'Field'),
    ('en-442d3edf5ab6515f', 'Ui.agregar', 'en_US', 'Add'),
    ('en-d23d8003eefd071a', 'Ui.elegirRelacion', 'en_US', 'Choose relation…'),
    ('en-061e698a7dedb305', 'Ui.elegirCampoORelacion', 'en_US', 'Choose field or relation…'),
    ('en-0ab196534a5fefa2', 'Ui.elegirCampo', 'en_US', 'Choose field…');

-- Canales Meta: entrada de menu y etiquetas en ingles.
INSERT INTO xplaya_menu_item
    (id, parent_id, kind, entity_type, route_name, active_route_prefix, label_key, label_default, icon, requires_admin, visible, sort_order)
VALUES
    ('menu-admin-channels', 'menu-admin', 'route', NULL, 'xplaya_admin_channels', 'xplaya_admin_channel', 'Admin.channels', 'Canales', 'messages', 1, 1, 14);

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-5c82c432f2cb5e3f', 'Admin.channels', 'en_US', 'Channels'),
    ('en-740be825990d1c51', 'Ui.canales', 'en_US', 'Channels'),
    ('en-cdec08efbbeb79be', 'Ui.canalesWebhook', 'en_US', 'Data for your Meta app'),
    ('en-85a08f0b586950ae', 'Ui.canalesDireccion', 'en_US', 'Webhook address'),
    ('en-6979743f2402d027', 'Ui.canalesTokenVerificacion', 'en_US', 'Verification token'),
    ('en-0b1f60e9bdf856ac', 'Ui.canalesRegenerarConfirmar', 'en_US', 'Generate a new token? Meta will stop verifying with the previous one.'),
    ('en-dddd6c696a5a595f', 'Ui.canalesRegenerar', 'en_US', 'Regenerate'),
    ('en-845d451a68b2485e', 'Ui.canalesConexion', 'en_US', 'Connection with Meta'),
    ('en-a89c6cc1e876fd56', 'Ui.canalesHabilitado', 'en_US', 'Enabled'),
    ('en-6c2b25867be27656', 'Ui.canalesHabilitadoAyuda', 'en_US', 'While disabled, the webhook answers that it does not exist and nothing is processed or sent. Meta turns the subscription off after an hour of failures.'),
    ('en-6a926aa96bbbbf6b', 'Ui.canalesAppSecret', 'en_US', 'App secret'),
    ('en-a4153b277d517f70', 'Ui.canalesGuardado', 'en_US', 'Saved. Leave it blank to keep it.'),
    ('en-ce1300312119cc02', 'Ui.canalesTokenPagina', 'en_US', 'Page token'),
    ('en-6ef0ab67a77ca331', 'Ui.canalesVersion', 'en_US', 'Graph API version'),
    ('en-45e405bd5c55a077', 'Ui.canalesEventos', 'en_US', 'Latest events received'),
    ('en-c8d1250bd623ef6f', 'Ui.canalesTipo', 'en_US', 'Type'),
    ('en-81dddfcecf3a831b', 'Ui.canalesError', 'en_US', 'Error'),
    ('en-63638224e9e1ed03', 'Ui.canalesFormulario', 'en_US', 'Ad form'),
    ('en-827041783160130a', 'Ui.canalesMensajeInstagram', 'en_US', 'Instagram message'),
    ('en-741c39ab6aa4358c', 'Ui.canalesMensajeFacebook', 'en_US', 'Messenger message'),
    ('en-d72ca8cf9eb1b5be', 'Ui.canalesSinEventos', 'en_US', 'No event has arrived yet.'),
    ('en-2b95bbe389d96cb8', 'Ui.eventoPendiente', 'en_US', 'Pending'),
    ('en-11c6b29d4a2e8882', 'Ui.eventoProcesando', 'en_US', 'Processing'),
    ('en-a73d806b82b97eff', 'Ui.eventoReintentando', 'en_US', 'Waiting to retry'),
    ('en-f763c5f79dee5c2d', 'Ui.eventoDescartado', 'en_US', 'Dropped'),
    ('en-fcdb9c33caedbbf0', 'Ui.eventoProcesado', 'en_US', 'Processed'),
    ('en-de103434b1c31196', 'Ui.reintentar', 'en_US', 'Retry');

-- Canales Meta: formularios de anuncios, etiquetas en ingles.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-fa33e010523c071d', 'Ui.canalesFormularios', 'en_US', 'Ad forms'),
    ('en-ec148b865317072b', 'Ui.datoNombre', 'en_US', 'Name'),
    ('en-95a3239964fbb588', 'Ui.datoTelefono', 'en_US', 'Phone'),
    ('en-31daddb2fad53a29', 'Ui.datoCorreo', 'en_US', 'Email'),
    ('en-e7a9ae287d15a92c', 'Ui.datoDetalle', 'en_US', 'Detail (all the answers)'),
    ('en-e686a4e1afabac9b', 'Ui.datoCampana', 'en_US', 'Campaign'),
    ('en-9bd117955b7dca45', 'Ui.datoOrigen', 'en_US', 'Source'),
    ('en-46e48106ce39a88c', 'Ui.datoEstado', 'en_US', 'Status'),
    ('en-177777771127faa3', 'Ui.datoResumen', 'en_US', 'Conversation summary'),
    ('en-731d7e78b35f6f07', 'Ui.valorOrigenFormulario', 'en_US', 'Source: form'),
    ('en-40b5c81e43a337c7', 'Ui.valorOrigenFacebook', 'en_US', 'Source: Facebook'),
    ('en-6cab94cc2eed869e', 'Ui.valorOrigenInstagram', 'en_US', 'Source: Instagram'),
    ('en-4eb3682ba7881fdd', 'Ui.valorEstadoNuevo', 'en_US', 'Status: new'),
    ('en-6b71133099cddeba', 'Ui.valorEstadoDerivado', 'en_US', 'Status: handed over'),
    ('en-37e1076f054df5c8', 'Ui.canalesDestino', 'en_US', 'Where records are saved'),
    ('en-fb017f3cc9eb4bf9', 'Ui.canalesEntidad', 'en_US', 'Destination entity'),
    ('en-886b40fc69103d09', 'Ui.canalesEntidadAyuda', 'en_US', 'Changing it loads its fields; what you have not saved is lost.'),
    ('en-ef40fda5f6630700', 'Ui.canalesCredencial', 'en_US', 'Service credential'),
    ('en-1821f84c92631889', 'Ui.canalesCredencialAyuda', 'en_US', 'Its roles define what can be touched. It must be able to read every record, create and edit.'),
    ('en-45bb16b154bf882d', 'Ui.canalesIdentificador', 'en_US', 'External identifier field'),
    ('en-c6885445fa7f9d5f', 'Ui.canalesIdentificadorAyuda', 'en_US', 'A text field only this module uses: it prevents duplicate records.'),
    ('en-ae214c9b71cb0717', 'Ui.canalesCodigoPais', 'en_US', 'Country code for phone numbers'),
    ('en-9a6b7f1bfcf995f2', 'Ui.canalesCampos', 'en_US', 'Which field gets each piece of data'),
    ('en-e1a53e59d5ab2bf0', 'Ui.canalesNoGuardar', 'en_US', 'Do not save'),
    ('en-9a037d5bed279f26', 'Ui.canalesValores', 'en_US', 'Values written to source and status'),
    ('en-127be8ae7b1765fc', 'Ui.canalesPreguntas', 'en_US', 'Questions in your forms'),
    ('en-fbd1048150bbf18a', 'Ui.canalesPreguntasAyuda', 'en_US', 'The full name, phone and email Meta asks for by default are recognised automatically. Add your own questions here and choose which field stores each answer; save to get more rows.'),
    ('en-4f503a26e37321ba', 'Ui.canalesPregunta', 'en_US', 'Form question'),
    ('en-8ca5f03ee97f554b', 'Ui.canalesCampo', 'en_US', 'Field that stores it'),
    ('en-bb5e5f16c4b47ead', 'Ui.canalesProbar', 'en_US', 'Try it'),
    ('en-1d194707bf296afd', 'Ui.canalesProbarAyuda', 'en_US', 'Uses the saved settings. Unless you tick “Save the record”, it only shows what would be saved.'),
    ('en-98c017b23a66b079', 'Ui.canalesProbarEjemplo', 'en_US', 'Sample answers (without Meta)'),
    ('en-f4ce577476049819', 'Ui.canalesProbarMeta', 'en_US', 'A real form (leadgen_id)'),
    ('en-44da97f784b73cfb', 'Ui.canalesRespuestas', 'en_US', 'Sample answers, one per line (question: answer)'),
    ('en-5fbe0ff81d32bf84', 'Ui.canalesGuardarRegistro', 'en_US', 'Save the record'),
    ('en-7a8dd83b25e88435', 'Ui.canalesCreado', 'en_US', 'Record created.'),
    ('en-7ff39849f0d0915a', 'Ui.canalesActualizado', 'en_US', 'Record updated.'),
    ('en-42d9e9956ebf33ed', 'Ui.canalesVerRegistro', 'en_US', 'View the record'),
    ('en-53121aba90bcd0fd', 'Ui.canalesSeCrearia', 'en_US', 'A record would be created with this data:'),
    ('en-c2d48f9594a892a0', 'Ui.canalesSeActualizaria', 'en_US', 'A record would be updated with this data:');

-- Canales Meta: agente de mensajes.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-179d173f57cb085b', 'Ui.canalesAgente', 'en_US', 'Message agent'),
    ('en-7a1a88c90522d3ee', 'Ui.agenteDestino', 'en_US', 'The data of each conversation is saved in'),
    ('en-f579af532a4a2814', 'Ui.agenteDestinoMapeo', 'en_US', ', with the same destination and mapping as the ad forms.'),
    ('en-07b32fb8e689bfa9', 'Ui.agenteSinDestino', 'en_US', 'Where the records are saved has not been chosen. Meanwhile, messages wait.'),
    ('en-99b4a707d14fba17', 'Ui.agenteElegirDestino', 'en_US', 'Choose destination'),
    ('en-fc8ac2248baa9fc0', 'Ui.agenteInstrucciones', 'en_US', 'Business instructions'),
    ('en-7b0c45280166ad39', 'Ui.agenteInstruccionesAyuda', 'en_US', 'What the business sells, which tone to use and what to find out. Without instructions the agent does not answer. It is already forbidden to make up prices or times, confirm appointments and ask for identity documents or cards.'),
    ('en-1739642e836d2ce5', 'Ui.agenteModelo', 'en_US', 'Model'),
    ('en-78a3b2198f2ad47e', 'Ui.agenteEsfuerzo', 'en_US', 'Effort'),
    ('en-95534f1d9ca41b4a', 'Ui.agenteEsfuerzoAyuda', 'en_US', '“off” for models that do not accept it.'),
    ('en-e74a9bb95c85705f', 'Ui.agenteTope', 'en_US', 'Answers per day'),
    ('en-745895ec90efc774', 'Ui.agenteAvisar', 'en_US', 'Notify on hand-off'),
    ('en-e2c3ce979aa74db8', 'Ui.agenteAviso', 'en_US', 'Text before the first answer'),
    ('en-d286fd2b4bfe86cf', 'Ui.agenteProbarAyuda', 'en_US', 'Asks the AI with the saved settings. Nothing is sent or saved.'),
    ('en-2b4abdbc6cbe6fdd', 'Ui.agenteMensaje', 'en_US', 'Sample message'),
    ('en-c4b33107af9b43a7', 'Ui.agenteDeriva', 'en_US', 'Hands off to a person?'),
    ('en-c344e49acd99e146', 'Ui.no', 'en_US', 'No'),
    ('en-eebb645fb1a64e1d', 'Ui.agenteConversaciones', 'en_US', 'Conversations'),
    ('en-a4acaaa8e66579d2', 'Ui.agenteSinConversaciones', 'en_US', 'There are no conversations yet.'),
    ('en-0441b8397bb07e72', 'Ui.agenteCanal', 'en_US', 'Channel'),
    ('en-a72b5617134dd49f', 'Ui.agenteUltimoMensaje', 'en_US', 'Last message'),
    ('en-1b206e8bef9fe387', 'Ui.agenteAtiende', 'en_US', 'Handled by'),
    ('en-ff85b2188f79be53', 'Ui.agentePersona', 'en_US', 'A person'),
    ('en-404e72e909237e48', 'Ui.agenteAsistente', 'en_US', 'The assistant'),
    ('en-4d7da2d006f82b15', 'Ui.agenteFaltanValores', 'en_US', 'Without these values, records coming from messages will have no origin or will not be marked as handed off:'),
    ('en-249fc07f1ddbd791', 'Ui.agenteCompletarValores', 'en_US', 'Complete them in Record destination'),
    ('en-eec30291928a07ef', 'Ui.agenteReactivar', 'en_US', 'Reactivate assistant');

-- Canales Meta: preparacion automatica de Lead.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-2e88a404cb92c504', 'Ui.leadAuto', 'en_US', 'Set up automatically'),
    ('en-986f9d637d51e84d', 'Ui.leadAutoAyuda', 'en_US', 'Creates the Lead entity (or completes the one you have), its service credential and the mapping. It does not delete or change your fields.'),
    ('en-db94d59d52583416', 'Ui.leadAutoBoton', 'en_US', 'Prepare Lead');

-- Canales Meta: plantilla de instrucciones y modelo general.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-b8b0651c9673c4ed', 'Ui.agenteInstruccionesGuia', 'en_US', 'Fill in the fields in brackets and delete what does not apply. Markdown is accepted. Until you change it, the agent does not answer. The agent only knows what you write here: it does not look up records. It is already forbidden to make up prices or times, confirm appointments and ask for identity documents or cards.'),
    ('en-4f09975e83af4355', 'Ui.agenteModeloGeneral', 'en_US', 'In General settings (information only):'),
    ('en-c1e56c503bb9aebe', 'Ui.agenteModeloAyuda', 'en_US', 'The agent uses that same key, with its own model.'),
    ('en-328000984d41dc1f', 'Ui.agenteModeloOpenRouterAviso', 'en_US', 'With OpenRouter this model will not work: write it as provider/model, like the one in General settings.');

-- Canales Meta: datos personales.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-7749f9a261c1c88c', 'Ui.canalesDatos', 'en_US', 'Personal data'),
    ('en-23205053042d9590', 'Ui.datosConfirmaAnonimizar', 'en_US', 'Anonymize this person''s data? It cannot be undone.'),
    ('en-8493cddf5e7feceb', 'Ui.datosConfirmaBorrar', 'en_US', 'Delete this person''s data and their record? It cannot be undone.'),
    ('en-945db4d35e6f3058', 'Ui.datosAyuda', 'en_US', 'Anonymizing deletes the messages and the person''s data, and keeps the record without identifying them. Deleting also removes the record. Both are permanent.'),
    ('en-3c625822a44ab832', 'Ui.datosBuscar', 'en_US', 'Search by phone, email or external identifier'),
    ('en-56f187da431d517c', 'Ui.datosSinResultados', 'en_US', 'There are no records with that data.'),
    ('en-0deec0155d455047', 'Ui.datosAnonimizar', 'en_US', 'Anonymize'),
    ('en-f45e4ebcaeced944', 'Ui.datosBorrar', 'en_US', 'Delete'),
    ('en-c0c33db56f1bfab0', 'Ui.datosPurga', 'en_US', 'Old events and messages are emptied by the daily task xplaya:channel:purge; by default, after this many days:');

-- Diagrama de reglas automaticas
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-cc0c574dd6a83b01', 'Ui.diagrama', 'en_US', 'Diagram'),
    ('en-71c2d0528e3c8f5c', 'Ui.acercar', 'en_US', 'Zoom in'),
    ('en-34931228424263e9', 'Ui.alejar', 'en_US', 'Zoom out'),
    ('en-b8ba0aba4379adb2', 'Ui.ajustarALaPantalla', 'en_US', 'Fit to screen'),
    ('en-f1604c58b7b44b23', 'Ui.noSePudoDibujarElDiagrama', 'en_US', 'The diagram could not be drawn.'),
    ('en-7f13848a219dc073', 'Ui.ejecutarAntes', 'en_US', 'Run earlier'),
    ('en-8df53b8302390fca', 'Ui.ejecutarDespues', 'en_US', 'Run later'),
    ('en-d44e2201fad984ff', 'Ui.diagramaAlCrear', 'en_US', 'On create: %s'),
    ('en-ffc625018fcf1d80', 'Ui.diagramaAlModificar', 'en_US', 'On update: %s'),
    ('en-76be94f745489e5e', 'Ui.diagramaAlBorrar', 'en_US', 'On delete: %s'),
    ('en-7aa30513b19a01be', 'Ui.diagramaProgramada', 'en_US', 'Scheduled: %s'),
    ('en-b24a59e9c8ebff6b', 'Ui.diagramaMientrasSeGuarda', 'en_US', 'While saving'),
    ('en-fb08fe64286e7fa3', 'Ui.diagramaDespuesDeGuardar', 'en_US', 'After saving'),
    ('en-caf6ee4f70a88613', 'Ui.diagramaNoSeGuarda', 'en_US', 'Not saved'),
    ('en-bee32396b8090e74', 'Ui.diagramaReglaConErrores', 'en_US', 'Rule with errors'),
    ('en-4ed3bd4330bff424', 'Ui.diagramaNo', 'en_US', 'No'),
    ('en-60b020e287685751', 'Ui.diagramaSi', 'en_US', 'Yes'),
    ('en-1e5d4a1a685c7764', 'Ui.diagramaRechazar', 'en_US', 'Reject: %s'),
    ('en-c263ac48d53d9581', 'Ui.diagramaPorCada', 'en_US', 'For each: %s'),
    ('en-521fbb9383e5b935', 'Ui.diagramaReglasDe', 'en_US', 'Rules of %s'),
    ('en-517116ebc5add453', 'Ui.diagramaCrear', 'en_US', 'Create: %s'),
    ('en-2d49296c27d1438c', 'Ui.diagramaActualizar', 'en_US', 'Update %s: %s'),
    ('en-a25d8c1a7cc98721', 'Ui.diagramaAjustar', 'en_US', 'Add or subtract in %s: %s'),
    ('en-b7158f1e9948946d', 'Ui.diagramaTotalizar', 'en_US', 'Total in %s: %s'),
    ('en-19a02c43ebdc53df', 'Ui.diagramaComentar', 'en_US', 'Comment on %s'),
    ('en-b0930df182421132', 'Ui.diagramaBloquear', 'en_US', 'Lock: %s'),
    ('en-b6c8b8d86d49c007', 'Ui.diagramaDesbloquear', 'en_US', 'Unlock: %s'),
    ('en-95025cb493393fce', 'Ui.diagramaEnviarA', 'en_US', 'Send to %s'),
    ('en-c397ad167422bc43', 'Ui.diagramaAvisar', 'en_US', 'Notify: %s'),
    ('en-9cf41032d71deb78', 'Ui.diagramaAvisarPersonas', 'en_US', 'Notify people'),
    ('en-be37e317fb89198b', 'Ui.diagramaVacio', 'en_US', '%s empty'),
    ('en-bd5a2f5316562867', 'Ui.diagramaNoVacio', 'en_US', '%s filled in'),
    ('en-93400c0c552f5705', 'Ui.diagramaCambio', 'en_US', '%s changed'),
    ('en-fecd0e0dc5574780', 'Ui.diagramaNoCambio', 'en_US', '%s unchanged'),
    ('en-6978f20f2cbb5149', 'Ui.diagramaAntesEra', 'en_US', '%s was %s'),
    ('en-97ee54adb0e20d9f', 'Ui.diagramaAntesNoEra', 'en_US', '%s was not %s'),
    ('en-1388b54d12874881', 'Ui.diagramaY', 'en_US', 'and'),
    ('en-0facdb2cce08ff8b', 'Ui.reglaAnterior', 'en_US', 'Previous rule'),
    ('en-de3a866caea627c6', 'Ui.reglaSiguiente', 'en_US', 'Next rule'),
    ('en-06d3dddac3b4ed3e', 'Ui.hayCambiosSinGuardarSalir', 'en_US', 'There are unsaved changes. Leave without saving?'),
    ('en-e8f167cabd6c772b', 'Ui.activar', 'en_US', 'Activate'),
    ('en-f032985a8981a966', 'Ui.desactivar', 'en_US', 'Deactivate'),
    ('en-31d8dce25a747764', 'Ui.alCrear', 'en_US', 'On create'),
    ('en-689a687c1f2bc795', 'Ui.alModificar', 'en_US', 'On update'),
    ('en-a9760cb7f6a8cd66', 'Ui.alCrearOModificar', 'en_US', 'On create or update'),
    ('en-7132d8a3296ba16b', 'Ui.alBorrar', 'en_US', 'On delete'),
    ('en-50690fdfe2043b95', 'Ui.programada', 'en_US', 'Scheduled'),
    ('en-86f901eb8b8a9c3b', 'Ui.verEnDiagrama', 'en_US', 'View in diagram');

-- Orden de las reglas automaticas arrastrando.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-f6bc83c6d1559e6f', 'Ui.aplicarOrden', 'en_US', 'Apply order'),
    ('en-6105ec2b48a8dfc3', 'Ui.arrastrarParaOrdenar', 'en_US', 'Drag to reorder');

-- Panel de campos en el editor de reglas automaticas.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-6845a7d9bff979f4', 'Ui.asignarValores', 'en_US', 'Set values'),
    ('en-1b2afde8a5d0546f', 'Ui.crearRegistro', 'en_US', 'Create record'),
    ('en-71407d342f68c961', 'Ui.avisar', 'en_US', 'Notify'),
    ('en-2be142896d38650f', 'Ui.rechazar', 'en_US', 'Reject'),
    ('en-3dd79deed8e45af7', 'Ui.llamarConector', 'en_US', 'Call connector'),
    ('en-c291f8d4f72189b1', 'Ui.sinCampo', 'en_US', 'Without a field:'),
    ('en-d701cc662ddaf6ec', 'Ui.buscarCampo', 'en_US', 'Search field…'),
    ('en-f0edf32a21962f76', 'Ui.bloquear', 'en_US', 'Lock'),
    ('en-d92f55ef3c667916', 'Ui.desbloquear', 'en_US', 'Unlock'),
    ('en-9e6eca98a0fab68c', 'Ui.asignarValor', 'en_US', 'Set value'),
    ('en-cb100511a2e5d3f4', 'Ui.asignarConFormula', 'en_US', 'Set with formula'),
    ('en-dce215b866d0b7dd', 'Ui.sumarORestar', 'en_US', 'Add or subtract'),
    ('en-563795b737fe6a1f', 'Ui.ofrecerBotones', 'en_US', 'Offer buttons'),
    ('en-d6903bba850a3138', 'Ui.comentarSuValor', 'en_US', 'Comment its value'),
    ('en-56f9600df746d7a1', 'Ui.totalizarEn', 'en_US', 'Total into'),
    ('en-1c25386821bdbc2b', 'Ui.contarAqui', 'en_US', 'Count these records here'),
    ('en-ef84d1a267c719a1', 'Ui.asignarPorCadaRegistro', 'en_US', 'Set for each record'),
    ('en-4ec86e001bca0898', 'Ui.accionesSobreLaRelacion', 'en_US', 'Actions on the relation'),
    ('en-56b82b0c1844a72d', 'Ui.porCadaRegistro', 'en_US', 'For each record'),
    ('en-000f98be3b72ceb0', 'Ui.copiarNombre', 'en_US', 'Copy name'),
    ('en-adbcf78229ed97e9', 'Ui.sinCoincidencias', 'en_US', 'No matches.'),
    ('en-ffc0944dd98187b3', 'Ui.elijeUnaEntidad', 'en_US', 'Choose an entity to see its fields.');

-- Textos en español que se muestran sin un respaldo en la pantalla.
INSERT INTO xplaya_label (id, label_key, locale, label, created_at, modified_at, deleted) VALUES
    ('es-442d3edf5ab6515f', 'Ui.agregar', 'es_ES', 'Agregar', NOW(), NOW(), 0),
    ('es-61582822c21a574d', 'Ui.ajustesTabGeneral', 'es_ES', 'General', NOW(), NOW(), 0),
    ('es-44e7462d4332a48f', 'Ui.ajustesTabSistema', 'es_ES', 'Sistema', NOW(), NOW(), 0),
    ('es-4f430ad54816fb42', 'Ui.campo', 'es_ES', 'Campo', NOW(), NOW(), 0),
    ('es-6b0ad4c942c509b8', 'Ui.campoDeRegistroRelacionado', 'es_ES', 'Campo de un registro relacionado', NOW(), NOW(), 0),
    ('es-b73dd39da2d6863b', 'Ui.campoDeRegistroRelacionadoAyuda', 'es_ES', 'Muestra un dato del registro al que éste apunta. Solo se ve, no se edita, y cada persona lo ve únicamente si puede leer ese registro.', NOW(), NOW(), 0),
    ('es-46983ed5a2fc91a8', 'Ui.campoORelacion', 'es_ES', 'Campo o relación', NOW(), NOW(), 0),
    ('es-087b4ceb70176204', 'Ui.condiciones', 'es_ES', 'Condiciones', NOW(), NOW(), 0),
    ('es-f7275b8d6700402c', 'Ui.confirmarBorrarRegla', 'es_ES', '¿Borrar esta regla? Las relaciones que la usaban vuelven a heredar.', NOW(), NOW(), 0),
    ('es-71aad794aa7aa8ac', 'Ui.crearReglasEn', 'es_ES', 'Crear reglas en', NOW(), NOW(), 0),
    ('es-1586779e8beb0927', 'Ui.editarGrilla', 'es_ES', 'Editar grilla', NOW(), NOW(), 0),
    ('es-0ab196534a5fefa2', 'Ui.elegirCampo', 'es_ES', 'Elegir campo…', NOW(), NOW(), 0),
    ('es-061e698a7dedb305', 'Ui.elegirCampoORelacion', 'es_ES', 'Elegir campo o relación…', NOW(), NOW(), 0),
    ('es-d23d8003eefd071a', 'Ui.elegirRelacion', 'es_ES', 'Elegir relación…', NOW(), NOW(), 0),
    ('es-dffaebea8eb16f2d', 'Ui.entidadRelacionada', 'es_ES', 'Entidad relacionada', NOW(), NOW(), 0),
    ('es-b231537d8e9b3140', 'Ui.grillaAgregarFila', 'es_ES', 'Agregar fila', NOW(), NOW(), 0),
    ('es-b9394ce4ee399f0a', 'Ui.grillaAlgunasFilasNoSeGuardaron', 'es_ES', 'Algunas filas no se guardaron', NOW(), NOW(), 0),
    ('es-e8bf166a12f87f22', 'Ui.grillaCampoObligatorio', 'es_ES', 'Campo obligatorio', NOW(), NOW(), 0),
    ('es-16f14fffbe4d9e01', 'Ui.grillaConfirmarQuitar', 'es_ES', '¿Eliminar las filas marcadas al guardar?', NOW(), NOW(), 0),
    ('es-634f6a17f3a818ea', 'Ui.grillaEditable', 'es_ES', 'Grilla editable', NOW(), NOW(), 0),
    ('es-578d29eecb4a99de', 'Ui.grillaEditableAyuda', 'es_ES', 'Los registros hijos se editan directamente en una grilla, sin abrir cada uno. Qué columnas se editan lo decide cada campo.', NOW(), NOW(), 0),
    ('es-d29150993908a08a', 'Ui.grillaGuardado', 'es_ES', 'Cambios guardados', NOW(), NOW(), 0),
    ('es-aaf0bc80813da64c', 'Ui.grillaGuardarCambios', 'es_ES', 'Guardar cambios', NOW(), NOW(), 0),
    ('es-a17f115998ea8e27', 'Ui.grillaQuitarFila', 'es_ES', 'Quitar fila', NOW(), NOW(), 0),
    ('es-2d0f23bc09eb4b4f', 'Ui.grillaSinCambios', 'es_ES', 'No hay cambios por guardar', NOW(), NOW(), 0),
    ('es-e6008c0839cb6082', 'Ui.grillaValorNoValido', 'es_ES', 'Valor no válido', NOW(), NOW(), 0),
    ('es-42b7790fb26f136d', 'Ui.heredar', 'es_ES', 'Heredar', NOW(), NOW(), 0),
    ('es-00213f94d9468c67', 'Ui.heredarSinRegla', 'es_ES', 'Heredar (la entidad relacionada no tiene regla por defecto)', NOW(), NOW(), 0),
    ('es-9018ba90e13344d4', 'Ui.nombreDeLaRegla', 'es_ES', 'Nombre de la regla', NOW(), NOW(), 0),
    ('es-6be59b34789d1e8d', 'Ui.nuevaRegla', 'es_ES', 'Nueva regla', NOW(), NOW(), 0),
    ('es-6c586e0d3786c13d', 'Ui.porDefecto', 'es_ES', 'Por defecto', NOW(), NOW(), 0),
    ('es-321fa4301973749d', 'Ui.rechazaAlGuardar', 'es_ES', 'Rechaza al guardar', NOW(), NOW(), 0),
    ('es-59da6b08de386644', 'Ui.reglaDeSeleccion', 'es_ES', 'Regla de selección', NOW(), NOW(), 0),
    ('es-0192dcf73e7fda3c', 'Ui.reglaPorDefectoDeLaEntidad', 'es_ES', 'Regla por defecto: la heredan las relaciones hacia esta entidad', NOW(), NOW(), 0),
    ('es-86fa4dce962628e2', 'Ui.reglasDeSeleccion', 'es_ES', 'Reglas de selección', NOW(), NOW(), 0),
    ('es-f9dffa49e9d92d63', 'Ui.reglasDeSeleccionAyuda', 'es_ES', 'Una regla limita qué registros de esta entidad se pueden elegir al relacionarlos desde otro registro. No cambia lo que se ve en el listado ni los registros ya vinculados.', NOW(), NOW(), 0),
    ('es-99367331f6929d18', 'Ui.reglasPorRelacion', 'es_ES', 'Reglas por relación', NOW(), NOW(), 0),
    ('es-0d4a19f597a0ad43', 'Ui.reglasPorRelacionAyuda', 'es_ES', 'Elige qué regla de selección limita los registros que se pueden elegir en cada relación. Las reglas pertenecen a la entidad que se elige (la de la columna «Entidad relacionada»). Los registros ya vinculados no se modifican.', NOW(), NOW(), 0),
    ('es-e6bf1c4f749aedf5', 'Ui.relacion', 'es_ES', 'Relación', NOW(), NOW(), 0),
    ('es-9abca83ac9538273', 'Ui.schema.layoutSelectionRelations', 'es_ES', 'Reglas por relación (vista Padre)', NOW(), NOW(), 0),
    ('es-3bd9ff6604f420ab', 'Ui.schema.layoutSelectionRules', 'es_ES', 'Reglas de selección', NOW(), NOW(), 0),
    ('es-98cbb457538ec277', 'Ui.selAgregarCondicion', 'es_ES', 'Agregar condición', NOW(), NOW(), 0),
    ('es-6134430659cebbd4', 'Ui.selAgregarGrupo', 'es_ES', 'Agregar grupo', NOW(), NOW(), 0),
    ('es-ded6687703dfef8b', 'Ui.selAlguna', 'es_ES', 'Alguna condición (O)', NOW(), NOW(), 0),
    ('es-6a49da502ceb3494', 'Ui.selElegirCampo', 'es_ES', 'Elegir campo…', NOW(), NOW(), 0),
    ('es-7acfa07dedf4b987', 'Ui.selO', 'es_ES', 'o', NOW(), NOW(), 0),
    ('es-4089cddafe7d1f08', 'Ui.selOpEmpty', 'es_ES', 'está vacío', NOW(), NOW(), 0),
    ('es-6885712bab99e57e', 'Ui.selOpEquals', 'es_ES', 'es igual a', NOW(), NOW(), 0),
    ('es-34fbedc547eb8c73', 'Ui.selOpGreaterThan', 'es_ES', 'es mayor que', NOW(), NOW(), 0),
    ('es-5831da0fa3a3bc18', 'Ui.selOpIn', 'es_ES', 'es uno de', NOW(), NOW(), 0),
    ('es-636f4246f6d90700', 'Ui.selOpLessThan', 'es_ES', 'es menor que', NOW(), NOW(), 0),
    ('es-ea732c7522418364', 'Ui.selOpNotEmpty', 'es_ES', 'no está vacío', NOW(), NOW(), 0),
    ('es-18a43c33dfbd816b', 'Ui.selOpNotEquals', 'es_ES', 'es distinto de', NOW(), NOW(), 0),
    ('es-97e1658d10bf4da6', 'Ui.selOpNotIn', 'es_ES', 'no es ninguno de', NOW(), NOW(), 0),
    ('es-381095f492a0df41', 'Ui.selQuitar', 'es_ES', 'Quitar', NOW(), NOW(), 0),
    ('es-62a036cc09c6d0f6', 'Ui.selSinCondiciones', 'es_ES', 'Sin condiciones todavía.', NOW(), NOW(), 0),
    ('es-78d61e4c84d56af6', 'Ui.selTodas', 'es_ES', 'Todas las condiciones (Y)', NOW(), NOW(), 0),
    ('es-c2be6d7b18470ef5', 'Ui.selValoresSeparados', 'es_ES', 'Separa los valores con coma', NOW(), NOW(), 0),
    ('es-7e5a115215f9cb90', 'Ui.selY', 'es_ES', 'y', NOW(), NOW(), 0),
    ('es-5ee4ec32928352ad', 'Ui.sinRegla', 'es_ES', 'Sin regla', NOW(), NOW(), 0),
    ('es-10344d95c0eda0dd', 'Ui.sinReglasDeSeleccion', 'es_ES', 'Todavía no hay reglas para esta entidad.', NOW(), NOW(), 0),
    ('es-c4ddd5e75494e364', 'Ui.sinRelacionesParaElegir', 'es_ES', 'Esta entidad no tiene relaciones en las que se elija un registro de otra entidad.', NOW(), NOW(), 0),
    ('es-9c36a3973064fbcc', 'Ui.tambienRechazarAlGuardar', 'es_ES', 'También rechazar al guardar (API, importación CSV)', NOW(), NOW(), 0);

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label, created_at, modified_at, deleted) VALUES
    ('es-07e7b1f7d20a0c49', 'Ui.presentacion', 'es_ES', 'Presentación', NOW(), NOW(), 0),
    ('es-95846952861d9d67', 'Ui.casilla', 'es_ES', 'Casilla', NOW(), NOW(), 0),
    ('es-61cb4601fc5c4069', 'Ui.iconoEstrella', 'es_ES', 'Icono: estrella', NOW(), NOW(), 0),
    ('es-4e29a753825d43d2', 'Ui.iconoCorazon', 'es_ES', 'Icono: corazón', NOW(), NOW(), 0),
    ('es-088301f7d9fcb7c2', 'Ui.iconoBandera', 'es_ES', 'Icono: bandera', NOW(), NOW(), 0),
    ('es-b397645431c936d6', 'Ui.iconoMarcador', 'es_ES', 'Icono: marcador', NOW(), NOW(), 0),
    ('en-07e7b1f7d20a0c49', 'Ui.presentacion', 'en_US', 'Display', NOW(), NOW(), 0),
    ('en-95846952861d9d67', 'Ui.casilla', 'en_US', 'Checkbox', NOW(), NOW(), 0),
    ('en-61cb4601fc5c4069', 'Ui.iconoEstrella', 'en_US', 'Icon: star', NOW(), NOW(), 0),
    ('en-4e29a753825d43d2', 'Ui.iconoCorazon', 'en_US', 'Icon: heart', NOW(), NOW(), 0),
    ('en-088301f7d9fcb7c2', 'Ui.iconoBandera', 'en_US', 'Icon: flag', NOW(), NOW(), 0),
    ('en-b397645431c936d6', 'Ui.iconoMarcador', 'en_US', 'Icon: bookmark', NOW(), NOW(), 0);

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label, created_at, modified_at, deleted) VALUES
    ('es-386040f164c10277', 'Ui.noSePudoCambiar', 'es_ES', 'No se pudo cambiar el valor.', NOW(), NOW(), 0),
    ('en-386040f164c10277', 'Ui.noSePudoCambiar', 'en_US', 'The value could not be changed.', NOW(), NOW(), 0);

-- Nombres en espanol de equipos, roles, etiquetas y monedas.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('es-ac848fa228f49ba2', 'Team', 'es_ES', 'Equipo'),
    ('es-6da9d900f53a7879', 'Team.plural', 'es_ES', 'Equipos'),
    ('es-24564f041bf07d8d', 'Team.name', 'es_ES', 'Nombre'),
    ('es-e4454222424dea92', 'Team.description', 'es_ES', 'Descripción'),
    ('es-572d633840b6d029', 'Team.createdAt', 'es_ES', 'Creado el'),
    ('es-1c34b308ba1acb62', 'Team.modifiedAt', 'es_ES', 'Modificado el'),
    ('es-f981571ef6c1e5b2', 'Team.users', 'es_ES', 'Usuarios'),
    ('es-bbbabdbe1b262f75', 'Role', 'es_ES', 'Rol'),
    ('es-cc47c96b9133cb62', 'Role.name', 'es_ES', 'Nombre'),
    ('es-8aab8edd5deb56cd', 'Role.description', 'es_ES', 'Descripción'),
    ('es-aae43274498460c0', 'Role.isSynthetic', 'es_ES', 'Sintético'),
    ('es-58934ff43894c428', 'Role.grantsFullEntityAccess', 'es_ES', 'Otorga acceso completo a todas las entidades'),
    ('es-6fa34c1b5cd9a30e', 'Role.createdAt', 'es_ES', 'Creado el'),
    ('es-fe86267010853fe3', 'Role.modifiedAt', 'es_ES', 'Modificado el'),
    ('es-cad176cb0c340c8b', 'Role.users', 'es_ES', 'Usuarios'),
    ('es-b021df6aac4654c4', 'Label', 'es_ES', 'Etiqueta'),
    ('es-a3fe4f70cc032419', 'Label.labelKey', 'es_ES', 'Clave'),
    ('es-2c8fca833d767d5e', 'Label.locale', 'es_ES', 'Idioma'),
    ('es-8d20a2c81dbffa54', 'Label.label', 'es_ES', 'Texto'),
    ('es-1c0210b2e5cd860f', 'Label.createdAt', 'es_ES', 'Creado el'),
    ('es-d16bebceefc4af2b', 'Label.modifiedAt', 'es_ES', 'Modificado el'),
    ('es-fb7dddaaa775c082', 'Moneda', 'es_ES', 'Moneda'),
    ('es-c14babc18d92319c', 'Moneda.plural', 'es_ES', 'Monedas'),
    ('es-86fe67a290ec0dee', 'Moneda.name', 'es_ES', 'Nombre'),
    ('es-daeafada69560ed7', 'Moneda.detail', 'es_ES', 'Detalle'),
    ('es-f6c148988a11a880', 'Moneda.codigo', 'es_ES', 'Código'),
    ('es-e898f7162c44a007', 'Moneda.tasaConversion', 'es_ES', 'Tasa de conversión');

-- Nombres en ingles de los campos del sistema.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-a29dc0bea55560e1', 'Ui.campoUsuarioAsignado', 'en_US', 'Assigned user'),
    ('en-20bdd8d53c537b4b', 'Ui.campoCreadoEl', 'en_US', 'Created at'),
    ('en-8bc79c766c112ef1', 'Ui.campoModificadoEl', 'en_US', 'Modified at'),
    ('en-e316caa4df19a9fe', 'Ui.campoCreadoPor', 'en_US', 'Created by'),
    ('en-9a1d0d9fead01c7b', 'Ui.campoModificadoPor', 'en_US', 'Modified by');

-- Nombres en espanol de la entidad Parameter.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('es-83f499a540b13230', 'Parameter', 'es_ES', 'Parámetro'),
    ('es-70494f31aae38510', 'Parameter.plural', 'es_ES', 'Parámetros'),
    ('es-4732f45d7e130590', 'Parameter.name', 'es_ES', 'Nombre'),
    ('es-9be87c3946b88393', 'Parameter.detail', 'es_ES', 'Detalle'),
    ('es-b7b79e02cc4bd547', 'Parameter.code', 'es_ES', 'Código'),
    ('es-a86dfaf72fce349e', 'Parameter.value', 'es_ES', 'Valor');

-- Seccion de tareas en la vista de un registro.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('es-ui-nueva-tarea', 'Ui.nuevaTarea', 'es_ES', 'Nueva tarea'),
    ('en-ui-nueva-tarea', 'Ui.nuevaTarea', 'en_US', 'New task'),
    ('es-ui-sin-tareas', 'Ui.sinTareasTodavia', 'es_ES', 'Sin tareas todavía.'),
    ('en-ui-sin-tareas', 'Ui.sinTareasTodavia', 'en_US', 'No tasks yet.');

-- Boton Completar de las tareas.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('lbl-tsk-qa-es', 'Task.quickActions', 'es_ES', 'Acciones rápidas'),
    ('lbl-tsk-qa-en', 'Task.quickActions', 'en_US', 'Quick actions');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-603642b043ebed99', 'Ui.periodoHoy', 'en_US', 'Today'),
    ('en-26900d5753c603d9', 'Ui.periodoAyer', 'en_US', 'Yesterday'),
    ('en-d2844f7268ef4aa8', 'Ui.periodoManana', 'en_US', 'Tomorrow'),
    ('en-80aa00315ef55997', 'Ui.periodoEstaSemana', 'en_US', 'This week'),
    ('en-0283e78851942708', 'Ui.periodoEsteMes', 'en_US', 'This month'),
    ('en-605d02d55ef3bf0a', 'Ui.periodoEsteAno', 'en_US', 'This year'),
    ('en-a73b658e553fd039', 'Ui.periodoAntesDeHoy', 'en_US', 'Before today'),
    ('en-8e79b1a0ff1e298d', 'Ui.periodoDespuesDeHoy', 'en_US', 'After today');

-- Cerrar sesiones de un usuario.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-ses-cerrar', 'Ui.cerrarSesiones', 'en_US', 'Close sessions'),
    ('en-ses-confirmar', 'Ui.confirmarCerrarSesiones', 'en_US', 'Close all sessions of this person?'),
    ('en-ses-cerradas', 'Ui.sesionesCerradas', 'en_US', 'Sessions closed. The person will have to sign in again.');

-- Recuperacion de contrasena
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('es-29f1eb866ee34d52', 'Ui.olvidasteTuContrasena', 'es_ES', '¿Olvidaste tu contraseña?'),
    ('en-29f1eb866ee34d52', 'Ui.olvidasteTuContrasena', 'en_US', 'Forgot your password?'),
    ('es-fbb353da26a7b5e8', 'Ui.recuperarContrasena', 'es_ES', 'Recuperar contraseña'),
    ('en-fbb353da26a7b5e8', 'Ui.recuperarContrasena', 'en_US', 'Recover password'),
    ('es-91aa0346c28b29d7', 'Ui.recuperarContrasenaEnviado', 'es_ES', 'Si el correo tiene una cuenta, te enviamos un enlace para cambiar la contraseña.'),
    ('en-91aa0346c28b29d7', 'Ui.recuperarContrasenaEnviado', 'en_US', 'If that address has an account, we sent it a link to change the password.'),
    ('es-1edc73561d5dd5e4', 'Ui.recuperarContrasenaAsunto', 'es_ES', 'Cambia tu contraseña'),
    ('en-1edc73561d5dd5e4', 'Ui.recuperarContrasenaAsunto', 'en_US', 'Change your password'),
    ('es-8a94876557c9fb20', 'Ui.recuperarContrasenaTexto', 'es_ES', 'Para elegir una contraseña nueva abre este enlace. Vale por una hora. Si no lo pediste, ignora este correo.'),
    ('en-8a94876557c9fb20', 'Ui.recuperarContrasenaTexto', 'en_US', 'Open this link to choose a new password. It works for one hour. If you did not ask for it, ignore this message.'),
    ('es-61995502ab1bc202', 'Ui.enviarEnlace', 'es_ES', 'Enviar enlace'),
    ('en-61995502ab1bc202', 'Ui.enviarEnlace', 'en_US', 'Send link'),
    ('es-2780fe89a3582c06', 'Ui.volverAlInicioDeSesion', 'es_ES', 'Volver al inicio de sesión'),
    ('en-2780fe89a3582c06', 'Ui.volverAlInicioDeSesion', 'en_US', 'Back to log in'),
    ('es-31f7d5f2bf80b529', 'Ui.contrasenaNueva', 'es_ES', 'Contraseña nueva'),
    ('en-31f7d5f2bf80b529', 'Ui.contrasenaNueva', 'en_US', 'New password'),
    ('es-31896c24bf582dfc', 'Ui.contrasenaCambiada', 'es_ES', 'Tu contraseña quedó cambiada.'),
    ('en-31896c24bf582dfc', 'Ui.contrasenaCambiada', 'en_US', 'Your password was changed.'),
    ('es-eae21d98802dcfeb', 'Ui.enlaceVencido', 'es_ES', 'El enlace ya se usó o venció. Pide uno nuevo.'),
    ('en-eae21d98802dcfeb', 'Ui.enlaceVencido', 'en_US', 'The link was already used or expired. Ask for a new one.'),
    ('es-ea92a6ce71c94bbc', 'Ui.pedirOtroEnlace', 'es_ES', 'Pedir otro enlace'),
    ('en-ea92a6ce71c94bbc', 'Ui.pedirOtroEnlace', 'en_US', 'Ask for another link'),
    ('es-c3440c643b26fb3f', 'Ui.contrasenasDistintas', 'es_ES', 'Las contraseñas no coinciden.'),
    ('en-c3440c643b26fb3f', 'Ui.contrasenasDistintas', 'en_US', 'The passwords do not match.'),
    ('es-7b08b94f7f010e5a', 'Ui.contrasenaLargo', 'es_ES', 'La contraseña debe tener entre 8 y 72 caracteres.'),
    ('en-7b08b94f7f010e5a', 'Ui.contrasenaLargo', 'en_US', 'The password needs 8 to 72 characters.'),
    ('es-cb18cc9c5922d0c2', 'Ui.repiteContrasena', 'es_ES', 'Repite la contraseña'),
    ('en-cb18cc9c5922d0c2', 'Ui.repiteContrasena', 'en_US', 'Repeat the password');
