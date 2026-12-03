-- 94 · Historial de actividad de un registro
-- Ver docs/94-historial-de-actividad.md para el detalle. Este archivo es el
-- SQL exacto para traer una base YA EXISTENTE al dia - database/schema.sql ya
-- refleja la forma final para una instalacion nueva.
--
-- 1. Crea xplaya_record_activity: que le paso a un registro (creado,
--    modificado, borrado y, en una fase posterior, comentarios).
-- 2. Agrega xplaya_entity_definition.records_history, el interruptor por
--    entidad (activo por defecto), y lo apaga para las entidades de catalogo
--    Moneda y Parametro.
--
-- Idempotencia: NO - el ALTER TABLE falla si la columna ya existe (el CREATE
-- TABLE si es seguro de repetir). Correr una sola vez por base.
--
-- Reemplazar el prefijo de tabla `xplaya_` si tu instalacion usa otro.

CREATE TABLE IF NOT EXISTS xplaya_record_activity (
    id             VARCHAR(24)  NOT NULL,
    parent_type    VARCHAR(100) NOT NULL,
    parent_id      VARCHAR(24)  NOT NULL,
    kind           VARCHAR(20)  NOT NULL,
    actor_user_id  VARCHAR(24)  NOT NULL,
    rule_id        VARCHAR(24)  NULL,
    body           TEXT         NULL,
    changed_fields TEXT         NULL,
    created_at     DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    deleted        TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_record_activity_parent (parent_type, parent_id, deleted, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE xplaya_entity_definition
    ADD COLUMN records_history TINYINT(1) NOT NULL DEFAULT 1 AFTER edit_by_default;

UPDATE xplaya_entity_definition SET records_history = 0 WHERE name IN ('Moneda', 'Parametro');
