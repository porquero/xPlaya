-- Avisos a personas (accion de regla "notify"): crea la tabla de avisos.
-- NO es idempotente: un CREATE TABLE falla si la tabla ya existe; corre este archivo una sola vez.
--
-- Despues, el cron del servidor debe agregar una linea por minuto:
--   php bin/console xplaya:notification:send
-- y la instancia necesita MAILER_DSN, MAILER_FROM y APP_URL en su .env (ver .env del backend)
-- para que salgan los correos; sin ellos los avisos igual llegan a la bandeja.

CREATE TABLE xplaya_notification (
    id                 VARCHAR(24)  NOT NULL,
    user_id            VARCHAR(24)  NOT NULL,
    title              VARCHAR(190) NOT NULL,
    body               TEXT         NULL,
    entity_name        VARCHAR(100) NULL,
    record_id          VARCHAR(24)  NULL,
    rule_id            VARCHAR(24)  NULL,
    -- Una regla que dispara dos veces por el mismo guardado avisa una sola vez a cada persona.
    idempotency_key    CHAR(64)     NOT NULL,
    read_at            DATETIME     NULL,
    -- Correo: none = no se pidio; pending/failed esperan envio (email_next_at); sending lo tiene un envio en curso.
    email_status       ENUM('none','pending','sending','sent','failed','dead') NOT NULL DEFAULT 'none',
    email_attempts     INT          NOT NULL DEFAULT 0,
    email_next_at      DATETIME     NULL,
    email_locked_until DATETIME     NULL,
    email_error        VARCHAR(500) NULL,
    created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted            TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_notification_key (idempotency_key),
    KEY idx_notification_user (user_id, deleted, read_at, created_at),
    KEY idx_notification_email (email_status, email_next_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Etiquetas en ingles (INSERT IGNORE: no pisa lo que un administrador haya editado).
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-a298f4298bb6dba0', 'Ui.avisos', 'en_US', 'Notices'),
    ('en-986503cedf8edd15', 'Ui.marcarTodosLeidos', 'en_US', 'Mark all as read'),
    ('en-a5e4ec8d4e36215c', 'Ui.sinLeer', 'en_US', 'Unread'),
    ('en-a6cf89ed26e93412', 'Ui.todos', 'en_US', 'All'),
    ('en-cdf433beceddec73', 'Ui.noTienesAvisosSinLeer', 'en_US', 'You have no unread notices.'),
    ('en-93ff0eeed2199a76', 'Ui.noTienesAvisos', 'en_US', 'You have no notices.'),
    ('en-c05dbfdd7cb40981', 'Ui.abrirRegistro', 'en_US', 'Open record'),
    ('en-502a5344f45b0adf', 'Ui.marcarLeido', 'en_US', 'Mark as read'),
    ('en-936de3178d04ce44', 'Ui.anterior', 'en_US', 'Previous'),
    ('en-e919aecc7b0167c6', 'Ui.siguiente', 'en_US', 'Next'),
    ('en-b538f1bd2f2640cd', 'Ui.avisaAPersonas', 'en_US', 'Notifies people: leaves a notice in their inbox and, if you want, sends them an e-mail');
