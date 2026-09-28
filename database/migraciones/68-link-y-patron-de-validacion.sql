-- 68 - Campo "Link" con plantillas (mailto/tel/url/whatsapp) y patron de
-- validacion (regex) para campos de texto (B035)
-- Ver docs/68-link-con-plantillas-y-patron-de-validacion.md para el
-- detalle completo del cambio de codigo. Este archivo es el SQL exacto
-- para traer una base YA EXISTENTE al dia - database/schema.sql ya
-- refleja la forma final para una instalacion nueva.
--
-- Idempotencia: NO - un ALTER TABLE ADD COLUMN falla si la columna ya
-- existe. Correr una sola vez por base.
--
-- Ningun dato existente necesita tocarse: `format = 'url'` (la vieja
-- "Web", Access\Meta\FieldFormat::Url) sigue siendo un valor de storage
-- valido bajo el nuevo nombre de caso Link - NULL en `link_template`
-- para esas filas se trata, en cada consumidor, como si fuera 'url'
-- (el comportamiento que ya tenian). Las dos columnas nuevas nacen NULL
-- para toda fila ya existente.
--
-- Reemplazar el prefijo de tabla `xplaya_` si tu instalacion usa otro
-- (TableNaming::physical(), instruccion 12).

ALTER TABLE xplaya_field_definition
    ADD COLUMN link_template      VARCHAR(20)  NULL AFTER format,
    ADD COLUMN validation_pattern VARCHAR(255) NULL AFTER link_template;
