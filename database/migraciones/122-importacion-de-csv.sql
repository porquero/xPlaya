-- Etiquetas en ingles de la importacion de CSV y de la medida de minutos entre dos fechas.
-- No cambia el esquema. INSERT IGNORE: no pisa lo que un administrador haya editado.

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-b26c4a82a815e4a8', 'Ui.importar', 'en_US', 'Import'),
    ('en-260622ecabec2257', 'Ui.encabezadosSinCampo', 'en_US', 'Headers with no field:'),
    ('en-116c6663459aafcc', 'Ui.resultadoDeLaImportacion', 'en_US', 'Import result'),
    ('en-f21d6ecf7fc52f47', 'Ui.filasLeidas', 'en_US', 'Rows read'),
    ('en-e085b9455e73a5a9', 'Ui.registrosCreados', 'en_US', 'Created'),
    ('en-be538899625c4cb0', 'Ui.registrosActualizados', 'en_US', 'Updated'),
    ('en-b2bf342b9f3284ac', 'Ui.filasRechazadas', 'en_US', 'Rejected'),
    ('en-193592226c377127', 'Ui.columnasIgnoradas', 'en_US', 'These columns match no field and were not imported:'),
    ('en-f0b5d09e0987cc4a', 'Ui.filasRechazadasDetalle', 'en_US', 'Rejected rows'),
    ('en-ac7876861ef00594', 'Ui.fila', 'en_US', 'Row'),
    ('en-302d0a7c8f03adad', 'Ui.motivo', 'en_US', 'Reason'),
    ('en-a184b7062f31940f', 'Ui.soloPrimerasRechazadas', 'en_US', 'The first 200 are shown.'),
    ('en-96be22e51ca41a7d', 'Ui.corrigeYVuelveAImportar', 'en_US', 'Fix those rows and import the file again: if you choose a field that identifies the record, rows already loaded are updated, not duplicated.'),
    ('en-f8ed5188de8636f5', 'Ui.cargarDesdeCsv', 'en_US', 'Load from a CSV file'),
    ('en-6c33af7c7d0d40da', 'Ui.archivoCsv', 'en_US', 'CSV file'),
    ('en-485328d0df57d23a', 'Ui.importarAyudaArchivo', 'en_US', 'The first row holds the headers, matched by the field''s visible name. Up to %d rows per file.'),
    ('en-d760c5e673bc0998', 'Ui.campoQueIdentificaElRegistro', 'en_US', 'Field that identifies the record (optional)'),
    ('en-f261c517b17e2dd6', 'Ui.siempreCrearRegistros', 'en_US', 'None: always create new records'),
    ('en-e47a0249a0c9482e', 'Ui.importarAyudaClave', 'en_US', 'If you choose one, a row whose value already exists updates that record instead of creating another.'),
    ('en-88c3fc3a04a95364', 'Ui.descargarPlantilla', 'en_US', 'Download template'),
    ('en-1066fa538d9f9d3a', 'Ui.importarNota1', 'en_US', 'An empty cell does not erase the value a record already has.'),
    ('en-0af42fc2dca12cfa', 'Ui.importarNota2', 'en_US', 'In a list field you can type the visible name or the code, in a yes/no field, "yes" or "no", dates can be 31-12-2026 or 2026-12-31.'),
    ('en-b7c1025cb7397d5f', 'Ui.importarNota3', 'en_US', 'Each row is saved with your permissions, as if you typed it by hand. Rows with errors are reported and the rest are loaded.'),
    ('en-1d2d3564d65beeb6', 'Ui.campoNumericoSumAvgFin', 'en_US', 'Numeric field (SUM / AVG) or end date'),
    ('en-41c1ab90b1f47ee2', 'Ui.fechaDeInicioPromedioMinutos', 'en_US', 'Start date (average of minutes only)');
