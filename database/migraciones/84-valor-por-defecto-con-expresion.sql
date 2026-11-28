-- 84 - Valor por defecto calculado con una expresión: columna nueva
-- default_expression en xplaya_field_definition. No es idempotente: si la
-- columna ya existe, el comando falla.

ALTER TABLE xplaya_field_definition
    ADD COLUMN default_expression VARCHAR(500) NULL AFTER help_text;
