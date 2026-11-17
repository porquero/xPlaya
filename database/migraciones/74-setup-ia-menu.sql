-- 74 - Setup IA (B051, docs/78): item de menu "Setup IA" dentro del grupo de
-- Administracion (menu-admin). No cambia ninguna tabla.
--
-- Si tu instalacion nunca corrio el INSERT de xplaya_menu_item de
-- seed_demo.sql, agrega el item a mano desde /admin/menu: tipo "Ruta",
-- ruta xplaya_admin_setup_ia, solo administradores.
INSERT INTO xplaya_menu_item
    (id, parent_id, kind, entity_type, route_name, active_route_prefix, label_key, label_default, icon, requires_admin, visible, sort_order)
VALUES
    ('menu-admin-setup-ia', 'menu-admin', 'route', NULL, 'xplaya_admin_setup_ia', 'xplaya_admin_setup_ia', 'Admin.setupIa', 'Setup IA', 'sparkles', 1, 1, 6);
