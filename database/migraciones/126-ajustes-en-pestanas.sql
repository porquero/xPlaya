-- 126 - La configuración general se organiza en pestañas.
-- Sin cambio de esquema: solo etiquetas nuevas. Repetible (INSERT IGNORE).

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('es-61582822c21a574d', 'Ui.ajustesTabGeneral', 'es_ES', 'General'),
    ('en-61582822c21a574d', 'Ui.ajustesTabGeneral', 'en_US', 'General'),
    ('es-44e7462d4332a48f', 'Ui.ajustesTabSistema', 'es_ES', 'Sistema'),
    ('en-44e7462d4332a48f', 'Ui.ajustesTabSistema', 'en_US', 'System');
