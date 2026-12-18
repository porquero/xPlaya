-- 132 - Accion de regla sumToParent (total en el registro padre): solo la etiqueta en ingles
-- del boton del editor de reglas. No cambia el esquema. Repetible (INSERT IGNORE).
-- Reemplazar el prefijo xplaya_ si tu instalacion usa otro.

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-57fa9fe37b952e6a', 'Ui.recalculaUnTotalEnElPadre', 'en_US', 'Recalculates in the parent record the sum (or count, or average) of a field of this record and its siblings');
