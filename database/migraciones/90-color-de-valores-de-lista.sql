-- Color opcional por valor del catalogo de un campo Lista.
-- NO es idempotente: un ADD COLUMN falla si la columna ya existe; correr una sola vez.
-- (Cambiar xplaya_ por el prefijo de la instalacion si es distinto.)
ALTER TABLE xplaya_field_enum_value
    ADD COLUMN color VARCHAR(7) NULL AFTER label;
