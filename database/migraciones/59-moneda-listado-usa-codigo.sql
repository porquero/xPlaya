-- 59 · Moneda: "codigo" como campo etiqueta de la vista lista (B036, ajuste)
-- Ver docs/59-moneda-listado-usa-codigo.md para el detalle completo del
-- cambio. Este archivo es el SQL exacto para traer una base YA EXISTENTE
-- al dia - database/schema.sql y database/seed_demo.sql ya reflejan la
-- forma final para una instalacion nueva.
--
-- Pedido de Cristian, verbatim: "Cambia el listado del campo moneda y usa
-- el codigo para mostrar en las opciones". Guarda una fila en
-- xplaya_entity_list_layout (B040) para la entidad Moneda, poniendo
-- "codigo" primero - listFields[0] es, desde B040, el campo que
-- representa un registro en cualquier <select>/etiqueta que lo necesite
-- (el selector de moneda de un Campo tipo Moneda, la "Configuracion
-- general" del sistema, cualquier relacion BelongsTo futura a Moneda), no
-- solo la vista lista de /entities/Moneda. "detail" (texto libre) queda
-- fuera, mismo criterio que AccountDefinition excluye su "description".
--
-- Idempotencia: SI (ON DUPLICATE KEY UPDATE, mismo patron que
-- PdoListLayoutGateway::save()) - correr esto sobre una base que ya tenga
-- esta fila simplemente la deja igual.
--
-- Reemplazar el prefijo de tabla `xplaya_` si tu instalacion usa otro
-- (TableNaming::physical(), instruccion 12).

INSERT INTO xplaya_entity_list_layout (entity_name, columns, created_at, modified_at)
VALUES ('Moneda', '["codigo","name","tasaConversion"]', NOW(), NOW())
ON DUPLICATE KEY UPDATE
    columns = VALUES(columns),
    modified_at = NOW();
