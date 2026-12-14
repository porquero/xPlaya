-- 118 - Vista de actividad: indica si un registro sin enlace esta eliminado o no disponible.
-- Sin cambio de esquema: solo etiquetas en ingles (INSERT IGNORE).

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-ac98e493a7c61f75', 'Ui.registroEliminado', 'en_US', 'Deleted'),
    ('en-b1e222246c79afa2', 'Ui.registroNoDisponible', 'en_US', 'Not available');
