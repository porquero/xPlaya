-- Etiquetas del selector de campos de registros relacionados en los editores de layout.
-- Se puede ejecutar mas de una vez (INSERT IGNORE no pisa lo que un administrador haya editado).
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('es-6b0ad4c942c509b8', 'Ui.campoDeRegistroRelacionado', 'es_ES', 'Campo de un registro relacionado'),
    ('es-b73dd39da2d6863b', 'Ui.campoDeRegistroRelacionadoAyuda', 'es_ES', 'Muestra un dato del registro al que éste apunta. Solo se ve, no se edita, y cada persona lo ve únicamente si puede leer ese registro.'),
    ('es-e6bf1c4f749aedf5', 'Ui.relacion', 'es_ES', 'Relación'),
    ('es-46983ed5a2fc91a8', 'Ui.campoORelacion', 'es_ES', 'Campo o relación'),
    ('es-4f430ad54816fb42', 'Ui.campo', 'es_ES', 'Campo'),
    ('es-442d3edf5ab6515f', 'Ui.agregar', 'es_ES', 'Agregar'),
    ('es-d23d8003eefd071a', 'Ui.elegirRelacion', 'es_ES', 'Elegir relación…'),
    ('es-061e698a7dedb305', 'Ui.elegirCampoORelacion', 'es_ES', 'Elegir campo o relación…'),
    ('es-0ab196534a5fefa2', 'Ui.elegirCampo', 'es_ES', 'Elegir campo…'),
    ('en-6b0ad4c942c509b8', 'Ui.campoDeRegistroRelacionado', 'en_US', 'Field of a related record'),
    ('en-b73dd39da2d6863b', 'Ui.campoDeRegistroRelacionadoAyuda', 'en_US', 'Shows a value from the record this one points to. View only, never edited, and each person sees it only if they can read that record.'),
    ('en-e6bf1c4f749aedf5', 'Ui.relacion', 'en_US', 'Relation'),
    ('en-46983ed5a2fc91a8', 'Ui.campoORelacion', 'en_US', 'Field or relation'),
    ('en-4f430ad54816fb42', 'Ui.campo', 'en_US', 'Field'),
    ('en-442d3edf5ab6515f', 'Ui.agregar', 'en_US', 'Add'),
    ('en-d23d8003eefd071a', 'Ui.elegirRelacion', 'en_US', 'Choose relation…'),
    ('en-061e698a7dedb305', 'Ui.elegirCampoORelacion', 'en_US', 'Choose field or relation…'),
    ('en-0ab196534a5fefa2', 'Ui.elegirCampo', 'en_US', 'Choose field…');
