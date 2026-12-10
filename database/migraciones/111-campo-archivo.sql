-- 111 - Campo "Archivo": tabla de archivos subidos y ajustes de almacenamiento
-- (servidor o S3) en /admin/settings. Correr una sola vez por base.

CREATE TABLE xplaya_file (
    id             VARCHAR(24)  NOT NULL,
    entity_name    VARCHAR(60)  NOT NULL,
    field_name     VARCHAR(60)  NOT NULL,
    record_id      VARCHAR(24)  NULL,
    original_name  VARCHAR(200) NOT NULL,
    mime_type      VARCHAR(150) NOT NULL,
    size_bytes     BIGINT UNSIGNED NOT NULL,
    storage_key    VARCHAR(200) NOT NULL,
    uploaded_by_id VARCHAR(24)  NOT NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted        TINYINT(1)   NOT NULL DEFAULT 0,
    deleted_at     DATETIME     NULL,
    PRIMARY KEY (id),
    KEY idx_file_record (entity_name, record_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE xplaya_system_setting
    ADD COLUMN storage_driver VARCHAR(10) NULL,
    ADD COLUMN storage_bucket VARCHAR(200) NULL,
    ADD COLUMN storage_region VARCHAR(60) NULL,
    ADD COLUMN storage_endpoint VARCHAR(255) NULL,
    ADD COLUMN storage_access_key VARCHAR(255) NULL,
    ADD COLUMN storage_secret VARCHAR(1000) NULL,
    ADD COLUMN storage_prefix VARCHAR(100) NULL,
    ADD COLUMN file_max_mb SMALLINT UNSIGNED NULL,
    ADD COLUMN file_extensions VARCHAR(255) NULL;

-- Etiquetas en ingles (no pisa lo que ya se haya editado).
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-91cc10818359109b', 'Ui.archivoSubiendo', 'en_US', 'Uploading...'),
    ('en-bb387d09a13084ff', 'Ui.archivoQuitar', 'en_US', 'Remove file'),
    ('en-ff14fc86c38e1c36', 'Ui.almacenamientoDeArchivos', 'en_US', 'File storage'),
    ('en-973a207a34843e9a', 'Ui.destinoDeArchivos', 'en_US', 'Where files are kept'),
    ('en-8f2954b402bd069b', 'Ui.carpetaDelServidor', 'en_US', 'Server folder'),
    ('en-2fd718f305670dd3', 'Ui.amazonS3', 'en_US', 'Amazon S3 or compatible'),
    ('en-e5f5f68145527d13', 'Ui.tamanoMaximoMb', 'en_US', 'Maximum size (MB)'),
    ('en-bf6c286f23428691', 'Ui.tiposPermitidos', 'en_US', 'Allowed file types'),
    ('en-59439ef49871551a', 'Ui.tiposPermitidosAyuda', 'en_US', 'Extensions separated by commas. Empty uses a safe default list.'),
    ('en-4b8974c5a3baa4f4', 'Ui.bucket', 'en_US', 'Bucket'),
    ('en-c996f9802cb0a855', 'Ui.regionS3', 'en_US', 'Region'),
    ('en-052fb86c765e62e3', 'Ui.endpointOpcional', 'en_US', 'Endpoint (only if not Amazon)'),
    ('en-1327d7c74d6f2cd8', 'Ui.carpetaPrefijo', 'en_US', 'Folder inside the bucket'),
    ('en-24aa077aa92c7514', 'Ui.claveDeAcceso', 'en_US', 'Access key'),
    ('en-4cddfc43f1fe98f9', 'Ui.claveSecreta', 'en_US', 'Secret key'),
    ('en-2e26189255a68a0b', 'Ui.almacenamientoAyuda', 'en_US', 'Applies to File fields. With Server folder the files stay outside the public folder. The secret key is stored encrypted and is never shown again.');
