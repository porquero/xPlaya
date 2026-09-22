-- 53 · Fórmulas: un solo script, corre al crear Y al guardar (B032)
-- Ver docs/53-formula-unica-al-crear-y-guardar.md para el detalle completo
-- del cambio de código. Este archivo es el SQL exacto para traer una base
-- YA EXISTENTE al día - database/schema.sql ya refleja la forma final
-- (columna única `formula`) para una instalación nueva.
--
-- Idempotencia: NO, a proposito - un ALTER TABLE que cambia/borra una
-- columna no se puede repetir sin fallar. Correr una sola vez por base.
--
-- Reemplazar el prefijo de tabla `xplaya_` si tu instalación usa otro
-- (TableNaming::physical(), instrucción 12).

-- ------------------------------------------------------------
-- Paso 0 (verificación, no escribe nada): si esta consulta devuelve
-- alguna fila, esa entidad tenía los DOS scripts cargados con contenido
-- DISTINTO - el paso 2 de abajo se queda con el de "Al crear" para esos
-- casos, así que hay que decidir a mano cuál conservar (ver el UPDATE
-- puntual comentado al final) ANTES de dar la migración por completa.
-- ------------------------------------------------------------
SELECT entity_name, formula_on_create, formula_on_update
FROM xplaya_entity_formula
WHERE formula_on_create IS NOT NULL
  AND formula_on_update IS NOT NULL
  AND formula_on_create <> formula_on_update;

-- ------------------------------------------------------------
-- Paso 1: renombrar formula_on_create -> formula (conserva su contenido
-- tal cual).
-- ------------------------------------------------------------
ALTER TABLE xplaya_entity_formula
    CHANGE COLUMN formula_on_create formula TEXT NULL;

-- ------------------------------------------------------------
-- Paso 2: rescatar formula_on_update SOLO para las filas que no tenían
-- nada en "Al crear" (para no perder una entidad que solo usaba "Al
-- actualizar"). Si el paso 0 devolvió filas, esta UPDATE se queda con el
-- de "Al crear" para esas - resolvé esas puntualmente después, por
-- ejemplo:
--   UPDATE xplaya_entity_formula SET formula = '...' WHERE entity_name = '...';
-- ------------------------------------------------------------
UPDATE xplaya_entity_formula
SET formula = formula_on_update
WHERE formula IS NULL
  AND formula_on_update IS NOT NULL;

-- ------------------------------------------------------------
-- Paso 3: la columna vieja ya no hace falta.
-- ------------------------------------------------------------
ALTER TABLE xplaya_entity_formula
    DROP COLUMN formula_on_update;
