-- 103 - Bloqueo de registros (acciones lockRecord / unlockRecord).
-- Ver docs/103-bloqueo-de-registros.md. database/schema.sql ya refleja la
-- forma final para una instalacion nueva.
--
-- Crea xplaya_record_lock. CREATE TABLE IF NOT EXISTS: se puede repetir.
-- Reemplazar el prefijo `xplaya_` si tu instalacion usa otro.

CREATE TABLE IF NOT EXISTS xplaya_record_lock (
    entity_name   VARCHAR(100) NOT NULL,
    record_id     VARCHAR(24)  NOT NULL,
    is_locked     TINYINT(1)   NOT NULL DEFAULT 1,
    changed_by_id VARCHAR(24)  NULL,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (entity_name, record_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
