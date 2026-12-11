-- 115 - Dependencias segun el estado del registro (recien creado / ya guardado).
-- Sin cambio de esquema: solo etiquetas en ingles (INSERT IGNORE).

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-d59d2973dd1cae03', 'Ui.estadoDelRegistro', 'en_US', 'Record state'),
    ('en-9a0d55de874d8870', 'Ui.registroRecienCreado', 'en_US', 'Just created (not saved yet)'),
    ('en-9869fe8afcf024b9', 'Ui.registroYaGuardado', 'en_US', 'Already saved'),
    ('en-e16a8035c8581974', 'Ui.ocultar', 'en_US', 'Hide');
