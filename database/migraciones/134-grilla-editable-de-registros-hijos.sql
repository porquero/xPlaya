-- Panel de registros hijos como grilla editable, por relacion padre-hijo.
-- NO es idempotente: un ADD COLUMN falla si la columna ya existe; correr una sola vez.
-- (Cambiar xplaya_ por el prefijo de la instalacion si es distinto.)
ALTER TABLE xplaya_relation_button_layout
    ADD COLUMN grid_edit TINYINT(1) NOT NULL DEFAULT 0 AFTER sort_position;

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('es-e8bf166a12f87f22', 'Ui.grillaCampoObligatorio', 'es_ES', 'Campo obligatorio'),
    ('es-e6008c0839cb6082', 'Ui.grillaValorNoValido', 'es_ES', 'Valor no válido'),
    ('es-d29150993908a08a', 'Ui.grillaGuardado', 'es_ES', 'Cambios guardados'),
    ('es-2d0f23bc09eb4b4f', 'Ui.grillaSinCambios', 'es_ES', 'No hay cambios por guardar'),
    ('es-b9394ce4ee399f0a', 'Ui.grillaAlgunasFilasNoSeGuardaron', 'es_ES', 'Algunas filas no se guardaron'),
    ('es-16f14fffbe4d9e01', 'Ui.grillaConfirmarQuitar', 'es_ES', '¿Eliminar las filas marcadas al guardar?'),
    ('es-a17f115998ea8e27', 'Ui.grillaQuitarFila', 'es_ES', 'Quitar fila'),
    ('es-b231537d8e9b3140', 'Ui.grillaAgregarFila', 'es_ES', 'Agregar fila'),
    ('es-aaf0bc80813da64c', 'Ui.grillaGuardarCambios', 'es_ES', 'Guardar cambios'),
    ('es-634f6a17f3a818ea', 'Ui.grillaEditable', 'es_ES', 'Grilla editable'),
    ('es-578d29eecb4a99de', 'Ui.grillaEditableAyuda', 'es_ES', 'Los registros hijos se editan directamente en una grilla, sin abrir cada uno. Qué columnas se editan lo decide cada campo.'),
    ('en-e8bf166a12f87f22', 'Ui.grillaCampoObligatorio', 'en_US', 'Required field'),
    ('en-e6008c0839cb6082', 'Ui.grillaValorNoValido', 'en_US', 'Invalid value'),
    ('en-d29150993908a08a', 'Ui.grillaGuardado', 'en_US', 'Changes saved'),
    ('en-2d0f23bc09eb4b4f', 'Ui.grillaSinCambios', 'en_US', 'There are no changes to save'),
    ('en-b9394ce4ee399f0a', 'Ui.grillaAlgunasFilasNoSeGuardaron', 'en_US', 'Some rows were not saved'),
    ('en-16f14fffbe4d9e01', 'Ui.grillaConfirmarQuitar', 'en_US', 'Delete the marked rows when saving?'),
    ('en-a17f115998ea8e27', 'Ui.grillaQuitarFila', 'en_US', 'Remove row'),
    ('en-b231537d8e9b3140', 'Ui.grillaAgregarFila', 'en_US', 'Add row'),
    ('en-aaf0bc80813da64c', 'Ui.grillaGuardarCambios', 'en_US', 'Save changes'),
    ('en-634f6a17f3a818ea', 'Ui.grillaEditable', 'en_US', 'Editable grid'),
    ('en-578d29eecb4a99de', 'Ui.grillaEditableAyuda', 'en_US', 'The child records are edited directly in a grid, without opening each one. Each field decides which columns can be edited.');
