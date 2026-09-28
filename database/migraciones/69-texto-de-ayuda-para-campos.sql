-- 69 - Texto de ayuda ("?") opcional para campos de entidades (B044)
-- Ver docs/69-texto-de-ayuda-para-campos.md para el detalle completo del
-- cambio de codigo. Este archivo es el SQL exacto para traer una base YA
-- EXISTENTE al dia - database/schema.sql ya refleja la forma final para
-- una instalacion nueva.
--
-- Idempotencia: NO - un ALTER TABLE ADD COLUMN falla si la columna ya
-- existe. Correr una sola vez por base.
--
-- Ningun dato existente necesita tocarse: la columna nueva nace NULL
-- para toda fila ya existente, y NULL significa "sin texto de ayuda" -
-- ningun campo ya creado cambia de comportamiento.
--
-- Reemplazar el prefijo de tabla `xplaya_` si tu instalacion usa otro
-- (TableNaming::physical(), instruccion 12).

ALTER TABLE xplaya_field_definition
    ADD COLUMN help_text VARCHAR(500) NULL AFTER validation_pattern;
