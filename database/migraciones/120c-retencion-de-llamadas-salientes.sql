-- Retencion del contenido de las llamadas salientes (tramo 1c de los
-- conectores): marca cuando se vacio el cuerpo y la respuesta de una llamada
-- ya terminada, para no ofrecer reenviar una llamada sin contenido.
-- NO es idempotente: el ALTER TABLE falla si la columna ya existe. Requiere
-- haber corrido antes 120b-cola-de-llamadas-salientes.sql.
-- Despues, agrega al cron del servidor, una vez al dia:
--   php bin/console xplaya:connector:purge --days=90

ALTER TABLE xplaya_outbound_call
    ADD COLUMN purged_at DATETIME NULL AFTER finished_at;

-- Etiquetas en ingles de la pantalla de llamadas salientes (no pisan lo editado).
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-2e4b2bc493fbf942', 'Ui.llamadasSalientes', 'en_US', 'Outgoing calls'),
    ('en-c25d08743b370c3e', 'Ui.llamadaPendiente', 'en_US', 'Pending'),
    ('en-fa4b603b55455991', 'Ui.llamadaEnviando', 'en_US', 'Sending'),
    ('en-247806f397ad9dfa', 'Ui.llamadaReintentando', 'en_US', 'Waiting to retry'),
    ('en-ec7592366d54706d', 'Ui.llamadaDescartada', 'en_US', 'Dropped'),
    ('en-82aca823b52ebdbf', 'Ui.llamadaEnviada', 'en_US', 'Sent'),
    ('en-a6cf89ed26e93412', 'Ui.todos', 'en_US', 'All'),
    ('en-6d01864f6218d4c8', 'Ui.registro', 'en_US', 'Record'),
    ('en-855b7de8a2921786', 'Ui.detalle', 'en_US', 'Detail'),
    ('en-be66de4cf88bf3e6', 'Ui.proximoIntento', 'en_US', 'Next attempt'),
    ('en-f033f9bc0caeb921', 'Ui.verDetalle', 'en_US', 'View detail'),
    ('en-67894d7114d975ed', 'Ui.contenidoVaciado', 'en_US', 'The content of this call was emptied because of its age.'),
    ('en-e3d66224d64d56bb', 'Ui.rutaEnviada', 'en_US', 'Path'),
    ('en-55249c58dd47c926', 'Ui.cuerpoEnviado', 'en_US', 'Body sent'),
    ('en-18432ef3443ed285', 'Ui.terminada', 'en_US', 'Finished'),
    ('en-0b28ca157628a15a', 'Ui.reenviar', 'en_US', 'Send again'),
    ('en-7bdee8937a546ea0', 'Ui.descartarLaLlamada', 'en_US', 'Discard the call? It will not be sent.'),
    ('en-601a7cbb01fe7ef0', 'Ui.descartar', 'en_US', 'Discard'),
    ('en-d036c8e37df44284', 'Ui.noHayLlamadas', 'en_US', 'There are no calls to show'),
    ('en-a986d444f883459a', 'Ui.llamadasAyuda', 'en_US', 'Every notice a rule asks to send to an external system appears here, with how it went.'),
    ('en-936de3178d04ce44', 'Ui.anterior', 'en_US', 'Previous'),
    ('en-e919aecc7b0167c6', 'Ui.siguiente', 'en_US', 'Next'),
    ('en-8af4474f1574d54c', 'Ui.cuando', 'en_US', 'When'),
    ('en-3f32fc3c84de4aa9', 'Ui.limpiar', 'en_US', 'Clear'),
    ('en-03da5cc482bdae10', 'Ui.filtrar', 'en_US', 'Filter');
