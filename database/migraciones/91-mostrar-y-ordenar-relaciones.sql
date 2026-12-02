-- Mostrar/ocultar y ordenar los paneles de registros relacionados por entidad padre.
-- NO es idempotente: un ADD COLUMN falla si la columna ya existe; correr una sola vez.
-- (Cambiar xplaya_ por el prefijo de la instalacion si es distinto.)
ALTER TABLE xplaya_relation_button_layout
    ADD COLUMN visible TINYINT(1) NOT NULL DEFAULT 1 AFTER show_attach_button,
    ADD COLUMN sort_position INT NULL AFTER visible;
