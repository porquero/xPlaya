-- 96 · role-system sobre las entidades sembradas despues de la migracion 83
-- Ver docs/96-permisos-del-sistema-en-entidades-sembradas.md. La migracion 83
-- le dio acceso total a role-system solo sobre las entidades que existian en
-- ese momento; Parameter (migracion 93) y Moneda (57) se sembraron por SQL
-- despues, sin pasar por createEntity(), y nadie le dio permisos. Resultado:
-- una regla automatica con lookup('Parameter', ...) falla con "Access denied:
-- read on Parameter", porque las reglas corren como Sistema.
--
-- Da create/read/edit/delete 'all' a role-system sobre toda entidad del
-- catalogo que todavia no tenga esa accion declarada.
--
-- Idempotencia: SI. Solo inserta lo que falta; correrla dos veces no duplica.
-- No hay ALTER.
--
-- Reemplazar el prefijo de tabla `xplaya_` si tu instalacion usa otro.

INSERT INTO xplaya_role_permission (role_id, entity_type, action, access_level, created_at, modified_at, deleted)
SELECT 'role-system', et.name, a.action, 'all', NOW(), NOW(), 0
FROM xplaya_entity_type et
JOIN (SELECT 'create' AS action UNION SELECT 'read' UNION SELECT 'edit' UNION SELECT 'delete') a ON 1=1
WHERE NOT EXISTS (
    SELECT 1 FROM xplaya_role_permission rp
    WHERE rp.role_id = 'role-system' AND rp.entity_type = et.name AND rp.action = a.action
);
