-- Un campo Si/No puede mostrarse como icono apagado/encendido.
-- El ALTER no es idempotente.
ALTER TABLE xplaya_field_definition ADD COLUMN bool_icon VARCHAR(20) NULL AFTER help_text;

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('es-07e7b1f7d20a0c49', 'Ui.presentacion', 'es_ES', 'Presentación'),
    ('es-95846952861d9d67', 'Ui.casilla', 'es_ES', 'Casilla'),
    ('es-61cb4601fc5c4069', 'Ui.iconoEstrella', 'es_ES', 'Icono: estrella'),
    ('es-4e29a753825d43d2', 'Ui.iconoCorazon', 'es_ES', 'Icono: corazón'),
    ('es-088301f7d9fcb7c2', 'Ui.iconoBandera', 'es_ES', 'Icono: bandera'),
    ('es-b397645431c936d6', 'Ui.iconoMarcador', 'es_ES', 'Icono: marcador'),
    ('en-07e7b1f7d20a0c49', 'Ui.presentacion', 'en_US', 'Display'),
    ('en-95846952861d9d67', 'Ui.casilla', 'en_US', 'Checkbox'),
    ('en-61cb4601fc5c4069', 'Ui.iconoEstrella', 'en_US', 'Icon: star'),
    ('en-4e29a753825d43d2', 'Ui.iconoCorazon', 'en_US', 'Icon: heart'),
    ('en-088301f7d9fcb7c2', 'Ui.iconoBandera', 'en_US', 'Icon: flag'),
    ('en-b397645431c936d6', 'Ui.iconoMarcador', 'en_US', 'Icon: bookmark');
