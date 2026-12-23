-- Canales Meta: plantilla de instrucciones y modelo general. Solo etiquetas en ingles; se puede repetir.

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-b8b0651c9673c4ed', 'Ui.agenteInstruccionesGuia', 'en_US', 'Fill in the fields in brackets and delete what does not apply. Markdown is accepted. Until you change it, the agent does not answer. The agent only knows what you write here: it does not look up records. It is already forbidden to make up prices or times, confirm appointments and ask for identity documents or cards.'),
    ('en-4f09975e83af4355', 'Ui.agenteModeloGeneral', 'en_US', 'In General settings (information only):'),
    ('en-c1e56c503bb9aebe', 'Ui.agenteModeloAyuda', 'en_US', 'The agent uses that same key, with its own model.'),
    ('en-328000984d41dc1f', 'Ui.agenteModeloOpenRouterAviso', 'en_US', 'With OpenRouter this model will not work: write it as provider/model, like the one in General settings.');
