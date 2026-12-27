-- Orden fijado en la lista y la lista compacta: etiquetas. El orden se
-- guarda dentro de las columnas de cada layout, sin cambio de esquema.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-7bce1fe87b164a9f', 'Ui.ordenPorDefecto', 'en_US', 'Default order'),
    ('es-7bce1fe87b164a9f', 'Ui.ordenPorDefecto', 'es_ES', 'Orden por defecto'),
    ('en-18efb379dc23bbad', 'Ui.sinOrdenFijado', 'en_US', 'Not sorted: click to sort by this column'),
    ('es-18efb379dc23bbad', 'Ui.sinOrdenFijado', 'es_ES', 'Sin orden: haz clic para ordenar por esta columna'),
    ('en-b581de96568f243b', 'Ui.ordenAscendente', 'en_US', 'Ascending order'),
    ('es-b581de96568f243b', 'Ui.ordenAscendente', 'es_ES', 'Orden ascendente'),
    ('en-65ac91014699116a', 'Ui.ordenDescendente', 'en_US', 'Descending order'),
    ('es-65ac91014699116a', 'Ui.ordenDescendente', 'es_ES', 'Orden descendente');
