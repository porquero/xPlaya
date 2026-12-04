-- 101 · Opciones de las entidades de sistema
-- Ver docs/101-opciones-de-entidades-de-sistema.md. Este archivo es el SQL
-- exacto para traer una base YA EXISTENTE al dia - database/schema.sql ya
-- refleja la forma final para una instalacion nueva.
--
-- Agrega dos columnas con lo que el administrador elige en "Opciones" para una
-- entidad definida en codigo (Account, Task, Role...). NULL = seguir a lo que
-- dice la clase, asi que ninguna entidad cambia de comportamiento al migrar.
--
-- Idempotencia: NO - el ALTER TABLE falla si las columnas ya existen. Correr
-- una sola vez por base.
--
-- Reemplazar el prefijo de tabla `xplaya_` si tu instalacion usa otro
-- (TableNaming::physical(), instruccion 12).

ALTER TABLE xplaya_entity_definition
    ADD COLUMN edit_by_default_override TINYINT(1) NULL AFTER records_history,
    ADD COLUMN records_history_override TINYINT(1) NULL AFTER edit_by_default_override;
