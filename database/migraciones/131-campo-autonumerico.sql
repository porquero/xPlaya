-- 131 - Campo autonumerico (folio): contador por campo y etiquetas en ingles.
-- Ver docs/131-campo-autonumerico.md. database/schema.sql ya refleja la forma final
-- para una instalacion nueva.
--
-- Crea xplaya_field_sequence, donde viven el prefijo, los digitos y el siguiente
-- numero de cada campo autonumerico. CREATE TABLE IF NOT EXISTS e INSERT IGNORE:
-- se puede repetir. El indice unico del folio de cada campo lo crea la propia
-- pantalla al agregar el campo; no hay nada que migrar de los campos existentes.
-- Reemplazar el prefijo `xplaya_` si tu instalacion usa otro.

CREATE TABLE IF NOT EXISTS xplaya_field_sequence (
    entity_name VARCHAR(100)    NOT NULL,
    field_name  VARCHAR(100)    NOT NULL,
    prefix      VARCHAR(20)     NOT NULL DEFAULT '',
    pad_length  TINYINT UNSIGNED NOT NULL DEFAULT 6,
    next_number BIGINT UNSIGNED NOT NULL DEFAULT 1,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (entity_name, field_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-86d56a983aaaf596', 'Ui.prefijoOpcional', 'en_US', 'Prefix (optional)'),
    ('en-fa98c17cb5208864', 'Ui.digitosDelNumero', 'en_US', 'Number digits'),
    ('en-6f2be42ddd037300', 'Ui.siguienteNumero', 'en_US', 'Next number'),
    ('en-2f1dcc36e07553ec', 'Ui.folioAutomaticoAyuda', 'en_US', 'The system numbers each new record and the folio cannot be changed afterwards. If you already have folios in another system, enter the number to continue from.'),
    ('en-e24c1b2855a2872f', 'Ui.folioCambioAyuda', 'en_US', 'Changes apply to records created from now on; folios already assigned are not modified. A number that is already in use is skipped.'),
    ('en-419fda41ec769aad', 'Ui.importarNotaRelacion', 'en_US', 'In a column that points to another record (for example, the quote of an order) you can write its folio or its name; it must already exist and be unique.');
