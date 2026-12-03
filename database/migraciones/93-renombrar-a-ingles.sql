-- 93 · Renombrar a ingles lo sembrado por la migracion 93 original
-- Ver docs/93-preparar-tareas-y-alertas-automaticas.md ("Nombres en ingles").
-- SOLO para una base que YA corrio la primera version de
-- 93-preparar-tareas-y-alertas-automaticas.sql (con nombres en espanol). Una base
-- nueva, o una que aun no corrio el 93, usa schema.sql / el 93 ya corregido.
--
-- Idempotencia: NO - los RENAME/ALTER fallan si se corren dos veces. Correr una
-- sola vez por base. Si ya existen filas de Parametro/Task con datos, se
-- conservan (solo cambian los nombres). Las reglas de automatizacion guardadas
-- que mencionen caso/acciones/respuesta o los valores aprobar/rechazar hay que
-- reescribirlas a mano.
--
-- Reemplazar el prefijo de tabla `xplaya_` si tu instalacion usa otro.

-- Parametro -> Parameter
RENAME TABLE xplaya_parametro TO xplaya_parameter;
ALTER TABLE xplaya_parameter
    CHANGE COLUMN clave code VARCHAR(255) NULL,
    CHANGE COLUMN valor value VARCHAR(255) NULL;

UPDATE xplaya_entity_type SET name = 'Parameter' WHERE name = 'Parametro';
UPDATE xplaya_entity_definition SET id = 'ed-parameter', name = 'Parameter', table_name = 'parameter' WHERE name = 'Parametro';
UPDATE xplaya_field_definition SET entity_definition_id = 'ed-parameter' WHERE entity_definition_id = 'ed-parametro';
UPDATE xplaya_field_definition SET id = 'fd-par-code', logical_name = 'code', column_name = 'code' WHERE id = 'fd-par-clave';
UPDATE xplaya_field_definition SET id = 'fd-par-value', logical_name = 'value', column_name = 'value' WHERE id = 'fd-par-valor';
UPDATE xplaya_entity_list_layout SET entity_name = 'Parameter', columns = '["name","code","value"]' WHERE entity_name = 'Parametro';
UPDATE xplaya_role_permission SET entity_type = 'Parameter' WHERE entity_type = 'Parametro';

-- Task: caso / acciones / respuesta
ALTER TABLE xplaya_task
    CHANGE COLUMN caso case_code VARCHAR(100) NULL,
    CHANGE COLUMN acciones actions VARCHAR(255) NULL,
    CHANGE COLUMN respuesta response VARCHAR(100) NULL;

UPDATE xplaya_field_definition SET id = 'fd-task-case-code', logical_name = 'caseCode', column_name = 'case_code' WHERE id = 'fd-task-caso';
UPDATE xplaya_field_definition SET id = 'fd-task-actions', logical_name = 'actions', column_name = 'actions', actions_target = 'response' WHERE id = 'fd-task-acciones';
UPDATE xplaya_field_definition SET id = 'fd-task-response', logical_name = 'response', column_name = 'response' WHERE id = 'fd-task-respuesta';
UPDATE xplaya_field_enum_value SET field_definition_id = 'fd-task-actions' WHERE field_definition_id = 'fd-task-acciones';
UPDATE xplaya_field_enum_value SET id = 'fev-task-approve', value = 'approve' WHERE id = 'fev-task-aprobar';
UPDATE xplaya_field_enum_value SET id = 'fev-task-reject', value = 'reject' WHERE id = 'fev-task-rechazar';
UPDATE xplaya_field_enum_value SET id = 'fev-task-acknowledge', value = 'acknowledge' WHERE id = 'fev-task-enterado';
UPDATE xplaya_field_enum_value SET id = 'fev-task-execute', value = 'execute' WHERE id = 'fev-task-ejecutar';

-- Valores ya guardados en Task
UPDATE xplaya_task SET response = CASE response WHEN 'aprobar' THEN 'approve' WHEN 'rechazar' THEN 'reject' WHEN 'enterado' THEN 'acknowledge' WHEN 'ejecutar' THEN 'execute' ELSE response END;
UPDATE xplaya_task SET actions = REPLACE(REPLACE(REPLACE(REPLACE(actions, 'aprobar', 'approve'), 'rechazar', 'reject'), 'enterado', 'acknowledge'), 'ejecutar', 'execute');
