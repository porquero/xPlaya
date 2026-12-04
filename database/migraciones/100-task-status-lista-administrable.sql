-- 100 · El estado de una tarea (Task.status) pasa a ser una lista administrable
-- Ver docs/100-task-status-lista-administrable.md. Este archivo es el SQL
-- exacto para traer una base YA EXISTENTE al dia - database/schema.sql ya
-- refleja la forma final para una instalacion nueva.
--
-- 1. La columna deja de ser un ENUM nativo de MariaDB (que solo admite sus 4
--    valores) y pasa a VARCHAR, como cualquier campo Lista.
-- 2. Se registra el campo y su catalogo de valores, para editarlos desde
--    "Valores" en /admin/schema/entities/Task.
--
-- Requiere que Task ya tenga fila en xplaya_entity_definition ('ed-task',
-- migracion 93). Si en tu base tiene otro id, reemplazalo en las filas de
-- xplaya_field_definition.
--
-- Idempotencia: NO - el INSERT falla si las filas ya existen. Correr una
-- sola vez por base.
--
-- Reemplazar el prefijo de tabla `xplaya_` si tu instalacion usa otro
-- (TableNaming::physical(), instruccion 12).

ALTER TABLE xplaya_task
    MODIFY COLUMN status VARCHAR(100) NOT NULL DEFAULT 'not_started';

INSERT INTO xplaya_field_definition
    (id, entity_definition_id, logical_name, column_name, field_type, format, nullable, default_value, required, required_default, is_personal_data, is_ready, deprecated, actions_target, created_at, modified_at, deleted)
VALUES
    ('fd-task-status', 'ed-task', 'status', 'status', 'enum', NULL, 0, 'not_started', 0, NULL, 0, 1, 0, NULL, NOW(), NOW(), 0);

INSERT INTO xplaya_field_enum_value
    (id, field_definition_id, value, label, color, sort_order, created_at, modified_at, deleted)
VALUES
    ('fev-task-st-not-started', 'fd-task-status', 'not_started', 'Sin iniciar', '#667382', 1, NOW(), NOW(), 0),
    ('fev-task-st-in-progress', 'fd-task-status', 'in_progress', 'En curso',    '#4299e1', 2, NOW(), NOW(), 0),
    ('fev-task-st-completed',   'fd-task-status', 'completed',   'Completada',  '#2fb344', 3, NOW(), NOW(), 0),
    ('fev-task-st-deferred',    'fd-task-status', 'deferred',    'Pospuesta',   '#f59f00', 4, NOW(), NOW(), 0);
