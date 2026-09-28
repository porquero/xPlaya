-- 72 · Botones opcionales del panel de registros relacionados (B048)
-- Ver docs/72-botones-opcionales-en-panel-de-relaciones.md para el
-- detalle completo del cambio de codigo. Este archivo es el SQL exacto
-- para traer una base YA EXISTENTE al dia - database/schema.sql ya
-- refleja la forma final para una instalacion nueva.
--
-- Idempotencia: NO - un ALTER TABLE que agrega columnas o un CREATE TABLE
-- fallan si ya existen. Correr una sola vez por base.
--
-- Reemplazar el prefijo de tabla `xplaya_` si tu instalacion usa otro
-- (TableNaming::physical(), instruccion 12).

ALTER TABLE xplaya_entity_small_list_layout
    ADD COLUMN show_create_button TINYINT(1) NULL AFTER columns,
    ADD COLUMN show_attach_button TINYINT(1) NULL AFTER show_create_button;

CREATE TABLE xplaya_relation_button_layout (
    parent_entity       VARCHAR(100) NOT NULL,
    relation_name       VARCHAR(100) NOT NULL,
    show_create_button  TINYINT(1)   NULL,
    show_attach_button  TINYINT(1)   NULL,
    created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (parent_entity, relation_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
