-- 129 - Regla base: avisar al asignado 15 minutos antes del vencimiento de una
-- tarea. Una regla comun (editable, desactivable, borrable desde
-- /admin/automations). INSERT IGNORE: correrla otra vez no duplica ni pisa los
-- cambios del administrador, y una regla borrada a proposito no revive.

INSERT IGNORE INTO xplaya_automation_rule
    (id, name, entity_name, event, execution_mode, is_active, conditions, actions, origin, sort_order,
     schedule, repeat_policy, next_run_at, created_at, modified_at, deleted)
VALUES
    ('rule-task-due-soon', 'Avisar 15 minutos antes del vencimiento de una tarea', 'Task', 'scheduled', 'eventual', 1,
     '[{"operator":"notEmpty","field":"dateEnd"},{"operator":"notEmpty","field":"assignedUserId"},{"operator":"notEquals","field":"status","value":"completed"},{"operator":"formula","expression":"diffMinutes(now(), dateEnd) >= 0 and diffMinutes(now(), dateEnd) <= 15"}]',
     '[{"type":"notify","to":{"assigned":true},"titleFormula":"''Tarea por vencer: '' ~ name","text":"Esta tarea vence en 15 minutos o menos. Abre el registro para revisarla.","email":false}]',
     'manual', 0, '* * * * *', 'once', UTC_TIMESTAMP(), NOW(), NOW(), 0);
