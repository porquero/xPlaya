-- Zona horaria del sistema (admin/settings). Se corre UNA sola vez: un
-- ALTER TABLE que agrega una columna falla si se repite. Si instalaste con
-- un prefijo de tablas distinto de "xplaya_", cambia el nombre de la tabla.
--
-- Un valor NULL deja la zona del servidor. Los datos ya guardados no se
-- convierten: se interpretan en la zona que se configure.

ALTER TABLE xplaya_system_setting
    ADD COLUMN time_zone VARCHAR(64) NULL AFTER time_format;
