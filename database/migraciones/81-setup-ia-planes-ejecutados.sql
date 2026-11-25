-- 81 - Setup IA: historial de planes ejecutados.
-- Solo CREATE TABLE: no toca datos existentes. No es idempotente: si la tabla
-- ya existe, el comando falla.
CREATE TABLE xplaya_setup_plan_run (
    id           VARCHAR(24)  NOT NULL,
    module_name  VARCHAR(255) NULL,
    summary      VARCHAR(500) NOT NULL,
    plan_json    MEDIUMTEXT   NOT NULL,
    executed_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted      TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_setup_plan_run_executed_at (executed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
