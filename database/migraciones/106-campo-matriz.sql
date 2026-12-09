-- 106 - Campo "Matriz": una lista de filas con columnas con nombre,
-- guardada como JSON. Esta columna guarda las columnas de cada campo
-- matriz; el dato de cada registro vive en la columna JSON del propio campo.
--
-- Idempotencia: NO - un ALTER TABLE ADD COLUMN falla si la columna ya
-- existe. Correr una sola vez por base. Ningun dato existente cambia.
--
-- Cambia xplaya_ por tu prefijo si instalaste con otro.

ALTER TABLE xplaya_field_definition
    ADD COLUMN matrix_columns JSON NULL AFTER date_precision;
