-- 114 - Etiquetas en ingles: boton de pantalla completa de los editores JSON y
-- "Volver al listado" en el detalle. Solo INSERT IGNORE; sin cambio de esquema.

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-1ebb65849f70d491', 'Ui.pantallaCompleta', 'en_US', 'Full screen'),
    ('en-c1bada26731d5d72', 'Ui.salirDePantallaCompleta', 'en_US', 'Exit full screen'),
    ('en-82d2e80394759a95', 'Ui.volverAlListado', 'en_US', 'Back to list');
