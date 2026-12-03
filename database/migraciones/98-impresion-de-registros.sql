-- 98 - Impresion de registros con plantillas (PDF).
-- Ver docs/98-impresion-de-registros.md. database/schema.sql ya refleja la forma
-- final para una instalacion nueva.
--
-- 1. Crea xplaya_print_template (CREATE TABLE IF NOT EXISTS: se puede repetir).
-- 2. Agrega el item de menu "Plantillas de impresion" dentro de Administracion.
--    Este INSERT NO es idempotente: si el item ya existe, falla. Si tu
--    instalacion nunca cargo el menu de seed_demo.sql, agrega el item a mano
--    desde /admin/menu (ruta xplaya_admin_print_templates).
--
-- El permiso `print` no necesita SQL: se activa por rol desde
-- /admin/permissions/roles/{rol}. Reemplazar el prefijo `xplaya_` si tu
-- instalacion usa otro.

CREATE TABLE IF NOT EXISTS xplaya_print_template (
    id                VARCHAR(24)   NOT NULL,
    entity_name       VARCHAR(100)  NOT NULL,
    name              VARCHAR(150)  NOT NULL,
    header_html       MEDIUMTEXT    NULL,
    body              MEDIUMTEXT    NOT NULL,
    footer_html       MEDIUMTEXT    NULL,
    paper_size        VARCHAR(10)   NOT NULL DEFAULT 'A4',
    orientation       VARCHAR(10)   NOT NULL DEFAULT 'portrait',
    header_height     INT           NOT NULL DEFAULT 25,
    footer_height     INT           NOT NULL DEFAULT 20,
    file_name_pattern VARCHAR(150)  NULL,
    is_active         TINYINT(1)    NOT NULL DEFAULT 1,
    sort_order        INT           NOT NULL DEFAULT 0,
    created_at        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted           TINYINT(1)    NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_print_template_entity (entity_name, is_active, deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO xplaya_menu_item
    (id, parent_id, kind, entity_type, route_name, active_route_prefix, label_key, label_default, icon, requires_admin, visible, sort_order)
VALUES
    ('menu-admin-print-tpl', 'menu-admin', 'route', NULL, 'xplaya_admin_print_templates', 'xplaya_admin_print_template', 'Admin.printTemplates', 'Plantillas de impresión', 'printer', 1, 1, 8);
