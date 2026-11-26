-- 83 - Motor de reglas automáticas: el actor "Sistema".
-- Crea el usuario de servicio 'user-system' (sin contraseña ni token: nadie
-- puede iniciar sesión con él), el rol sintético 'role-system' y le da acceso
-- total a TODAS las entidades que existan en este momento, más el permiso
-- global de asignación. Las entidades que se creen después reciben su acceso
-- solas, porque el rol lleva grants_full_entity_access = 1.
--
-- No es idempotente: si ya existe un rol o un usuario con esos ids o con el
-- nombre 'Sistema' / el correo system@xplaya.invalid, el comando falla.
-- Renombra lo existente antes de correrlo.

INSERT INTO xplaya_user (id, name, email, user_type)
VALUES ('user-system', 'Sistema', 'system@xplaya.invalid', 'service');

INSERT INTO xplaya_role (id, name, description, is_synthetic, grants_full_entity_access)
VALUES ('role-system', 'Sistema', 'Rol del usuario Sistema, con el que corren las reglas automáticas. No se asigna a personas.', 1, 1);

INSERT INTO xplaya_user_role (user_id, role_id) VALUES ('user-system', 'role-system');

INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level)
SELECT 'role-system', et.name, a.action, 'all'
FROM xplaya_entity_type et
JOIN (SELECT 'create' AS action UNION SELECT 'read' UNION SELECT 'edit' UNION SELECT 'delete') a ON 1=1;

INSERT INTO xplaya_role_permission_global (role_id, permission, value) VALUES ('role-system', 'assignment', 'all');
