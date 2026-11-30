-- Dependencia dinámica de campos: reglas "este campo solo se muestra / es
-- obligatorio cuando aquel campo tiene tal valor". Se corre UNA sola vez: un
-- CREATE TABLE sin IF NOT EXISTS falla si se repite. Si instalaste con un
-- prefijo de tablas distinto de "xplaya_", cambia el nombre de la tabla.

CREATE TABLE xplaya_field_dependency (
    id                VARCHAR(24)  NOT NULL,
    entity_name       VARCHAR(100) NOT NULL,
    target_field      VARCHAR(60)  NOT NULL,
    effect            VARCHAR(10)  NOT NULL,
    controller_field  VARCHAR(60)  NOT NULL,
    operator          VARCHAR(10)  NOT NULL,
    `values`          JSON         NULL,
    created_at        DATETIME     NOT NULL,
    modified_at       DATETIME     NOT NULL,
    deleted           TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_field_dependency_entity (entity_name, deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
