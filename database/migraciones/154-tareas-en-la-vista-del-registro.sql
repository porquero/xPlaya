-- 154 - Etiquetas de la seccion de tareas en la vista de un registro.
-- Repetible: INSERT IGNORE no pisa lo que se haya editado. Reemplazar el
-- prefijo xplaya_ si tu instalacion usa otro.

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('es-ui-nueva-tarea', 'Ui.nuevaTarea', 'es_ES', 'Nueva tarea'),
    ('en-ui-nueva-tarea', 'Ui.nuevaTarea', 'en_US', 'New task'),
    ('es-ui-sin-tareas', 'Ui.sinTareasTodavia', 'es_ES', 'Sin tareas todavía.'),
    ('en-ui-sin-tareas', 'Ui.sinTareasTodavia', 'en_US', 'No tasks yet.');
