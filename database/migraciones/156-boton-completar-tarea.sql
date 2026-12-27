-- 156 - Boton de accion base de las tareas: "Completada". Agrega a Task el campo
-- de botones quickActions, las tres reglas que lo ofrecen, completan la tarea y
-- lo retiran, y lo pone en las tareas pendientes que ya existen (lo responden la
-- persona asignada, quien la creo y los administradores).
-- No es idempotente: el ALTER TABLE falla si la columna ya existe. Reemplazar el
-- prefijo xplaya_ si tu instalacion usa otro.

ALTER TABLE xplaya_task ADD COLUMN quick_actions JSON NULL;

INSERT IGNORE INTO xplaya_field_definition
    (id, entity_definition_id, logical_name, column_name, field_type, nullable, is_personal_data, is_ready, deprecated,
     matrix_columns, matrix_actions, created_at, modified_at, deleted)
VALUES
    ('fd-task-quick-actions', 'ed-task', 'quickActions', 'quick_actions', 'matrix', 1, 0, 1, 0,
     '[{"name":"code","label":"Código","type":"text"},{"name":"label","label":"Etiqueta","type":"text"},{"name":"selected","label":"Elegida","type":"bool"},{"name":"color","label":"Color","type":"text"},{"name":"title","label":"Título","type":"text"}]', 1, NOW(), NOW(), 0);

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('lbl-tsk-qa-es', 'Task.quickActions', 'es_ES', 'Acciones rápidas'),
    ('lbl-tsk-qa-en', 'Task.quickActions', 'en_US', 'Quick actions');

INSERT IGNORE INTO xplaya_automation_rule
    (id, name, entity_name, event, execution_mode, is_active, conditions, actions, origin, sort_order,
     schedule, repeat_policy, next_run_at, created_at, modified_at, deleted)
VALUES
    ('rule-task-complete-offer', 'Ofrecer el botón «Completada» en las tareas pendientes', 'Task', 'afterCreateOrUpdate', 'atomic', 1,
     '[{"operator":"notEquals","field":"status","value":"completed"},{"operator":"formula","expression":"previous(\\"status\\") == null or previous(\\"status\\") == \\"completed\\" or previous(\\"assignedUserId\\") != assignedUserId"}]',
     '[{"type":"updateRecord","set":[{"field":"quickActions","value":"[{\\"code\\":\\"complete\\",\\"label\\":\\"Completada\\",\\"color\\":\\"#2fb344\\"}]"}],"answerBy":{"usersFormula":"[assignedUserId, createdById]"}}]',
     'manual', 1, NULL, 'once', NULL, NOW(), NOW(), 0),
    ('rule-task-complete-answer', 'Completar la tarea al pulsar «Completada»', 'Task', 'afterUpdate', 'atomic', 1,
     '[{"operator":"notEquals","field":"status","value":"completed"},{"operator":"changed","field":"quickActions"},{"operator":"formula","expression":"chosenAction(quickActions) == \\"complete\\""}]',
     '[{"type":"updateRecord","set":[{"field":"status","value":"completed"}]}]',
     'manual', 2, NULL, 'once', NULL, NOW(), NOW(), 0),
    ('rule-task-complete-withdraw', 'Retirar el botón «Completada» de una tarea completada a mano', 'Task', 'afterUpdate', 'atomic', 1,
     '[{"operator":"changed","field":"status"},{"operator":"equals","field":"status","value":"completed"},{"operator":"formula","expression":"chosenAction(quickActions) == null"}]',
     '[{"type":"updateRecord","set":[{"field":"quickActions","value":""}]}]',
     'manual', 3, NULL, 'once', NULL, NOW(), NOW(), 0);

UPDATE xplaya_task
    SET quick_actions = CONCAT('[{"code":"complete","label":"Completada","selected":false,"color":"#2fb344","title":null,"who":"',
        COALESCE(NULLIF(CONCAT_WS(',', CONCAT('user:', NULLIF(assigned_user_id, '')), CONCAT('user:', NULLIF(NULLIF(created_by_id, ''), COALESCE(assigned_user_id, '')))), ''), 'admins'),
        '"}]'),
        modified_at = modified_at
    WHERE deleted = 0 AND status <> 'completed' AND quick_actions IS NULL;

-- Los avisos de la 155 pasan a modo atomico para ver el guardado tal como lo hizo
-- la persona (las reglas del boton escriben despues como Sistema). Solo si nadie
-- ha editado la regla.
UPDATE xplaya_automation_rule
    SET execution_mode = 'atomic', modified_at = modified_at
    WHERE id = 'rule-task-assigned' AND execution_mode = 'eventual' AND modified_at = created_at;

UPDATE xplaya_automation_rule
    SET execution_mode = 'atomic',
        conditions = '[{"operator":"formula","expression":"createdById != null and createdById != modifiedById and ((chosenAction(quickActions) == \\"complete\\" and chosenAction(previous(\\"quickActions\\")) != \\"complete\\") or (previous(\\"status\\") != \\"completed\\" and status == \\"completed\\" and chosenAction(quickActions) != \\"complete\\"))"}]',
        modified_at = modified_at
    WHERE id = 'rule-task-completed' AND execution_mode = 'eventual' AND modified_at = created_at;
