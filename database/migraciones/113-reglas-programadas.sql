-- 113 - Reglas automaticas programadas (cron): programacion por regla y latido
-- del planificador. Un ALTER por tabla: correr una sola vez por base.

ALTER TABLE xplaya_automation_rule
    ADD COLUMN schedule      VARCHAR(100) NULL,
    ADD COLUMN repeat_policy VARCHAR(10)  NOT NULL DEFAULT 'once',
    ADD COLUMN next_run_at   DATETIME     NULL,
    ADD COLUMN last_run_at   DATETIME     NULL,
    ADD KEY idx_automation_rule_due (event, is_active, deleted, next_run_at);

ALTER TABLE xplaya_system_setting
    ADD COLUMN scheduler_last_tick DATETIME NULL;

-- Etiquetas en ingles.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-dc587b5224b202f4', 'Ui.programacion', 'en_US', 'Schedule'),
    ('en-d96c6e9ece1c0211', 'Ui.cadaQuinceMinutos', 'en_US', 'Every 15 minutes'),
    ('en-22eafb023c2e0695', 'Ui.cadaHora', 'en_US', 'Every hour'),
    ('en-51ea0def117547f6', 'Ui.todosLosDiasA', 'en_US', 'Every day at 08:00'),
    ('en-96499abe704722c2', 'Ui.deLunesAViernesA', 'en_US', 'Monday to Friday at 08:00'),
    ('en-c96f1f7660076097', 'Ui.cadaLunesA', 'en_US', 'Every Monday at 08:00'),
    ('en-b6ffca0d8579d8e2', 'Ui.elPrimeroDeCadaMes', 'en_US', 'The first of every month at 08:00'),
    ('en-4cb5e8e9f8897449', 'Ui.personalizada', 'en_US', 'Custom'),
    ('en-5582e29ab6c5e9de', 'Ui.expresionCron', 'en_US', 'Expression (minute hour day month weekday)'),
    ('en-f4193c846b70fd40', 'Ui.cuantasVecesPorRegistro', 'en_US', 'How many times it acts on each record'),
    ('en-1c30cc73a70fb8b6', 'Ui.unaSolaVez', 'en_US', 'Only once'),
    ('en-8566410a96a785df', 'Ui.comoMaximoUnaVezAlDia', 'en_US', 'At most once a day'),
    ('en-c367477a7c902a7e', 'Ui.cadaVezQueLlegaLaHora', 'en_US', 'Every time the schedule fires'),
    ('en-5ab24486664f2e28', 'Ui.programadaAyuda', 'en_US', 'It runs on its own, without anyone saving anything, over all the records of the entity that meet the conditions. For time conditions use a formula, for example now() > dueDate.'),
    ('en-3028b971501a7791', 'Ui.proximaEjecucion', 'en_US', 'Next run'),
    ('en-71fb5e192159a002', 'Ui.ultimaEjecucion', 'en_US', 'Last run'),
    ('en-c293fdef3d5d199c', 'Ui.cronDetenido', 'en_US', 'The scheduler has not run in the last 5 minutes, so scheduled rules are not running. Check that the server cron calls "php bin/console xplaya:automation:run-scheduled" every minute.'),
    ('en-b83b8a9249178c3e', 'Ui.proxima', 'en_US', 'Next'),
    ('en-f4d81b8e04ee7cdf', 'Ui.ejecutarAhora', 'en_US', 'Run now'),
    ('en-26e11f6b74e4519b', 'Ui.ejecutarAhoraConfirmar', 'en_US', 'It will run now over all the records that meet the conditions. Continue?');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-22032300ca65b213', 'Ui.zonaHorariaDeLaRegla', 'en_US', 'Times are read in the system time zone:');
