-- 112 - Responder botones de accion pasa a ser un permiso global del rol.
-- Sin el, nadie responde botones (salvo el administrador unico). Se le da al
-- rol Administrator para que no pierda lo que ya hacia; los demas roles se
-- activan desde /admin/permissions. Solo inserta, sin pisar nada: se puede
-- correr mas de una vez.

INSERT IGNORE INTO xplaya_role_permission_global (role_id, permission, value)
SELECT 'role-admin', 'actionAnswer', 'yes'
WHERE EXISTS (SELECT 1 FROM xplaya_role WHERE id = 'role-admin');
