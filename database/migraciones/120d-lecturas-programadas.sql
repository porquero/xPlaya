-- Lecturas programadas desde sistemas externos (tramo 1d de los conectores):
-- el horario y el cursor de cada lectura, y el historial de sus corridas.
-- La columna pull_config de xplaya_connector_operation ya viene en la
-- migracion 120; aqui solo se crean las dos tablas nuevas.
-- NO es idempotente: el CREATE TABLE falla si la tabla ya existe.
-- Despues, agrega al cron del servidor, una vez por minuto:
--   php bin/console xplaya:connector:pull

CREATE TABLE xplaya_connector_pull_state (
    operation_id  VARCHAR(24)  NOT NULL,
    next_run_at   DATETIME     NOT NULL,
    cursor_value  VARCHAR(100) NULL,
    running_until DATETIME     NULL,
    last_run_at   DATETIME     NULL,
    PRIMARY KEY (operation_id),
    KEY idx_connector_pull_state_due (next_run_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_connector_pull_run (
    id              BIGINT        NOT NULL AUTO_INCREMENT,
    operation_id    VARCHAR(24)   NOT NULL,
    run_trigger     VARCHAR(10)   NOT NULL,
    status          VARCHAR(10)   NOT NULL,
    items_read      INT           NOT NULL DEFAULT 0,
    created_count   INT           NOT NULL DEFAULT 0,
    updated_count   INT           NOT NULL DEFAULT 0,
    unchanged_count INT           NOT NULL DEFAULT 0,
    warnings        INT           NOT NULL DEFAULT 0,
    errors          INT           NOT NULL DEFAULT 0,
    truncated       TINYINT(1)    NOT NULL DEFAULT 0,
    error_message   VARCHAR(2000) NULL,
    duration_ms     INT           NOT NULL DEFAULT 0,
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted         TINYINT(1)    NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_connector_pull_run_operation (operation_id, deleted, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Etiquetas en ingles de las pantallas nuevas (no pisan lo editado).
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-51105f908362b0e5', 'Ui.lecturasProgramadas', 'en_US', 'Scheduled reads'),
    ('en-af5427aba46402c6', 'Ui.lecturaCorrecta', 'en_US', 'Correct'),
    ('en-8b7fd8a5c1fb18f7', 'Ui.lecturaConAvisos', 'en_US', 'With warnings'),
    ('en-7db41b253a8dc5c4', 'Ui.lecturaFallida', 'en_US', 'Failed'),
    ('en-ba00fa834a0a23cf', 'Ui.recibeEn', 'en_US', 'Receives in'),
    ('en-4d73339c9543eaa7', 'Ui.proximaLectura', 'en_US', 'Next read'),
    ('en-6591a81e97c98f98', 'Ui.ultimasLecturas', 'en_US', 'Latest reads'),
    ('en-18b879a252f64881', 'Ui.conectorDesactivado', 'en_US', 'Connector turned off'),
    ('en-5ef831cae591b3a4', 'Ui.leyendoAhora', 'en_US', 'Reading now'),
    ('en-c51028abfa6acf7c', 'Ui.desdeLaUltimaLectura', 'en_US', 'Asks for what is new since'),
    ('en-2930f8f32f3fc630', 'Ui.alProximoMinuto', 'en_US', 'On the next cron pass'),
    ('en-df38a5e7df9805d8', 'Ui.leidos', 'en_US', 'read'),
    ('en-834e5e68cfd6d341', 'Ui.creados', 'en_US', 'created'),
    ('en-82af9f17ea22d7b4', 'Ui.actualizados', 'en_US', 'updated'),
    ('en-8699c81a78127f2b', 'Ui.sinCambios', 'en_US', 'Unchanged'),
    ('en-54247262616a02c9', 'Ui.advertencias', 'en_US', 'Warnings'),
    ('en-bb52f5d2d605078b', 'Ui.errores', 'en_US', 'Errors'),
    ('en-ffdcdcc8f0dc8755', 'Ui.manual', 'en_US', 'manual'),
    ('en-9f931ff27460e829', 'Ui.quedoMasPorLeer', 'en_US', 'There was more to read: it will continue in the next read.'),
    ('en-a2323b9040861b39', 'Ui.leerAhora', 'en_US', 'Read now'),
    ('en-4ae987c4bcab1816', 'Ui.noHayLecturas', 'en_US', 'There are no scheduled reads'),
    ('en-ce60c0cc96fad2d2', 'Ui.lecturasAyuda', 'en_US', 'In a connector, create an operation of type "Scheduled read" to bring records from another system.'),
    ('en-8242ecffa2cc5985', 'Ui.lecturaProgramadaCorta', 'en_US', 'Read'),
    ('en-4dc2211c04d10fb2', 'Ui.tipoDeOperacion', 'en_US', 'Operation type'),
    ('en-92245014916620b1', 'Ui.operacionDeEnvio', 'en_US', 'Send: a rule asks for it to notify the other system'),
    ('en-203311cca021f53f', 'Ui.operacionDeLectura', 'en_US', 'Scheduled read: brings records from the other system'),
    ('en-4b324665ddc281f2', 'Ui.tipoDeOperacionAyuda', 'en_US', 'It cannot be changed later.'),
    ('en-39a47122352e5285', 'Ui.configuracionDeLectura', 'en_US', 'Read configuration (JSON)'),
    ('en-c48f53946a938b4b', 'Ui.configuracionDeLecturaAyuda', 'en_US', 'Each item is created or updated by looking it up with the external id. A value with no translation in valueMap is not saved and is reported as a warning. This operation must be GET and takes no parameters.');
