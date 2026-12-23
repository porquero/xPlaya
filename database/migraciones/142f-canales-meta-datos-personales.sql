-- Canales Meta: pantalla de datos personales. Solo etiquetas en ingles; se puede repetir.

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-7749f9a261c1c88c', 'Ui.canalesDatos', 'en_US', 'Personal data'),
    ('en-23205053042d9590', 'Ui.datosConfirmaAnonimizar', 'en_US', 'Anonymize this person''s data? It cannot be undone.'),
    ('en-8493cddf5e7feceb', 'Ui.datosConfirmaBorrar', 'en_US', 'Delete this person''s data and their record? It cannot be undone.'),
    ('en-945db4d35e6f3058', 'Ui.datosAyuda', 'en_US', 'Anonymizing deletes the messages and the person''s data, and keeps the record without identifying them. Deleting also removes the record. Both are permanent.'),
    ('en-3c625822a44ab832', 'Ui.datosBuscar', 'en_US', 'Search by phone, email or external identifier'),
    ('en-56f187da431d517c', 'Ui.datosSinResultados', 'en_US', 'There are no records with that data.'),
    ('en-0deec0155d455047', 'Ui.datosAnonimizar', 'en_US', 'Anonymize'),
    ('en-f45e4ebcaeced944', 'Ui.datosBorrar', 'en_US', 'Delete'),
    ('en-c0c33db56f1bfab0', 'Ui.datosPurga', 'en_US', 'Old events and messages are emptied by the daily task xplaya:channel:purge; by default, after this many days:');
