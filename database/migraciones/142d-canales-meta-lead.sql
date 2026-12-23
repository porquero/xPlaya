-- Canales Meta: preparacion automatica de la entidad Lead. Solo etiquetas en ingles; se puede repetir.

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-2e88a404cb92c504', 'Ui.leadAuto', 'en_US', 'Set up automatically'),
    ('en-986f9d637d51e84d', 'Ui.leadAutoAyuda', 'en_US', 'Creates the Lead entity (or completes the one you have), its service credential and the mapping. It does not delete or change your fields.'),
    ('en-db94d59d52583416', 'Ui.leadAutoBoton', 'en_US', 'Prepare Lead');

-- Etiquetas de 142b corregidas despues de aplicada en algunas bases.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-8ca5f03ee97f554b', 'Ui.canalesCampo', 'en_US', 'Field that stores it');

UPDATE xplaya_label
   SET label = 'The full name, phone and email Meta asks for by default are recognised automatically. Add your own questions here and choose which field stores each answer; save to get more rows.'
 WHERE label_key = 'Ui.canalesPreguntasAyuda' AND locale = 'en_US'
   AND label = 'The full name, phone and email Meta asks for by default are recognised automatically. Add your own questions here; save to get more rows.';
