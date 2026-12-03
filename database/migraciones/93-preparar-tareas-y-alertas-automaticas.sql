-- 93 · Preparar xPlaya para tareas y alertas automáticas
-- Ver docs/93-preparar-tareas-y-alertas-automaticas.md para el detalle. Este
-- archivo es el SQL exacto para traer una base YA EXISTENTE al dia -
-- database/schema.sql y database/seed_demo.sql ya reflejan la forma final
-- para una instalacion nueva.
--
-- 1. Crea la entidad Parameter (seccion 5f de schema.sql): los valores que
--    una regla lee con lookup().
-- 2. Agrega a Task los campos caseCode, actions (paleta de botones) y response,
--    con el catalogo de acciones por defecto, y la columna
--    field_definition.actions_target que marca una paleta.
--
-- Si en tu base Task YA tiene una fila en xplaya_entity_definition (porque la
-- abriste a personalizacion antes), omite el INSERT de 'ed-task' y usa su id
-- en las filas de xplaya_field_definition.
--
-- Idempotencia: NO - un CREATE TABLE/INSERT falla si la tabla/fila ya
-- existe. Correr una sola vez por base.
--
-- Reemplazar el prefijo de tabla `xplaya_` si tu instalacion usa otro
-- (TableNaming::physical(), instruccion 12).

CREATE TABLE xplaya_parameter (
    id               VARCHAR(24)   NOT NULL,
    name             VARCHAR(255)  NULL,
    detail           TEXT          NULL,
    code             VARCHAR(255)  NULL,
    value            VARCHAR(255)  NULL,
    created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_by_id    VARCHAR(24)   NULL,
    modified_by_id   VARCHAR(24)   NULL,
    deleted          TINYINT(1)    NOT NULL DEFAULT 0,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO xplaya_entity_type (name, is_custom) VALUES ('Parameter', 1);

INSERT INTO xplaya_entity_definition
    (id, name, table_name, supports_own_scope, supports_team_scope, is_customizable, edit_by_default, is_ready, created_at, modified_at, deleted)
VALUES
    ('ed-parameter', 'Parameter', 'parameter', 0, 0, 1, 1, 1, NOW(), NOW(), 0);

INSERT IGNORE INTO xplaya_field_definition
    (id, entity_definition_id, logical_name, column_name, field_type, format, nullable, default_value, required, required_default, is_personal_data, is_ready, deprecated, created_at, modified_at, deleted)
VALUES
    ('fd-parameter-name',   'ed-parameter', 'name',   'name',   'string', NULL, 1, NULL, 0, NULL, 0, 1, 0, NOW(), NOW(), 0),
    ('fd-parameter-detail', 'ed-parameter', 'detail', 'detail', 'text',   NULL, 1, NULL, 0, NULL, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 1 SECOND), DATE_ADD(NOW(), INTERVAL 1 SECOND), 0),
    ('fd-parameter-code',  'ed-parameter', 'code',  'code',  'string', NULL, 1, NULL, 0, NULL, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 2 SECOND), DATE_ADD(NOW(), INTERVAL 2 SECOND), 0),
    ('fd-parameter-value',  'ed-parameter', 'value',  'value',  'string', NULL, 1, NULL, 0, NULL, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 3 SECOND), DATE_ADD(NOW(), INTERVAL 3 SECOND), 0);

INSERT IGNORE INTO xplaya_entity_list_layout (entity_name, columns, created_at, modified_at) VALUES
    ('Parameter', '["name","code","value"]', NOW(), NOW());

-- Permisos para el rol con grants_full_entity_access=1 (ajusta 'role-admin'
-- si en tu base tiene otro id).
INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level, created_at, modified_at, deleted)
VALUES
    ('role-admin', 'Parameter', 'create', 'all', NOW(), NOW(), 0),
    ('role-admin', 'Parameter', 'read',   'all', NOW(), NOW(), 0),
    ('role-admin', 'Parameter', 'edit',   'all', NOW(), NOW(), 0),
    ('role-admin', 'Parameter', 'delete', 'all', NOW(), NOW(), 0);

-- ------------------------------------------------------------
-- Campos de tareas automaticas en Task
-- ------------------------------------------------------------
ALTER TABLE xplaya_field_definition ADD COLUMN actions_target VARCHAR(60) NULL AFTER read_only;

ALTER TABLE xplaya_task
    ADD COLUMN case_code VARCHAR(100) NULL AFTER parent_id,
    ADD COLUMN actions   VARCHAR(255) NULL AFTER case_code,
    ADD COLUMN response  VARCHAR(100) NULL AFTER actions;

INSERT INTO xplaya_entity_definition
    (id, name, table_name, supports_own_scope, supports_team_scope, is_customizable, edit_by_default, is_ready, created_at, modified_at, deleted)
VALUES
    ('ed-task', 'Task', 'task', 1, 1, 1, 0, 1, NOW(), NOW(), 0);

INSERT IGNORE INTO xplaya_field_definition
    (id, entity_definition_id, logical_name, column_name, field_type, format, nullable, default_value, required, required_default, is_personal_data, is_ready, deprecated, actions_target, created_at, modified_at, deleted)
VALUES
    ('fd-task-case-code',      'ed-task', 'caseCode', 'case_code',      'string', NULL, 1, NULL, 0, NULL, 0, 1, 0, NULL,        NOW(), NOW(), 0),
    ('fd-task-actions',  'ed-task', 'actions',  'actions',  'enum',   NULL, 1, NULL, 0, NULL, 0, 1, 0, 'response', DATE_ADD(NOW(), INTERVAL 1 SECOND), DATE_ADD(NOW(), INTERVAL 1 SECOND), 0),
    ('fd-task-response', 'ed-task', 'response', 'response', 'string', NULL, 1, NULL, 0, NULL, 0, 1, 0, NULL,        DATE_ADD(NOW(), INTERVAL 2 SECOND), DATE_ADD(NOW(), INTERVAL 2 SECOND), 0);

INSERT IGNORE INTO xplaya_field_enum_value
    (id, field_definition_id, value, label, color, sort_order, created_at, modified_at, deleted)
VALUES
    ('fev-task-approve',   'fd-task-actions', 'approve',   'Aprobar',   '#2fb344', 1, NOW(), NOW(), 0),
    ('fev-task-reject',  'fd-task-actions', 'reject',  'Rechazar',  '#d63939', 2, NOW(), NOW(), 0),
    ('fev-task-acknowledge',  'fd-task-actions', 'acknowledge',  'Enterado',  '#4299e1', 3, NOW(), NOW(), 0),
    ('fev-task-execute',  'fd-task-actions', 'execute',  'Ejecutar',  '#f59f00', 4, NOW(), NOW(), 0);
