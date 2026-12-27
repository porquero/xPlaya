-- 157 - Estado "Atrasada" de las tareas. La regla de tareas atrasadas, ademas de
-- avisar, pasa la tarea a ese estado, y una regla nueva lo quita al reprogramar
-- la fecha. La regla solo se cambia si sigue como la dejo la 155. Las tareas que
-- ya estaban vencidas pasan a Atrasada sin avisar. Reemplazar el prefijo xplaya_
-- si tu instalacion usa otro. Repetible.

INSERT IGNORE INTO xplaya_field_enum_value
    (id, field_definition_id, value, label, color, sort_order, created_at, modified_at, deleted)
VALUES
    ('fev-task-st-overdue', 'fd-task-status', 'overdue', 'Atrasada', '#d63939', 5, NOW(), NOW(), 0);

UPDATE xplaya_automation_rule
    SET conditions = '[{"operator":"notEmpty","field":"dateEnd"},{"operator":"notEquals","field":"status","value":"completed"},{"operator":"notEquals","field":"status","value":"deferred"},{"operator":"notEquals","field":"status","value":"overdue"},{"operator":"formula","expression":"diffMinutes(dateEnd, now()) > 0 and diffMinutes(dateEnd, now()) <= 1440"}]',
        actions = '[{"type":"notify","to":{"assigned":true},"titleFormula":"''Tarea atrasada: '' ~ name","text":"La fecha final de esta tarea ya pasó y sigue pendiente. Abre el registro para revisarla.","email":false},{"type":"updateRecord","set":[{"field":"status","value":"overdue"}]}]',
        repeat_policy = 'daily'
    WHERE id = 'rule-task-overdue' AND repeat_policy = 'once'
      AND conditions LIKE '%1440%' AND actions NOT LIKE '%updateRecord%';

INSERT IGNORE INTO xplaya_automation_rule
    (id, name, entity_name, event, execution_mode, is_active, conditions, actions, origin, sort_order,
     schedule, repeat_policy, next_run_at, created_at, modified_at, deleted)
VALUES
    ('rule-task-overdue-clear', 'Quitar el estado «Atrasada» al reprogramar una tarea', 'Task', 'afterUpdate', 'atomic', 1,
     '[{"operator":"changed","field":"dateEnd"},{"operator":"equals","field":"status","value":"overdue"},{"operator":"formula","expression":"dateEnd == null or diffMinutes(now(), dateEnd) > 0"}]',
     '[{"type":"updateRecord","set":[{"field":"status","value":"not_started"}]}]',
     'manual', 4, NULL, 'once', NULL, NOW(), NOW(), 0);

UPDATE xplaya_task
    SET status = 'overdue', modified_at = modified_at
    WHERE deleted = 0 AND status IN ('not_started', 'in_progress') AND date_end < NOW();
