-- 105 - Informes, graficos y tableros.
-- Ver docs/105-informes-y-graficos.md. database/schema.sql ya refleja la forma
-- final para una instalacion nueva.
--
-- 1. Crea las cinco tablas (CREATE TABLE IF NOT EXISTS: se puede repetir).
-- 2. Agrega los items de menu "Informes" y "Tableros" dentro de Administracion.
--    Estos INSERT NO son idempotentes: si un item ya existe, fallan. Si tu
--    instalacion nunca cargo el menu de seed_demo.sql, agregalos a mano desde
--    /admin/menu (rutas xplaya_admin_reports y xplaya_admin_dashboards).
--
-- Reemplazar el prefijo `xplaya_` si tu instalacion usa otro.

CREATE TABLE IF NOT EXISTS xplaya_report (
    id          VARCHAR(24)  NOT NULL,
    name        VARCHAR(150) NOT NULL,
    entity_name VARCHAR(100) NOT NULL,
    definition  MEDIUMTEXT   NOT NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted     TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_report_entity (entity_name, deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS xplaya_dashboard (
    id          VARCHAR(24)  NOT NULL,
    name        VARCHAR(150) NOT NULL,
    sort_order  INT          NOT NULL DEFAULT 0,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted     TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_dashboard_order (deleted, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS xplaya_dashboard_role (
    dashboard_id VARCHAR(24) NOT NULL,
    role_id      VARCHAR(24) NOT NULL,
    deleted      TINYINT(1)  NOT NULL DEFAULT 0,
    PRIMARY KEY (dashboard_id, role_id),
    KEY idx_dashboard_role_role (role_id, deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS xplaya_dashboard_panel (
    id           VARCHAR(24)  NOT NULL,
    dashboard_id VARCHAR(24)  NOT NULL,
    kind         VARCHAR(30)  NOT NULL,
    config       MEDIUMTEXT   NOT NULL,
    sort_order   INT          NOT NULL DEFAULT 0,
    width        INT          NOT NULL DEFAULT 6,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted      TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_dashboard_panel_dashboard (dashboard_id, deleted, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS xplaya_report_placement (
    id          VARCHAR(24)  NOT NULL,
    report_id   VARCHAR(24)  NOT NULL,
    destination VARCHAR(20)  NOT NULL,
    entity_name VARCHAR(100) NOT NULL,
    sort_order  INT          NOT NULL DEFAULT 0,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted     TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_report_placement_lookup (entity_name, destination, deleted, sort_order),
    KEY idx_report_placement_report (report_id, deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO xplaya_menu_item
    (id, parent_id, kind, entity_type, route_name, active_route_prefix, label_key, label_default, icon, requires_admin, visible, sort_order)
VALUES
    ('menu-admin-reports', 'menu-admin', 'route', NULL, 'xplaya_admin_reports', 'xplaya_admin_report', 'Admin.reports', 'Informes', 'chart-bar', 1, 1, 10),
    ('menu-admin-dashboards', 'menu-admin', 'route', NULL, 'xplaya_admin_dashboards', 'xplaya_admin_dashboard', 'Admin.dashboards', 'Tableros', 'layout-dashboard', 1, 1, 11);
