-- Cola de llamadas salientes a sistemas externos (tramo 1b de los conectores).
-- Una tabla nueva. NO es idempotente: el CREATE TABLE falla si se corre dos
-- veces. Requiere haber corrido antes 120-conectores-salientes.sql.
-- Despues, el cron del servidor debe agregar una linea por minuto:
--   php bin/console xplaya:connector:dispatch

CREATE TABLE xplaya_outbound_call (
    id              VARCHAR(24)   NOT NULL,
    seq             BIGINT        NOT NULL AUTO_INCREMENT,
    connector_id    VARCHAR(24)   NOT NULL,
    operation_code  VARCHAR(60)   NOT NULL,
    rule_id         VARCHAR(24)   NULL,
    entity_name     VARCHAR(100)  NOT NULL,
    record_id       VARCHAR(24)   NOT NULL,
    idempotency_key VARCHAR(100)  NOT NULL,
    request_path    VARCHAR(1000) NOT NULL,
    request_body    MEDIUMTEXT    NULL,
    on_success      TEXT          NULL,
    status          VARCHAR(10)   NOT NULL DEFAULT 'pending',
    attempts        INT           NOT NULL DEFAULT 0,
    next_attempt_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    locked_until    DATETIME      NULL,
    http_status     INT           NULL,
    response_excerpt TEXT         NULL,
    error_message   TEXT          NULL,
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at     DATETIME      NULL,
    deleted         TINYINT(1)    NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_outbound_call_seq (seq),
    UNIQUE KEY uq_outbound_call_key (idempotency_key),
    KEY idx_outbound_call_due (status, next_attempt_at),
    KEY idx_outbound_call_record (connector_id, entity_name, record_id, seq)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
