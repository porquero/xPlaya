-- 95 · Ids de campo sembrados por SQL que no pueden chocar
-- Ver docs/95-ids-de-campos-sembrados.md. Repara una base donde el INSERT de los
-- campos de Parameter (migracion 93) fallo por clave primaria duplicada y
-- dejo la entidad sin campos: sin campos no hay nada que crear, asi que
-- /entities/Parameter no muestra el boton "Nuevo" aunque el rol tenga permiso.
--
-- Que hace:
--   1. Si Parameter ya tiene campos con los ids viejos (fd-par-*), los pasa a
--      los nuevos (fd-parameter-*) sin tocar nada mas de la fila (etiquetas de
--      ayuda, color, requerido... se conservan).
--   2. Crea los cuatro campos que falten (name, detail, code, value), con los
--      ids nuevos y atados a la entidad Parameter por su nombre.
--   3. Crea la vista lista ["name","code","value"] si no existe.
--
-- Idempotencia: SI. No hay ALTER y cada paso solo actua si falta algo: se puede
-- correr dos veces, o sobre una base que nunca tuvo el problema, sin duplicar
-- ni pisar filas. Los ids de Account, Contact y Moneda de una base ya instalada
-- NO se renombran: solo importan al momento de sembrar, y una base instalada ya
-- los tiene.
--
-- Reemplazar el prefijo de tabla `xplaya_` si tu instalacion usa otro.

UPDATE xplaya_field_definition SET id = 'fd-parameter-name'
WHERE id = 'fd-par-name' AND entity_definition_id = (SELECT id FROM xplaya_entity_definition WHERE name = 'Parameter' AND deleted = 0);
UPDATE xplaya_field_definition SET id = 'fd-parameter-detail'
WHERE id = 'fd-par-detail' AND entity_definition_id = (SELECT id FROM xplaya_entity_definition WHERE name = 'Parameter' AND deleted = 0);
UPDATE xplaya_field_definition SET id = 'fd-parameter-code'
WHERE id = 'fd-par-code' AND entity_definition_id = (SELECT id FROM xplaya_entity_definition WHERE name = 'Parameter' AND deleted = 0);
UPDATE xplaya_field_definition SET id = 'fd-parameter-value'
WHERE id = 'fd-par-value' AND entity_definition_id = (SELECT id FROM xplaya_entity_definition WHERE name = 'Parameter' AND deleted = 0);

-- INSERT IGNORE: una fila que ya existe (mismo id, o mismo campo en la misma
-- entidad) se salta sin error. created_at escalonado: name debe quedar primero.
INSERT IGNORE INTO xplaya_field_definition
    (id, entity_definition_id, logical_name, column_name, field_type, format, nullable, default_value, required, required_default, is_personal_data, is_ready, deprecated, created_at, modified_at, deleted)
VALUES
    ('fd-parameter-name',   (SELECT id FROM xplaya_entity_definition WHERE name = 'Parameter' AND deleted = 0), 'name',   'name',   'string', NULL, 1, NULL, 0, NULL, 0, 1, 0, NOW(), NOW(), 0),
    ('fd-parameter-detail', (SELECT id FROM xplaya_entity_definition WHERE name = 'Parameter' AND deleted = 0), 'detail', 'detail', 'text',   NULL, 1, NULL, 0, NULL, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 1 SECOND), DATE_ADD(NOW(), INTERVAL 1 SECOND), 0),
    ('fd-parameter-code',   (SELECT id FROM xplaya_entity_definition WHERE name = 'Parameter' AND deleted = 0), 'code',   'code',   'string', NULL, 1, NULL, 0, NULL, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 2 SECOND), DATE_ADD(NOW(), INTERVAL 2 SECOND), 0),
    ('fd-parameter-value',  (SELECT id FROM xplaya_entity_definition WHERE name = 'Parameter' AND deleted = 0), 'value',  'value',  'string', NULL, 1, NULL, 0, NULL, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 3 SECOND), DATE_ADD(NOW(), INTERVAL 3 SECOND), 0);

INSERT IGNORE INTO xplaya_entity_list_layout (entity_name, columns, created_at, modified_at) VALUES
    ('Parameter', '["name","code","value"]', NOW(), NOW());
