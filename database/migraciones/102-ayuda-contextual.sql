-- 102 - Ayuda contextual (panel lateral por pantalla).
-- Ver docs/102-ayuda-contextual.md. database/schema.sql ya refleja la forma
-- final para una instalacion nueva.
--
-- 1. Crea xplaya_help y xplaya_help_context (CREATE TABLE IF NOT EXISTS: se
--    puede repetir).
-- 2. Agrega el item de menu "Ayuda" dentro de Administracion. Este INSERT NO
--    es idempotente: si el item ya existe, falla. Si tu instalacion nunca
--    cargo el menu de seed_demo.sql, agrega el item a mano desde /admin/menu
--    (ruta xplaya_admin_help).
--
-- El permiso `helpManage` no necesita SQL: se activa por rol desde
-- /admin/permissions/roles/{rol}. Un administrador (isAdmin) gestiona la
-- ayuda sin necesitarlo. Reemplazar el prefijo `xplaya_` si tu instalacion
-- usa otro.

CREATE TABLE IF NOT EXISTS xplaya_help (
    id             VARCHAR(24)  NOT NULL,
    help_key       VARCHAR(60)  NOT NULL,
    title          VARCHAR(150) NOT NULL,
    summary        VARCHAR(300) NOT NULL DEFAULT '',
    roles          JSON         NOT NULL,
    entry_contexts JSON         NOT NULL,
    steps          JSON         NOT NULL,
    sort_order     INT          NOT NULL DEFAULT 0,
    next_key       VARCHAR(60)  NULL,
    origin         VARCHAR(10)  NOT NULL DEFAULT 'custom',
    seed_version   INT          NULL,
    local_version  INT          NOT NULL DEFAULT 0,
    is_active      TINYINT(1)   NOT NULL DEFAULT 1,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted        TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_help_key (help_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS xplaya_help_context (
    help_id VARCHAR(24)  NOT NULL,
    context VARCHAR(120) NOT NULL,
    PRIMARY KEY (help_id, context),
    KEY idx_help_context_context (context)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO xplaya_menu_item
    (id, parent_id, kind, entity_type, route_name, active_route_prefix, label_key, label_default, icon, requires_admin, visible, sort_order)
VALUES
    ('menu-admin-help', 'menu-admin', 'route', NULL, 'xplaya_admin_help', 'xplaya_admin_help', 'Admin.help', 'Ayuda', 'help-circle', 1, 1, 9);
