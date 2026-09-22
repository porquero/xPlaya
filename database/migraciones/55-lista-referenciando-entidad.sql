-- 55 · Campo Lista: opción de referenciar una entidad para poblar las
-- opciones (lookup dinámico), en vez del catálogo estático de B007 (B034)
-- Ver docs/55-lista-referenciando-entidad.md para el detalle completo del
-- cambio de código. Este archivo es el SQL exacto para traer una base YA
-- EXISTENTE al día - database/schema.sql ya refleja la forma final para
-- una instalación nueva.
--
-- Idempotencia: NO - un ALTER TABLE ADD COLUMN falla si la columna ya
-- existe. Correr una sola vez por base.
--
-- Reemplazar el prefijo de tabla `xplaya_` si tu instalación usa otro
-- (TableNaming::physical(), instrucción 12).

ALTER TABLE xplaya_field_definition
    ADD COLUMN enum_source_entity VARCHAR(60) NULL AFTER format;
