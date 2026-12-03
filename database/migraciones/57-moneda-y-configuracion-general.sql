-- 57 · Modulo de monedas + Configuracion general del sistema (B036)
-- Ver docs/57-moneda-y-configuracion-general.md para el detalle completo
-- del cambio de codigo. Este archivo es el SQL exacto para traer una base
-- YA EXISTENTE al dia - database/schema.sql y database/seed_demo.sql ya
-- reflejan la forma final para una instalacion nueva.
--
-- Idempotencia: NO - un CREATE TABLE/INSERT falla si la tabla/fila ya
-- existe. Correr una sola vez por base.
--
-- Reemplazar el prefijo de tabla `xplaya_` si tu instalacion usa otro
-- (TableNaming::physical(), instruccion 12).

-- 1. Tabla fisica de la nueva entidad Moneda.
CREATE TABLE xplaya_moneda (
    id               VARCHAR(24)   NOT NULL,
    name             VARCHAR(255)  NULL,
    detail           TEXT          NULL,
    codigo           VARCHAR(255)  NULL,
    tasa_conversion  DECIMAL(14,2) NULL,
    created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_by_id    VARCHAR(24)   NULL,
    modified_by_id   VARCHAR(24)   NULL,
    deleted          TINYINT(1)    NOT NULL DEFAULT 0,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Metadata que la vuelve una entidad reconocida por el motor, igual
--    que si un administrador la hubiera creado desde /admin/schema.
INSERT INTO xplaya_entity_type (name, is_custom) VALUES ('Moneda', 1);

INSERT INTO xplaya_entity_definition
    (id, name, table_name, supports_own_scope, supports_team_scope, is_customizable, is_ready, created_at, modified_at, deleted)
VALUES
    ('ed-moneda', 'Moneda', 'moneda', 0, 0, 1, 1, NOW(), NOW(), 0);

-- created_at escalonado a proposito: ver el comentario identico en
-- database/schema.sql seccion 5d (name debe quedar primero para seguir
-- siendo listFields[0], la convencion de etiqueta que usa todo el motor).
INSERT IGNORE INTO xplaya_field_definition
    (id, entity_definition_id, logical_name, column_name, field_type, format, nullable, default_value, required, required_default, is_personal_data, is_ready, deprecated, created_at, modified_at, deleted)
VALUES
    ('fd-moneda-name',   'ed-moneda', 'name',           'name',            'string',  NULL, 1, NULL, 0, NULL, 0, 1, 0, NOW(), NOW(), 0),
    ('fd-moneda-detail', 'ed-moneda', 'detail',         'detail',          'text',    NULL, 1, NULL, 0, NULL, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 1 SECOND), DATE_ADD(NOW(), INTERVAL 1 SECOND), 0),
    ('fd-moneda-codigo', 'ed-moneda', 'codigo',         'codigo',          'string',  NULL, 1, NULL, 0, NULL, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 2 SECOND), DATE_ADD(NOW(), INTERVAL 2 SECOND), 0),
    ('fd-moneda-tasa',   'ed-moneda', 'tasaConversion', 'tasa_conversion', 'decimal', NULL, 1, NULL, 0, NULL, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 3 SECOND), DATE_ADD(NOW(), INTERVAL 3 SECOND), 0);

-- 3. Alta automatica de permisos que SchemaSynchronizer::createEntity()
--    dispara para todo rol con grants_full_entity_access=1
--    (DefaultRolePermissionGateway::grantFullEntityAccess()) - Moneda se
--    sembro a mano en vez de por ese metodo, asi que este INSERT lo
--    reemplaza: sin esto, Moneda queda sembrada pero INACCESIBLE para
--    cualquier actor (el motor de permisos por fila/campo es
--    independiente de ROLE_ADMIN de Symfony). Ajusta 'role-admin' si en
--    tu base el rol con grants_full_entity_access=1 tiene otro id -
--    `SELECT id FROM xplaya_role WHERE grants_full_entity_access = 1`.
INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level, created_at, modified_at, deleted)
VALUES
    ('role-admin', 'Moneda', 'create', 'all', NOW(), NOW(), 0),
    ('role-admin', 'Moneda', 'read',   'all', NOW(), NOW(), 0),
    ('role-admin', 'Moneda', 'edit',   'all', NOW(), NOW(), 0),
    ('role-admin', 'Moneda', 'delete', 'all', NOW(), NOW(), 0);

-- 4. Configuracion general del sistema - fila unica, id fijo en 1.
CREATE TABLE xplaya_system_setting (
    id                TINYINT UNSIGNED NOT NULL DEFAULT 1,
    base_currency_id  VARCHAR(24) NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Default para que la instalacion arranque funcional: Peso Chileno
--    como moneda base. Cambialo desde /admin/settings, y cargá otras
--    monedas desde /entities/Moneda, cuando quieras.
INSERT INTO xplaya_moneda (id, name, detail, codigo, tasa_conversion, created_at, modified_at, deleted) VALUES
    ('moneda-clp', 'Peso Chileno', NULL, 'CLP', 1.00, NOW(), NOW(), 0);

INSERT INTO xplaya_system_setting (id, base_currency_id, created_at, modified_at) VALUES
    (1, 'moneda-clp', NOW(), NOW());

-- 6. Item de menu "Configuracion general" dentro del grupo de
--    Administracion ya existente (menu-admin) - si tu instalacion nunca
--    corrio el INSERT de xplaya_menu_item de seed_demo.sql, agregá el
--    item a mano desde /admin/menu en su lugar.
INSERT INTO xplaya_menu_item
    (id, parent_id, kind, entity_type, route_name, active_route_prefix, label_key, label_default, icon, requires_admin, visible, sort_order)
VALUES
    ('menu-admin-settings', 'menu-admin', 'route', NULL, 'xplaya_admin_settings', NULL, 'Admin.settings', 'Configuración general', 'settings-2', 1, 1, 5);
