-- 107 - Matriz como botones de accion: marca una matriz cuyas filas son
-- acciones (codigo, etiqueta, seleccionado + columnas extra).
--
-- Idempotencia: NO - un ALTER TABLE ADD COLUMN falla si la columna ya
-- existe. Correr una sola vez por base. Cambia xplaya_ por tu prefijo si
-- instalaste con otro.

ALTER TABLE xplaya_field_definition
    ADD COLUMN matrix_actions TINYINT(1) NOT NULL DEFAULT 0 AFTER matrix_columns;
