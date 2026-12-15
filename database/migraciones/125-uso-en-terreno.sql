-- Uso en terreno: solo etiquetas en ingles (sin cambios de esquema).
-- INSERT IGNORE: no pisa lo que un administrador haya editado.

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-38b1d43a4f45ac1b', 'Ui.usarMiPosicion', 'en_US', 'Use my location'),
    ('en-cc33b29dc1c58adb', 'Ui.tomarFoto', 'en_US', 'Take photo'),
    ('en-97482b6cbf554d69', 'Ui.filtrarPorColumna', 'en_US', 'Filter by column'),
    ('en-392aa74c8c4a26f6', 'Ui.aplicarFiltros', 'en_US', 'Apply filters'),
    ('en-06c11aba1feb74a5', 'Ui.quitarFiltros', 'en_US', 'Clear filters');
