-- 92 · Quitar is_computed: un campo calculado es un campo de solo lectura
-- que la formula de la entidad llena.
-- Paso 1 (repetible): lo que estaba marcado como calculado pasa a solo lectura.
-- Paso 2 (NO repetible): DROP COLUMN falla si la columna ya no existe; correr una sola vez
-- y siempre DESPUES del paso 1.
-- (Cambiar xplaya_ por el prefijo de la instalacion si es distinto.)
UPDATE xplaya_field_definition SET read_only = 1 WHERE is_computed = 1;

ALTER TABLE xplaya_field_definition DROP COLUMN is_computed;
