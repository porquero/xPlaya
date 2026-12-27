-- 155 - Reglas base de avisos de tareas: al asignarla, cuando queda atrasada y
-- cuando se completa (la de 15 minutos antes viene de la 129). Son reglas
-- comunes: editables, desactivables y borrables desde /admin/automations.
-- INSERT IGNORE: correrla otra vez no duplica ni pisa los cambios, y una regla
-- borrada a proposito no revive. La de atrasadas solo mira lo vencido en las
-- ultimas 24 horas, para no avisar de golpe tareas antiguas.

INSERT IGNORE INTO xplaya_automation_rule
    (id, name, entity_name, event, execution_mode, is_active, conditions, actions, origin, sort_order,
     schedule, repeat_policy, next_run_at, created_at, modified_at, deleted)
VALUES
    ('rule-task-assigned', 'Avisar al asignar una tarea', 'Task', 'afterCreateOrUpdate', 'eventual', 1,
     '[{"operator":"notEmpty","field":"assignedUserId"},{"operator":"changed","field":"assignedUserId"},{"operator":"formula","expression":"assignedUserId != modifiedById"}]',
     '[{"type":"notify","to":{"assigned":true},"titleFormula":"''Tarea asignada: '' ~ name","text":"Te asignaron esta tarea. Abre el registro para revisarla.","email":false}]',
     'manual', 0, NULL, 'once', NULL, NOW(), NOW(), 0),
    ('rule-task-overdue', 'Avisar cuando una tarea queda atrasada', 'Task', 'scheduled', 'eventual', 1,
     '[{"operator":"notEmpty","field":"dateEnd"},{"operator":"notEmpty","field":"assignedUserId"},{"operator":"notEquals","field":"status","value":"completed"},{"operator":"notEquals","field":"status","value":"deferred"},{"operator":"formula","expression":"diffMinutes(dateEnd, now()) > 0 and diffMinutes(dateEnd, now()) <= 1440"}]',
     '[{"type":"notify","to":{"assigned":true},"titleFormula":"''Tarea atrasada: '' ~ name","text":"La fecha final de esta tarea ya pasó y sigue pendiente. Abre el registro para revisarla.","email":false}]',
     'manual', 0, '* * * * *', 'once', UTC_TIMESTAMP(), NOW(), NOW(), 0),
    ('rule-task-completed', 'Avisar a quien creó la tarea cuando se completa', 'Task', 'afterUpdate', 'eventual', 1,
     '[{"operator":"changed","field":"status"},{"operator":"equals","field":"status","value":"completed"},{"operator":"notEmpty","field":"createdById"},{"operator":"formula","expression":"createdById != modifiedById"}]',
     '[{"type":"notify","to":{"usersFormula":"createdById"},"titleFormula":"''Tarea completada: '' ~ name","text":"Una tarea que creaste quedó completada.","email":false}]',
     'manual', 0, NULL, 'once', NULL, NOW(), NOW(), 0);
