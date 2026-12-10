-- Textos en inglés de la creación y edición de botones de acción.
-- Se puede volver a correr: actualiza el texto de estas filas.
INSERT INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-b30be5254cfc6885', 'Ui.botonesIntro', 'en_US', 'Action buttons appear above the record detail so someone can answer with one click (approve, reject…). After creating the field, an automation rule decides which buttons are shown. You do not need to write anything else here.'),
    ('en-f4b290c3037b9bdc', 'Ui.datosExtraDeCadaBoton', 'en_US', 'Extra data for each button (optional)'),
    ('en-ef359f6446fcf76f', 'Ui.datosExtraAyuda1', 'en_US', 'Only if each button must store its own data. Write one line per item: name,Label,type (text, number or boolean). For example'),
    ('en-8c39774e28173350', 'Ui.datosExtraAyuda2', 'en_US', 'to color the button, or'),
    ('en-3364205f45351939', 'Ui.datosExtraAyuda3', 'en_US', 'to store an amount. The buttons themselves are not written here.'),
    ('en-fa6ccf621f4e9bdc', 'Ui.botonesSiempreIncluye', 'en_US', 'It always includes code, label and selected, only the extra data goes here. The buttons are offered by an automation rule.'),
    ('en-820c610ff37f9292', 'Ui.datosExtraEditarAyuda', 'en_US', 'One line per item: name,Label,type (text, number or boolean). To add one, write a new line, to delete one, remove its line (its data stops being shown). Changing the label keeps the data, changing the name is the same as deleting and adding. The type of an existing column does not change.'),
    ('en-e5bbb88cfa14bce4', 'Ui.columnasDeLaMatriz', 'en_US', 'Matrix columns')
ON DUPLICATE KEY UPDATE label = VALUES(label);
