-- 83 - Reglas automáticas: item de menú de la pantalla de administración,
-- dentro del grupo de Administración. No es idempotente: si el item ya existe,
-- el comando falla. Si tu instalación nunca cargó el menú de seed_demo.sql,
-- agrega el item a mano desde /admin/menu (ruta xplaya_admin_automations).

INSERT INTO xplaya_menu_item
    (id, parent_id, kind, entity_type, route_name, active_route_prefix, label_key, label_default, icon, requires_admin, visible, sort_order)
VALUES
    ('menu-admin-automations', 'menu-admin', 'route', NULL, 'xplaya_admin_automations', 'xplaya_admin_automation', 'Admin.automations', 'Reglas automáticas', 'bolt', 1, 1, 7);
