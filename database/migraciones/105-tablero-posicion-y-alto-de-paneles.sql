-- 105 - Tablero: posicion y alto de cada panel (informes y graficos, fase 4).
-- Ver docs/105-informes-y-graficos.md. database/schema.sql ya refleja la forma
-- final para una instalacion nueva.
--
-- Cada panel gana un alto (en filas de la grilla) y, opcionalmente, su columna
-- y fila. Un panel sin posicion (grid_x/grid_y en NULL) se acomoda solo, de
-- izquierda a derecha segun su orden, hasta que se guarde la distribucion del
-- tablero desde la pantalla de edicion.
--
-- NO es idempotente: un ADD COLUMN falla si la columna ya existe.
-- Reemplazar el prefijo `xplaya_` si tu instalacion usa otro.

ALTER TABLE xplaya_dashboard_panel
    ADD COLUMN height INT NOT NULL DEFAULT 4 AFTER width,
    ADD COLUMN grid_x INT NULL AFTER height,
    ADD COLUMN grid_y INT NULL AFTER grid_x;
