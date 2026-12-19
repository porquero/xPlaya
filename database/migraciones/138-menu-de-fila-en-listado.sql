-- Etiqueta en ingles del aviso al eliminar un registro desde el menu de la fila del listado.
-- Se puede ejecutar mas de una vez (INSERT IGNORE no pisa lo que un administrador haya editado).
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-fb0933850c388a96', 'Ui.confirmarEliminarRegistro', 'en_US', 'Delete this record?');
