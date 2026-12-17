-- 130 - Task con el formato de un campo administrable: el estado como lista con sus
-- valores y las etiquetas en español de sus campos.
--
-- Repara las bases donde la migracion 100 quedo sin correr (por ejemplo las
-- marcadas como al dia con --baseline): el estado seguia siendo un ENUM nativo,
-- sin valores en "Valores", y el formulario mostraba "Name", "Parent id".
-- Repetible: MODIFY COLUMN no cambia nada si ya esta aplicado e INSERT IGNORE no
-- duplica ni pisa lo que un administrador haya editado. Requiere que Task ya
-- tenga fila 'ed-task' en xplaya_entity_definition. Reemplazar el prefijo
-- xplaya_ si tu instalacion usa otro.

ALTER TABLE xplaya_task
    MODIFY COLUMN status VARCHAR(100) NOT NULL DEFAULT 'not_started';

INSERT IGNORE INTO xplaya_field_definition
    (id, entity_definition_id, logical_name, column_name, field_type, format, nullable, default_value, required, required_default, is_personal_data, is_ready, deprecated, actions_target, created_at, modified_at, deleted)
VALUES
    ('fd-task-status', 'ed-task', 'status', 'status', 'enum', NULL, 0, 'not_started', 0, NULL, 0, 1, 0, NULL, NOW(), NOW(), 0);

INSERT IGNORE INTO xplaya_field_enum_value
    (id, field_definition_id, value, label, color, sort_order, created_at, modified_at, deleted)
VALUES
    ('fev-task-st-not-started', 'fd-task-status', 'not_started', 'Sin iniciar', '#667382', 1, NOW(), NOW(), 0),
    ('fev-task-st-in-progress', 'fd-task-status', 'in_progress', 'En curso',    '#4299e1', 2, NOW(), NOW(), 0),
    ('fev-task-st-completed',   'fd-task-status', 'completed',   'Completada',  '#2fb344', 3, NOW(), NOW(), 0),
    ('fev-task-st-deferred',    'fd-task-status', 'deferred',    'Pospuesta',   '#f59f00', 4, NOW(), NOW(), 0);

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
    ('lbl-tsk-act-es', 'Task.actions', 'es_ES', 'Acciones'),
    ('lbl-tsk-resp-es', 'Task.response', 'es_ES', 'Respuesta'),
    ('lbl-tsk-asg-es', 'Task.assignedUserId', 'es_ES', 'Usuario asignado'),
    ('lbl-tsk-cat-es', 'Task.createdAt', 'es_ES', 'Fecha de creación'),
    ('lbl-tsk-mat-es', 'Task.modifiedAt', 'es_ES', 'Fecha de modificación'),
    ('lbl-tsk-cby-es', 'Task.createdById', 'es_ES', 'Creado por'),
    ('lbl-tsk-mby-es', 'Task.modifiedById', 'es_ES', 'Modificado por');
