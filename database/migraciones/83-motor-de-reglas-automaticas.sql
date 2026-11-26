-- 83 - Motor de reglas automáticas: reglas y registro de ejecuciones.
-- Solo CREATE TABLE: no toca datos existentes. No es idempotente: si alguna de
-- las dos tablas ya existe, el comando falla.

CREATE TABLE xplaya_automation_rule (
    id             VARCHAR(24)  NOT NULL,
    name           VARCHAR(150) NOT NULL,
    entity_name    VARCHAR(100) NOT NULL,
    event          VARCHAR(30)  NOT NULL,
    execution_mode VARCHAR(10)  NOT NULL DEFAULT 'atomic',
    is_active      TINYINT(1)   NOT NULL DEFAULT 1,
    conditions     JSON         NOT NULL,
    actions        JSON         NOT NULL,
    origin         VARCHAR(20)  NOT NULL DEFAULT 'manual',
    sort_order     INT          NOT NULL DEFAULT 0,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted        TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_automation_rule_lookup (entity_name, event, is_active, deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_automation_run (
    id             VARCHAR(24)   NOT NULL,
    rule_id        VARCHAR(24)   NOT NULL,
    rule_name      VARCHAR(150)  NOT NULL,
    entity_name    VARCHAR(100)  NOT NULL,
    record_id      VARCHAR(24)   NOT NULL,
    event          VARCHAR(30)   NOT NULL,
    execution_mode VARCHAR(10)   NOT NULL,
    trigger_key    VARCHAR(100)  NOT NULL,
    status         VARCHAR(10)   NOT NULL DEFAULT 'running',
    current_step   INT           NOT NULL DEFAULT 0,
    error_message  VARCHAR(1000) NULL,
    started_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at    DATETIME      NULL,
    deleted        TINYINT(1)    NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_automation_run_trigger (rule_id, record_id, trigger_key),
    KEY idx_automation_run_status (status, started_at),
    KEY idx_automation_run_record (entity_name, record_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
