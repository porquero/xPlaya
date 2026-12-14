-- 117 - Vista global de actividad de los registros (/admin/activity).
-- Sin cambio de esquema: agrega el item de menu en Administracion (INSERT IGNORE,
-- no pisa uno que ya exista) y las etiquetas en ingles.

INSERT IGNORE INTO xplaya_menu_item
    (id, parent_id, kind, entity_type, route_name, active_route_prefix, label_key, label_default, icon, requires_admin, visible, sort_order)
VALUES
    ('menu-admin-activity', 'menu-admin', 'route', NULL, 'xplaya_admin_activity', 'xplaya_admin_activity', 'Admin.activity', 'Actividad', 'history', 1, 1, 12);

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-a4118eeeb0bda8c3', 'Ui.actividad', 'en_US', 'Activity'),
    ('en-4b653f1da63a4fcf', 'Ui.actividadDeLosRegistros', 'en_US', 'Record activity'),
    ('en-ca3921073b0e784a', 'Ui.comentario', 'en_US', 'Comment'),
    ('en-a265b738b6dc824c', 'Ui.comentarioDeRegla', 'en_US', 'Comment from a rule'),
    ('en-03da5cc482bdae10', 'Ui.filtrar', 'en_US', 'Filter'),
    ('en-e50be46276f2d6a2', 'Ui.movimiento', 'en_US', 'Action'),
    ('en-f5b4704f27e09661', 'Ui.persona', 'en_US', 'Person'),
    ('en-a2ba0f974b9ade16', 'Admin.activity', 'en_US', 'Activity');
