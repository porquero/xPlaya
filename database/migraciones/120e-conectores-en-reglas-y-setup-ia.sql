-- Etiquetas en ingles del boton callConnector del editor de reglas (tramo 1e).
-- No cambia el esquema. INSERT IGNORE: no pisa lo que un administrador haya editado.

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-ce939b3388de8de5', 'Ui.otrosSistemas', 'en_US', 'Other systems:'),
    ('en-75ac99dcc797eee9', 'Ui.avisaAUnSistemaExterno', 'en_US', 'Notifies an external system: asks for an operation of a connector');
