-- 58 · "Campo tipo Moneda" en entidades (B036, fase 2)
-- Ver docs/58-campo-tipo-moneda.md para el detalle completo del cambio de
-- codigo. Este archivo es el SQL exacto para traer una base YA EXISTENTE
-- al dia - database/schema.sql ya refleja la forma final para una
-- instalacion nueva.
--
-- A diferencia de la migracion 57, esta NO agrega datos de un modulo
-- nuevo: agrega una sola columna de metadata que el motor necesita para
-- que "Agregar campo" pueda ofrecer la opcion "Moneda". El bundle de tres
-- campos que esa opcion crea (monto Decimal + monedaId Lista-con-fuente +
-- montoConvertido calculado) se provisiona en caliente, entidad por
-- entidad, desde /admin/schema - no hay filas que insertar aca para eso.
--
-- Idempotencia: NO - un ADD COLUMN falla si la columna ya existe. Correr
-- una sola vez por base.
--
-- Reemplazar el prefijo de tabla `xplaya_` si tu instalacion usa otro
-- (TableNaming::physical(), instruccion 12).

-- 1. Columna de metadata: true marca un campo cuyo valor SIEMPRE lo
--    recalcula la formula de la entidad al guardar (xplaya_entity_formula,
--    B032) - nunca un dato que el propio usuario tipea. Ver el comentario
--    identico en database/schema.sql, tabla xplaya_field_definition.
ALTER TABLE xplaya_field_definition
    ADD COLUMN is_computed TINYINT(1) NOT NULL DEFAULT 0 AFTER required_default;
