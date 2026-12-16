-- Control de migraciones (xplaya:migrate). Una tabla nueva. Es idempotente
-- (CREATE TABLE IF NOT EXISTS) porque el propio comando la crea sola la
-- primera vez; este archivo existe para quien aplique el SQL a mano.
-- En una base existente, despues corre UNA vez: php bin/console xplaya:migrate --baseline

CREATE TABLE IF NOT EXISTS xplaya_migration (
    name       VARCHAR(190) NOT NULL,
    checksum   CHAR(64)     NOT NULL,
    applied_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (name)
) ENGINE = InnoDB;
