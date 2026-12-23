-- Canales Meta, fase 3: agente de mensajes y conversaciones.
-- NO es idempotente: el ALTER TABLE y los CREATE TABLE fallan si ya existen.

ALTER TABLE xplaya_channel_setting ADD COLUMN agent_config TEXT NULL AFTER lead_config;

CREATE TABLE xplaya_channel_conversation (
    id              VARCHAR(24)     NOT NULL,
    person_key      VARCHAR(80)     NOT NULL,
    platform        VARCHAR(20)     NOT NULL,
    sender_id       VARCHAR(100)    NOT NULL,
    record_id       VARCHAR(24)     NULL,
    status          VARCHAR(10)     NOT NULL DEFAULT 'agent',
    disclosed       TINYINT(1)      NOT NULL DEFAULT 0,
    last_inbound_at BIGINT          NOT NULL DEFAULT 0,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted         TINYINT(1)      NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_channel_conversation_person (person_key),
    KEY idx_channel_conversation_recent (last_inbound_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_channel_message (
    id              VARCHAR(24)     NOT NULL,
    seq             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    conversation_id VARCHAR(24)     NOT NULL,
    external_key    VARCHAR(80)     NOT NULL,
    direction       VARCHAR(3)      NOT NULL,
    body            TEXT            NULL,
    sent_at         DATETIME        NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted         TINYINT(1)      NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_channel_message_seq (seq),
    UNIQUE KEY uq_channel_message_external (external_key),
    KEY idx_channel_message_conversation (conversation_id, seq),
    KEY idx_channel_message_day (direction, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Etiquetas en ingles (no pisan lo editado).
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-179d173f57cb085b', 'Ui.canalesAgente', 'en_US', 'Message agent'),
    ('en-7a1a88c90522d3ee', 'Ui.agenteDestino', 'en_US', 'The data of each conversation is saved in'),
    ('en-f579af532a4a2814', 'Ui.agenteDestinoMapeo', 'en_US', ', with the same destination and mapping as the ad forms.'),
    ('en-07b32fb8e689bfa9', 'Ui.agenteSinDestino', 'en_US', 'Where the records are saved has not been chosen. Meanwhile, messages wait.'),
    ('en-99b4a707d14fba17', 'Ui.agenteElegirDestino', 'en_US', 'Choose destination'),
    ('en-fc8ac2248baa9fc0', 'Ui.agenteInstrucciones', 'en_US', 'Business instructions'),
    ('en-7b0c45280166ad39', 'Ui.agenteInstruccionesAyuda', 'en_US', 'What the business sells, which tone to use and what to find out. Without instructions the agent does not answer. It is already forbidden to make up prices or times, confirm appointments and ask for identity documents or cards.'),
    ('en-1739642e836d2ce5', 'Ui.agenteModelo', 'en_US', 'Model'),
    ('en-78a3b2198f2ad47e', 'Ui.agenteEsfuerzo', 'en_US', 'Effort'),
    ('en-95534f1d9ca41b4a', 'Ui.agenteEsfuerzoAyuda', 'en_US', '“off” for models that do not accept it.'),
    ('en-e74a9bb95c85705f', 'Ui.agenteTope', 'en_US', 'Answers per day'),
    ('en-745895ec90efc774', 'Ui.agenteAvisar', 'en_US', 'Notify on hand-off'),
    ('en-e2c3ce979aa74db8', 'Ui.agenteAviso', 'en_US', 'Text before the first answer'),
    ('en-d286fd2b4bfe86cf', 'Ui.agenteProbarAyuda', 'en_US', 'Asks the AI with the saved settings. Nothing is sent or saved.'),
    ('en-2b4abdbc6cbe6fdd', 'Ui.agenteMensaje', 'en_US', 'Sample message'),
    ('en-c4b33107af9b43a7', 'Ui.agenteDeriva', 'en_US', 'Hands off to a person?'),
    ('en-c344e49acd99e146', 'Ui.no', 'en_US', 'No'),
    ('en-eebb645fb1a64e1d', 'Ui.agenteConversaciones', 'en_US', 'Conversations'),
    ('en-a4acaaa8e66579d2', 'Ui.agenteSinConversaciones', 'en_US', 'There are no conversations yet.'),
    ('en-0441b8397bb07e72', 'Ui.agenteCanal', 'en_US', 'Channel'),
    ('en-a72b5617134dd49f', 'Ui.agenteUltimoMensaje', 'en_US', 'Last message'),
    ('en-1b206e8bef9fe387', 'Ui.agenteAtiende', 'en_US', 'Handled by'),
    ('en-ff85b2188f79be53', 'Ui.agentePersona', 'en_US', 'A person'),
    ('en-404e72e909237e48', 'Ui.agenteAsistente', 'en_US', 'The assistant'),
    ('en-4d7da2d006f82b15', 'Ui.agenteFaltanValores', 'en_US', 'Without these values, records coming from messages will have no origin or will not be marked as handed off:'),
    ('en-249fc07f1ddbd791', 'Ui.agenteCompletarValores', 'en_US', 'Complete them in Record destination'),
    ('en-eec30291928a07ef', 'Ui.agenteReactivar', 'en_US', 'Reactivate assistant');
