-- 66 · Entidad editable por defecto: listado manda directo a Editar (B039)
-- Ver docs/66-entidad-editable-por-defecto.md para el detalle completo
-- del cambio de codigo. Este archivo es el SQL exacto para traer una base
-- YA EXISTENTE al dia - database/schema.sql ya refleja la forma final
-- para una instalacion nueva.
--
-- Idempotencia: NO - un ALTER TABLE ADD COLUMN falla si la columna ya
-- existe. Correr una sola vez por base.
--
-- Reemplazar el prefijo de tabla `xplaya_` si tu instalacion usa otro
-- (TableNaming::physical(), instruccion 12).

ALTER TABLE xplaya_entity_definition
    ADD COLUMN edit_by_default TINYINT(1) NOT NULL DEFAULT 0 AFTER is_customizable;
