-- 89 - Campos de busqueda configurables por entidad
-- Ver docs/89-busqueda-configurable-por-entidad.md. Este archivo es el SQL
-- exacto para traer una base YA EXISTENTE al dia - database/schema.sql ya
-- refleja la forma final para una instalacion nueva.
--
-- Idempotencia: SI - usa CREATE TABLE IF NOT EXISTS.
-- Si usas un prefijo distinto de xplaya_, ajusta el nombre de la tabla.

CREATE TABLE IF NOT EXISTS xplaya_entity_search_layout (
    entity_name  VARCHAR(100) NOT NULL,
    fields       JSON         NOT NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (entity_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
