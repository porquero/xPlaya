-- 87 - Campo de solo lectura: columna nueva read_only en
-- xplaya_field_definition. No es idempotente: si la columna ya existe, el
-- comando falla. Si instalaste con un prefijo de tablas distinto de
-- "xplaya_", cambia el nombre de la tabla.

ALTER TABLE xplaya_field_definition
    ADD COLUMN read_only TINYINT(1) NOT NULL DEFAULT 0 AFTER default_expression;
