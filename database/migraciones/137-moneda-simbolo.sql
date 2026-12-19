-- Moneda: campo "Símbolo" (se usa siempre al mostrar un monto en modo vista).
-- Idempotencia: NO - el ALTER TABLE falla si la columna ya existe. Correr una sola vez por base.
-- Reemplazar el prefijo de tabla `xplaya_` si tu instalación usa otro.
ALTER TABLE xplaya_moneda ADD COLUMN simbolo VARCHAR(10) NULL AFTER tasa_conversion;

INSERT INTO xplaya_field_definition
    (id, entity_definition_id, logical_name, column_name, field_type, format, nullable, default_value, required, required_default, is_personal_data, is_ready, deprecated, created_at, modified_at, deleted)
VALUES
    ('fd-moneda-simbolo', 'ed-moneda', 'simbolo', 'simbolo', 'string', NULL, 1, NULL, 0, NULL, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 4 SECOND), DATE_ADD(NOW(), INTERVAL 4 SECOND), 0);

-- Símbolo de las monedas más comunes ya cargadas (solo si aún no tienen uno).
UPDATE xplaya_moneda SET simbolo = '$' WHERE codigo = 'CLP' AND (simbolo IS NULL OR simbolo = '');
UPDATE xplaya_moneda SET simbolo = 'US$' WHERE codigo = 'USD' AND (simbolo IS NULL OR simbolo = '');
UPDATE xplaya_moneda SET simbolo = '€' WHERE codigo = 'EUR' AND (simbolo IS NULL OR simbolo = '');

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('lbl-mon-simbolo-es', 'Moneda.simbolo', 'es_ES', 'Símbolo'),
    ('en-a8ce976d0e2b361d', 'Moneda.simbolo', 'en_US', 'Symbol');

-- Etiquetas del selector de moneda pegado al monto.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-2e7ff816731e2337', 'Ui.selectorDeMoneda', 'en_US', 'Currency selector'),
    ('en-2011ff0a807ab5f6', 'Ui.moneda', 'en_US', 'Currency');
