-- Quita los botones de accion antiguos (un campo Lista con campo de respuesta)
-- en cualquier entidad. Solo quedan los de tipo "Botones de accion".
-- Ambos campos se borran de forma logica: sus columnas y datos se conservan.
-- No es idempotente: la ultima sentencia borra una columna.

-- Primero los campos de respuesta, mientras la columna que los nombra existe.
UPDATE xplaya_field_definition r
JOIN xplaya_field_definition p
  ON p.entity_definition_id = r.entity_definition_id AND p.actions_target = r.logical_name AND p.deleted = 0
SET r.deleted = 1, r.modified_at = NOW()
WHERE r.deleted = 0;

UPDATE xplaya_field_definition SET deleted = 1, modified_at = NOW() WHERE actions_target IS NOT NULL AND deleted = 0;

ALTER TABLE xplaya_field_definition DROP COLUMN actions_target;
