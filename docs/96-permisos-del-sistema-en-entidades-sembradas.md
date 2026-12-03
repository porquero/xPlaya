# 96 — role-system sobre las entidades sembradas por SQL

## Síntoma

Una regla automática que usa `lookup('Parameter', {code: '...'}, 'value')` falla
en su primer paso con "Access denied: read on Parameter". Las reglas corren como
el actor Sistema (`role-system`), no como quien guarda el registro.

## Causa

`role-system` recibe acceso total a una entidad de dos maneras: la migración 83
(solo las entidades que existían entonces) y `SchemaSynchronizer::createEntity()`
(`grants_full_entity_access`). `Parameter` (migración 93) y `Moneda` (57) se
siembran directo por SQL: no pasan por `createEntity()` y sus migraciones solo
dieron permisos a `role-admin`. En una instalación nueva no hay problema (el
bloque de `role-system` de `schema.sql` va al final y cubre todo el catálogo);
falla en bases que ya tenían la 83 aplicada.

## Por qué no se arregla desde la pantalla

`role-system` es un registro protegido (`SystemRecords`): sus permisos no se
pueden modificar desde `/admin/permissions`, a propósito, porque las reglas
dependen de él. El arreglo es una migración.

## Reparación

`database/migraciones/96-permisos-del-sistema-en-entidades-sembradas.sql` da
`create/read/edit/delete` `all` a `role-system` sobre toda entidad del catálogo
que no tenga esa acción. Repetible. Regla para el futuro: una entidad sembrada
por SQL debe incluir también sus permisos de `role-system`, o depender de este
mismo `INSERT ... SELECT`.
