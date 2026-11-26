-- 83 - Reglas automáticas: cada ejecución guarda la instantánea del cambio que
-- la disparó (el registro antes y después), para poder reintentarla desde el
-- paso que falló con los mismos valores. No es idempotente: si la columna ya
-- existe, el comando falla. Las ejecuciones ya registradas quedan con NULL y
-- no se pueden reintentar.

ALTER TABLE xplaya_automation_run
    ADD COLUMN change_snapshot MEDIUMTEXT NULL AFTER error_message;
