-- Setup IA: arrastrar un archivo .json al editor del plan. Solo etiquetas.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-79ac87bae24d539d', 'Ui.recuperarElPlanAnterior', 'en_US', 'Restore the previous plan'),
    ('es-79ac87bae24d539d', 'Ui.recuperarElPlanAnterior', 'es_ES', 'Recuperar el plan anterior'),
    ('en-47168b2bf29cb93b', 'Ui.sueltaElArchivoJson', 'en_US', 'Drop the JSON file to load the plan'),
    ('es-47168b2bf29cb93b', 'Ui.sueltaElArchivoJson', 'es_ES', 'Suelta el archivo JSON para cargar el plan'),
    ('en-5a2e5a3f6de9f674', 'Ui.planCargadoDesde', 'en_US', 'Plan loaded from'),
    ('es-5a2e5a3f6de9f674', 'Ui.planCargadoDesde', 'es_ES', 'Plan cargado desde'),
    ('en-8b92f17b9b107529', 'Ui.elArchivoNoEsJson', 'en_US', 'The file must have a .json extension.'),
    ('es-8b92f17b9b107529', 'Ui.elArchivoNoEsJson', 'es_ES', 'El archivo debe tener extensión .json.'),
    ('en-cce5504c843a709f', 'Ui.elArchivoSuperaUnMegabyte', 'en_US', 'The file is larger than 1 MB.'),
    ('es-cce5504c843a709f', 'Ui.elArchivoSuperaUnMegabyte', 'es_ES', 'El archivo supera 1 MB.'),
    ('en-b8fd6f097ba6509a', 'Ui.noSePudoLeerElArchivo', 'en_US', 'The file could not be read.'),
    ('es-b8fd6f097ba6509a', 'Ui.noSePudoLeerElArchivo', 'es_ES', 'No se pudo leer el archivo.');
