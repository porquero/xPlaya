-- 64 · Layout: menu desplegable + dos configuraciones nuevas, smallList y
-- smallDetail (B041)
-- Ver docs/64-layout-small-list-y-small-detail.md para el detalle completo
-- del cambio de codigo. Este archivo es el SQL exacto para traer una base
-- YA EXISTENTE al dia - database/schema.sql ya refleja la forma final
-- para una instalacion nueva.
--
-- Idempotencia: NO - un CREATE TABLE falla si la tabla ya existe. Correr
-- una sola vez por base.
--
-- Reemplazar el prefijo de tabla `xplaya_` si tu instalacion usa otro
-- (TableNaming::physical(), instruccion 12).

CREATE TABLE xplaya_entity_small_list_layout (
    entity_name  VARCHAR(100) NOT NULL,
    columns      JSON         NOT NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (entity_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xplaya_entity_small_detail_layout (
    entity_name  VARCHAR(100) NOT NULL,
    layout       JSON         NOT NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (entity_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
