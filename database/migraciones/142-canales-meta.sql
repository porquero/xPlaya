-- Canales Meta, fase 1: configuración del módulo y cola de eventos del webhook.
-- NO es idempotente: los CREATE TABLE fallan si las tablas ya existen.
-- Después, agrega al cron del servidor, una vez por minuto:
--   php bin/console xplaya:channel:process

CREATE TABLE xplaya_channel_setting (
    id            TINYINT UNSIGNED NOT NULL DEFAULT 1,
    enabled       TINYINT(1)    NOT NULL DEFAULT 0,
    verify_token  VARCHAR(64)   NOT NULL DEFAULT '',
    app_secret    TEXT          NULL,
    page_token    TEXT          NULL,
    graph_version VARCHAR(10)   NOT NULL DEFAULT 'v27.0',
    modified_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO xplaya_channel_setting (id) VALUES (1);

CREATE TABLE xplaya_channel_event (
    id              VARCHAR(24)     NOT NULL,
    seq             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    kind            VARCHAR(20)     NOT NULL,
    platform        VARCHAR(20)     NOT NULL,
    external_key    VARCHAR(80)     NOT NULL,
    person_key      VARCHAR(80)     NOT NULL,
    event_time      BIGINT          NOT NULL DEFAULT 0,
    payload         TEXT            NULL,
    status          VARCHAR(10)     NOT NULL DEFAULT 'pending',
    attempts        INT             NOT NULL DEFAULT 0,
    next_attempt_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    locked_until    DATETIME        NULL,
    error_message   VARCHAR(500)    NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at     DATETIME        NULL,
    deleted         TINYINT(1)      NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_channel_event_seq (seq),
    UNIQUE KEY uq_channel_event_external (external_key),
    KEY idx_channel_event_due (status, next_attempt_at),
    KEY idx_channel_event_person (person_key, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO xplaya_menu_item
    (id, parent_id, kind, entity_type, route_name, active_route_prefix, label_key, label_default, icon, requires_admin, visible, sort_order)
VALUES
    ('menu-admin-channels', 'menu-admin', 'route', NULL, 'xplaya_admin_channels', 'xplaya_admin_channel', 'Admin.channels', 'Canales', 'messages', 1, 1, 14);

-- Etiquetas en ingles (no pisan lo editado).
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-5c82c432f2cb5e3f', 'Admin.channels', 'en_US', 'Channels'),
    ('en-740be825990d1c51', 'Ui.canales', 'en_US', 'Channels'),
    ('en-cdec08efbbeb79be', 'Ui.canalesWebhook', 'en_US', 'Data for your Meta app'),
    ('en-85a08f0b586950ae', 'Ui.canalesDireccion', 'en_US', 'Webhook address'),
    ('en-6979743f2402d027', 'Ui.canalesTokenVerificacion', 'en_US', 'Verification token'),
    ('en-0b1f60e9bdf856ac', 'Ui.canalesRegenerarConfirmar', 'en_US', 'Generate a new token? Meta will stop verifying with the previous one.'),
    ('en-dddd6c696a5a595f', 'Ui.canalesRegenerar', 'en_US', 'Regenerate'),
    ('en-845d451a68b2485e', 'Ui.canalesConexion', 'en_US', 'Connection with Meta'),
    ('en-a89c6cc1e876fd56', 'Ui.canalesHabilitado', 'en_US', 'Enabled'),
    ('en-6c2b25867be27656', 'Ui.canalesHabilitadoAyuda', 'en_US', 'While disabled, the webhook answers that it does not exist and nothing is processed or sent. Meta turns the subscription off after an hour of failures.'),
    ('en-6a926aa96bbbbf6b', 'Ui.canalesAppSecret', 'en_US', 'App secret'),
    ('en-a4153b277d517f70', 'Ui.canalesGuardado', 'en_US', 'Saved. Leave it blank to keep it.'),
    ('en-ce1300312119cc02', 'Ui.canalesTokenPagina', 'en_US', 'Page token'),
    ('en-6ef0ab67a77ca331', 'Ui.canalesVersion', 'en_US', 'Graph API version'),
    ('en-45e405bd5c55a077', 'Ui.canalesEventos', 'en_US', 'Latest events received'),
    ('en-d24d6f82e7077110', 'Ui.cuando', 'en_US', 'When'),
    ('en-c8d1250bd623ef6f', 'Ui.canalesTipo', 'en_US', 'Type'),
    ('en-ae51779ee355f89b', 'Ui.estado', 'en_US', 'Status'),
    ('en-fab77fc9f08e177e', 'Ui.intentos', 'en_US', 'Attempts'),
    ('en-81dddfcecf3a831b', 'Ui.canalesError', 'en_US', 'Error'),
    ('en-63638224e9e1ed03', 'Ui.canalesFormulario', 'en_US', 'Ad form'),
    ('en-827041783160130a', 'Ui.canalesMensajeInstagram', 'en_US', 'Instagram message'),
    ('en-741c39ab6aa4358c', 'Ui.canalesMensajeFacebook', 'en_US', 'Messenger message'),
    ('en-d72ca8cf9eb1b5be', 'Ui.canalesSinEventos', 'en_US', 'No event has arrived yet.'),
    ('en-2b95bbe389d96cb8', 'Ui.eventoPendiente', 'en_US', 'Pending'),
    ('en-11c6b29d4a2e8882', 'Ui.eventoProcesando', 'en_US', 'Processing'),
    ('en-a73d806b82b97eff', 'Ui.eventoReintentando', 'en_US', 'Waiting to retry'),
    ('en-f763c5f79dee5c2d', 'Ui.eventoDescartado', 'en_US', 'Dropped'),
    ('en-fcdb9c33caedbbf0', 'Ui.eventoProcesado', 'en_US', 'Processed'),
    ('en-de103434b1c31196', 'Ui.reintentar', 'en_US', 'Retry'),
    ('en-b36519035b2782c0', 'Ui.guardar', 'en_US', 'Save');
