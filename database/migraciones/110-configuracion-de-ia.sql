-- 110 - Configuracion de IA (proveedor, modelo y clave) en /admin/settings.
-- Un ALTER TABLE: correr una sola vez por base.

ALTER TABLE xplaya_system_setting
    ADD COLUMN ai_provider VARCHAR(20) NULL AFTER time_zone,
    ADD COLUMN ai_model VARCHAR(100) NULL AFTER ai_provider,
    ADD COLUMN ai_api_key VARCHAR(1000) NULL AFTER ai_model;

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-6f817f64f852db18', 'Ui.inteligenciaArtificial', 'en_US', 'Artificial intelligence'),
    ('en-62ebc02e97f7ede9', 'Ui.proveedorDeIa', 'en_US', 'Provider'),
    ('en-e623d0289565aa36', 'Ui.modeloDeIa', 'en_US', 'Model'),
    ('en-e3cbfc3ff3b0127e', 'Ui.claveDeApi', 'en_US', 'Key (API key)'),
    ('en-cb55562559ba96ad', 'Ui.claveGuardada', 'en_US', 'Key saved - type another one to replace it'),
    ('en-e618501a80b7a0f4', 'Ui.pegaLaClave', 'en_US', 'Paste the key here'),
    ('en-e10125869fcd5439', 'Ui.borrarLaClaveGuardada', 'en_US', 'Delete the saved key'),
    ('en-4e095101f5f9977b', 'Ui.iaAyuda', 'en_US', 'Used by Setup IA. The key is stored encrypted and is never shown again. Until you save a key here, the one configured on the server is used.');
