-- Prueba en navegador: aprobar el cambio a "cliente" de un contacto
--
-- Esto NO es una migración: es un ejemplo para probar a mano, con la base ya
-- instalada, el flujo de tareas con botones de acción. Todo se puede correr
-- más de una vez salvo el primer ALTER TABLE, que falla si la columna
-- "cliente" ya existe: en ese caso, sáltalo. Reemplaza el prefijo `xplaya_`
-- si tu instalación usa otro.
--
-- Qué hace:
--   1. Agrega a Contact el campo Sí/No "cliente" (si ya lo tienes, salta el
--      ALTER TABLE; el registro del campo solo se crea si falta).
--   2. Regla 1, sobre Contact: cuando "cliente" pasa a Sí, lo devuelve a No y
--      crea una tarea "Aprobar cambio a cliente" con los botones Aprobar y
--      Rechazar (la tarea se crea primero para que quede asignada a quien
--      hizo el cambio; después se revierte el campo). Si ese contacto ya tiene una tarea sin responder, no crea
--      otra, y deja un comentario de automatización en el historial del
--      contacto. No actúa si ya hay una aprobación para ese contacto (si no,
--      la propia aprobación la volvería a disparar).
--   3. Regla 2, sobre Task: cuando la tarea se responde Aprobar, pone
--      "cliente" en Sí en el contacto de origen y lo anota en su historial.
--      Rechazar no cambia nada.
--
-- Cómo probarlo: edita un contacto y marca "cliente". Al guardar, el campo
-- vuelve a No y aparece una tarea (menú Tareas) asignada a quien hizo el
-- cambio, con dos botones en su detalle. Aprobar deja al contacto como
-- cliente; Rechazar lo deja como estaba. Para repetir la prueba con el mismo
-- contacto, borra su tarea aprobada.
--
-- Para quitarlo: UPDATE xplaya_automation_rule SET deleted = 1 WHERE id IN
-- ('rule-prueba-cliente-1', 'rule-prueba-cliente-2');

ALTER TABLE xplaya_contact ADD COLUMN cliente TINYINT(1) NOT NULL DEFAULT 0;

INSERT INTO xplaya_field_definition
    (id, entity_definition_id, logical_name, column_name, field_type, format, nullable, default_value, required, required_default, is_personal_data, is_ready, deprecated, created_at, modified_at, deleted)
SELECT 'fd-contact-cliente', (SELECT id FROM xplaya_entity_definition WHERE name = 'Contact' AND deleted = 0), 'cliente', 'cliente', 'bool', NULL, 0, '0', 0, NULL, 0, 1, 0, NOW(), NOW(), 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM xplaya_field_definition
    WHERE logical_name = 'cliente' AND deleted = 0
      AND entity_definition_id = (SELECT id FROM xplaya_entity_definition WHERE name = 'Contact' AND deleted = 0)
);

INSERT INTO xplaya_automation_rule
    (id, name, entity_name, event, execution_mode, is_active, conditions, actions, origin, sort_order, created_at, modified_at, deleted)
VALUES (
    'rule-prueba-cliente-1',
    'Cliente: pedir aprobación',
    'Contact',
    'afterUpdate',
    'atomic',
    1,
    '[
        {"field": "cliente", "operator": "equals", "value": true},
        {"field": "cliente", "operator": "changed"},
        {"operator": "formula", "expression": "lookup(''Task'', {caseCode: ''approve_client'', parentId: id, response: ''approve''}, ''id'') == null"}
    ]',
    '[
        {"type": "createRecord", "entity": "Task",
         "uniqueBy": ["caseCode", "parentId"], "uniqueWhileEmpty": ["response"],
         "set": [
            {"field": "name", "value": "Aprobar cambio a cliente"},
            {"field": "caseCode", "value": "approve_client"},
            {"field": "actions", "value": ["approve", "reject"]},
            {"field": "parentType", "value": "Contact"},
            {"field": "parentId", "formula": "id"},
            {"field": "assignedUserId", "formula": "modifiedById"}
         ]},
        {"type": "updateRecord", "set": [{"field": "cliente", "value": false}]},
        {"type": "addComment", "text": "Se pidió aprobar el cambio a cliente."}
    ]',
    'manual', 0, NOW(), NOW(), 0
)
ON DUPLICATE KEY UPDATE
    name = VALUES(name), conditions = VALUES(conditions), actions = VALUES(actions),
    is_active = 1, deleted = 0, modified_at = NOW();

INSERT INTO xplaya_automation_rule
    (id, name, entity_name, event, execution_mode, is_active, conditions, actions, origin, sort_order, created_at, modified_at, deleted)
VALUES (
    'rule-prueba-cliente-2',
    'Cliente: aplicar la aprobación',
    'Task',
    'afterUpdate',
    'atomic',
    1,
    '[
        {"field": "response", "operator": "changed"},
        {"field": "response", "operator": "equals", "value": "approve"},
        {"field": "caseCode", "operator": "equals", "value": "approve_client"}
    ]',
    '[
        {"type": "updateRecord", "relation": "parent", "entity": "Contact", "set": [{"field": "cliente", "value": true}]},
        {"type": "addComment", "relation": "parent", "entity": "Contact", "text": "Se aprobó el cambio a cliente."}
    ]',
    'manual', 0, NOW(), NOW(), 0
)
ON DUPLICATE KEY UPDATE
    name = VALUES(name), conditions = VALUES(conditions), actions = VALUES(actions),
    is_active = 1, deleted = 0, modified_at = NOW();
