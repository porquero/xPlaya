-- 158 - Configuracion base de las tareas: diseno del detalle, del formulario compacto
-- y de la lista, mas tres informes sobre la lista. No pisa un diseno ya guardado
-- ni duplica un informe con el mismo nombre.
INSERT IGNORE INTO xplaya_entity_layout (entity_name, layout, created_at, modified_at) VALUES
    ('Task', '[{"cells": [{"name": "name", "type": "field", "width": 4}, {"name": "status", "type": "field", "width": 4}]}, {"cells": [{"name": "dateEnd", "type": "field", "width": 4}, {"name": "parentId", "type": "field", "width": 4}, {"name": "assignedUserId", "type": "field", "width": 4}]}, {"cells": [{"name": "description", "type": "field", "width": 8}]}]', NOW(), NOW());

INSERT IGNORE INTO xplaya_entity_small_detail_layout (entity_name, layout, created_at, modified_at) VALUES
    ('Task', '[{"cells": [{"name": "name", "type": "field", "width": 4}, {"name": "status", "type": "field", "width": 4}]}, {"cells": [{"name": "dateEnd", "type": "field", "width": 4}, {"name": "parentId", "type": "field", "width": 4}, {"name": "assignedUserId", "type": "field", "width": 4}]}, {"cells": [{"name": "description", "type": "field", "width": 8}]}]', NOW(), NOW());

INSERT IGNORE INTO xplaya_entity_list_layout (entity_name, columns, created_at, modified_at) VALUES
    ('Task', '[{"field": "name", "link": true, "width": null}, {"field": "dateEnd", "link": false, "width": null}, {"field": "status", "link": false, "width": null}, {"field": "assignedUserId", "link": false, "width": null}, {"field": "parentId", "link": true, "width": null}]', NOW(), NOW());

INSERT IGNORE INTO xplaya_report (id, name, entity_name, definition)
    SELECT 'rep-task-summary', 'Resumen de tareas', 'Task', '{"chart":"kpi","measures":[{"alias":"Pendientes","function":"count","field":null,"fromField":null,"filters":{"status":["not_started","in_progress","deferred","overdue"]},"denominatorFilters":[]},{"alias":"Atrasadas","function":"count","field":null,"fromField":null,"filters":{"status":"overdue"},"denominatorFilters":[]},{"alias":"Cumplimiento","function":"ratio","field":null,"fromField":null,"filters":{"status":"completed"},"denominatorFilters":[]}],"groupBy":null,"groupGranularity":null,"seriesBy":null,"seriesGranularity":null,"filters":[],"periodField":"createdAt","limit":12,"format":"number","measureFormats":{"Cumplimiento":"percent"},"levels":[],"columns":[]}'
    FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM xplaya_report WHERE name = 'Resumen de tareas' AND deleted = 0);

INSERT IGNORE INTO xplaya_report_placement (id, report_id, destination, entity_name, sort_order)
    SELECT 'plc-task-summary', id, 'aboveList', 'Task', 1 FROM xplaya_report WHERE id = 'rep-task-summary';

INSERT IGNORE INTO xplaya_report (id, name, entity_name, definition)
    SELECT 'rep-task-status', 'Estado de tareas', 'Task', '{"chart":"pie","measures":[{"alias":"Tareas","function":"count","field":null,"fromField":null,"filters":[],"denominatorFilters":[]}],"groupBy":"status","groupGranularity":null,"seriesBy":null,"seriesGranularity":null,"filters":[],"periodField":"createdAt","limit":12,"format":"number","measureFormats":[],"levels":[{"field":"assignedUserId","granularity":null},{"field":"name","granularity":null}],"columns":[]}'
    FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM xplaya_report WHERE name = 'Estado de tareas' AND deleted = 0);

INSERT IGNORE INTO xplaya_report_placement (id, report_id, destination, entity_name, sort_order)
    SELECT 'plc-task-status', id, 'aboveList', 'Task', 2 FROM xplaya_report WHERE id = 'rep-task-status';

INSERT IGNORE INTO xplaya_report (id, name, entity_name, definition)
    SELECT 'rep-task-people', 'Pendientes por persona', 'Task', '{"chart":"stackedBar","measures":[{"alias":"Tareas","function":"count","field":null,"fromField":null,"filters":[],"denominatorFilters":[]}],"groupBy":"assignedUserId","groupGranularity":null,"seriesBy":"status","seriesGranularity":null,"filters":{"status":["not_started","in_progress","deferred","overdue"]},"periodField":"createdAt","limit":8,"format":"number","measureFormats":[],"levels":[{"field":"name","granularity":null}],"columns":[]}'
    FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM xplaya_report WHERE name = 'Pendientes por persona' AND deleted = 0);

INSERT IGNORE INTO xplaya_report_placement (id, report_id, destination, entity_name, sort_order)
    SELECT 'plc-task-people', id, 'aboveList', 'Task', 3 FROM xplaya_report WHERE id = 'rep-task-people';
