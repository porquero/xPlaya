-- 119 - La actividad de los registros como entidad de solo lectura (RecordActivity),
-- para usarla como origen de un informe y llevarla a un panel.
-- Sin cambio de esquema. El permiso de lectura es solo del rol Administrator:
-- quien pueda leer esta entidad ve el historial completo, sin filtrar por registro.
-- Repetible (INSERT IGNORE).

INSERT IGNORE INTO xplaya_entity_type (name, is_custom) VALUES ('RecordActivity', 0);

INSERT IGNORE INTO xplaya_role_permission (role_id, entity_type, action, access_level, created_at, modified_at, deleted)
VALUES ('role-admin', 'RecordActivity', 'read', 'all', NOW(), NOW(), 0);

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('es-0acd3bfff745f93e', 'RecordActivity', 'es_ES', 'Actividad'),
    ('en-b65c2b2f8a4d30a0', 'RecordActivity', 'en_US', 'Activity'),
    ('es-f015e92e54759878', 'RecordActivity.plural', 'es_ES', 'Actividad'),
    ('en-93c86da258a593fa', 'RecordActivity.plural', 'en_US', 'Activity'),
    ('es-511dbd15c82b9d17', 'RecordActivity.parentType', 'es_ES', 'Entidad'),
    ('en-eb347580b8b57a2b', 'RecordActivity.parentType', 'en_US', 'Entity'),
    ('es-162d6bd221d03934', 'RecordActivity.parentId', 'es_ES', 'Registro'),
    ('en-8cb95ffa195234b3', 'RecordActivity.parentId', 'en_US', 'Record'),
    ('es-4bd699285bff8923', 'RecordActivity.kind', 'es_ES', 'Movimiento'),
    ('en-781eb6935390c4a1', 'RecordActivity.kind', 'en_US', 'Action'),
    ('es-3c72eede14069400', 'RecordActivity.actorUserId', 'es_ES', 'Persona'),
    ('en-d352d4c584635b38', 'RecordActivity.actorUserId', 'en_US', 'Person'),
    ('es-685f9b39f54d0f75', 'RecordActivity.body', 'es_ES', 'Detalle'),
    ('en-528a271fbb7f04f9', 'RecordActivity.body', 'en_US', 'Detail'),
    ('es-f47571750c97b813', 'RecordActivity.createdAt', 'es_ES', 'Fecha'),
    ('en-93db793506c65cad', 'RecordActivity.createdAt', 'en_US', 'Date');
