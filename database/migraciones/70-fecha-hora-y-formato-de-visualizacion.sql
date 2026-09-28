-- 70 - Campos "Fecha" y "Hora" con columna SQL propia (DATE/TIME,
-- distintas de "Fecha y hora"), precision "Solo mes y ano" para "Fecha", y
-- formato de visualizacion global de fecha/hora en listado/detalle,
-- configurable desde /admin/settings (B045)
-- Ver docs/70-fecha-hora-y-formato-de-visualizacion.md para el detalle
-- completo del cambio de codigo. Este archivo es el SQL exacto para traer
-- una base YA EXISTENTE al dia - database/schema.sql ya refleja la forma
-- final para una instalacion nueva.
--
-- Idempotencia: NO - un ALTER TABLE ADD COLUMN falla si la columna ya
-- existe. Correr una sola vez por base.
--
-- Ningun dato existente necesita tocarse: las tres columnas nuevas nacen
-- NULL para toda fila ya existente. `date_precision` NULL en un campo
-- 'date' ya existente (imposible hoy - este es el cambio que introduce el
-- tipo) se trataria, igual, como 'full' en cualquier consumidor futuro.
-- `date_format`/`time_format` NULL significa "sin configurar" -
-- Admin\SystemSettingsAdministrator::getDateFormat()/getTimeFormat() caen
-- a un default (Ymd/H24) sin que haga falta ninguna fila sembrada.
--
-- Reemplazar el prefijo de tabla `xplaya_` si tu instalacion usa otro
-- (TableNaming::physical(), instruccion 12).

ALTER TABLE xplaya_field_definition
    ADD COLUMN date_precision VARCHAR(10) NULL AFTER help_text;

ALTER TABLE xplaya_system_setting
    ADD COLUMN date_format VARCHAR(10) NULL AFTER base_currency_id,
    ADD COLUMN time_format VARCHAR(10) NULL AFTER date_format;
