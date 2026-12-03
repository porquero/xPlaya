-- 93 · Preparar xPlaya para tareas y alertas automáticas
-- Ver docs/93-preparar-tareas-y-alertas-automaticas.md para el detalle. Este
-- archivo es el SQL exacto para traer una base YA EXISTENTE al dia -
-- database/schema.sql y database/seed_demo.sql ya reflejan la forma final
-- para una instalacion nueva.
--
-- 1. Crea la entidad Parametro (seccion 5f de schema.sql): los valores que
--    una regla lee con lookup().
-- 2. Agrega a Task los campos caso, acciones (paleta de botones) y respuesta,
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

CREATE TABLE xplaya_parametro (
    id               VARCHAR(24)   NOT NULL,
    name             VARCHAR(255)  NULL,
    detail           TEXT          NULL,
    clave            VARCHAR(255)  NULL,
    valor            VARCHAR(255)  NULL,
    created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_by_id    VARCHAR(24)   NULL,
    modified_by_id   VARCHAR(24)   NULL,
    deleted          TINYINT(1)    NOT NULL DEFAULT 0,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO xplaya_entity_type (name, is_custom) VALUES ('Parametro', 1);

INSERT INTO xplaya_entity_definition
    (id, name, table_name, supports_own_scope, supports_team_scope, is_customizable, edit_by_default, is_ready, created_at, modified_at, deleted)
VALUES
    ('ed-parametro', 'Parametro', 'parametro', 0, 0, 1, 1, 1, NOW(), NOW(), 0);

INSERT INTO xplaya_field_definition
    (id, entity_definition_id, logical_name, column_name, field_type, format, nullable, default_value, required, required_default, is_personal_data, is_ready, deprecated, created_at, modified_at, deleted)
VALUES
    ('fd-par-name',   'ed-parametro', 'name',   'name',   'string', NULL, 1, NULL, 0, NULL, 0, 1, 0, NOW(), NOW(), 0),
    ('fd-par-detail', 'ed-parametro', 'detail', 'detail', 'text',   NULL, 1, NULL, 0, NULL, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 1 SECOND), DATE_ADD(NOW(), INTERVAL 1 SECOND), 0),
    ('fd-par-clave',  'ed-parametro', 'clave',  'clave',  'string', NULL, 1, NULL, 0, NULL, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 2 SECOND), DATE_ADD(NOW(), INTERVAL 2 SECOND), 0),
    ('fd-par-valor',  'ed-parametro', 'valor',  'valor',  'string', NULL, 1, NULL, 0, NULL, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 3 SECOND), DATE_ADD(NOW(), INTERVAL 3 SECOND), 0);

INSERT INTO xplaya_entity_list_layout (entity_name, columns, created_at, modified_at) VALUES
    ('Parametro', '["name","clave","valor"]', NOW(), NOW());

-- Permisos para el rol con grants_full_entity_access=1 (ajusta 'role-admin'
-- si en tu base tiene otro id).
INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level, created_at, modified_at, deleted)
VALUES
    ('role-admin', 'Parametro', 'create', 'all', NOW(), NOW(), 0),
    ('role-admin', 'Parametro', 'read',   'all', NOW(), NOW(), 0),
    ('role-admin', 'Parametro', 'edit',   'all', NOW(), NOW(), 0),
    ('role-admin', 'Parametro', 'delete', 'all', NOW(), NOW(), 0);

-- ------------------------------------------------------------
-- Campos de tareas automaticas en Task
-- ------------------------------------------------------------
ALTER TABLE xplaya_field_definition ADD COLUMN actions_target VARCHAR(60) NULL AFTER read_only;

ALTER TABLE xplaya_task
    ADD COLUMN caso      VARCHAR(100) NULL AFTER parent_id,
    ADD COLUMN acciones  VARCHAR(255) NULL AFTER caso,
    ADD COLUMN respuesta VARCHAR(100) NULL AFTER acciones;

INSERT INTO xplaya_entity_definition
    (id, name, table_name, supports_own_scope, supports_team_scope, is_customizable, edit_by_default, is_ready, created_at, modified_at, deleted)
VALUES
    ('ed-task', 'Task', 'task', 1, 1, 1, 0, 1, NOW(), NOW(), 0);

INSERT INTO xplaya_field_definition
    (id, entity_definition_id, logical_name, column_name, field_type, format, nullable, default_value, required, required_default, is_personal_data, is_ready, deprecated, actions_target, created_at, modified_at, deleted)
VALUES
    ('fd-task-caso',      'ed-task', 'caso',      'caso',      'string', NULL, 1, NULL, 0, NULL, 0, 1, 0, NULL,        NOW(), NOW(), 0),
    ('fd-task-acciones',  'ed-task', 'acciones',  'acciones',  'enum',   NULL, 1, NULL, 0, NULL, 0, 1, 0, 'respuesta', DATE_ADD(NOW(), INTERVAL 1 SECOND), DATE_ADD(NOW(), INTERVAL 1 SECOND), 0),
    ('fd-task-respuesta', 'ed-task', 'respuesta', 'respuesta', 'string', NULL, 1, NULL, 0, NULL, 0, 1, 0, NULL,        DATE_ADD(NOW(), INTERVAL 2 SECOND), DATE_ADD(NOW(), INTERVAL 2 SECOND), 0);

INSERT INTO xplaya_field_enum_value
    (id, field_definition_id, value, label, color, sort_order, created_at, modified_at, deleted)
VALUES
    ('fev-task-aprobar',   'fd-task-acciones', 'aprobar',   'Aprobar',   '#2fb344', 1, NOW(), NOW(), 0),
    ('fev-task-rechazar',  'fd-task-acciones', 'rechazar',  'Rechazar',  '#d63939', 2, NOW(), NOW(), 0),
    ('fev-task-enterado',  'fd-task-acciones', 'enterado',  'Enterado',  '#4299e1', 3, NOW(), NOW(), 0),
    ('fev-task-ejecutar',  'fd-task-acciones', 'ejecutar',  'Ejecutar',  '#f59f00', 4, NOW(), NOW(), 0);
