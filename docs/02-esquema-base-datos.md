---
title: Esquema de base de datos (v2 — sin FKs, estilo EspoCRM)
fecha: 2026-08-28
---

# Esquema de base de datos

El DDL completo está en `database/schema.sql`. Como en la v1, no lo revisé solo a ojo: lo ejecuté contra una instancia MariaDB 10.11 real, cargué `database/seed_demo.sql` encima, y corrí consultas de verificación — ver §3. Los contrapuntos y el porqué de cada decisión están en `00-decisiones-y-contrapuntos.md`; este documento se limita a explicar el esquema resultante.

## Tablas por bloque

**Catálogo (`entity_type`).** Igual que en la v1: las 6 entidades fijas sembradas como filas, no como `ENUM`, para que la Fase 2 solo inserte una fila al agregar una entidad nueva.

**Identidad (`user`, `team`, `role`, `user_role`, `user_team`).** `user.user_type` distingue `regular` de `service` — es lo que permite que la capa de acceso valide que una credencial de servicio solo tenga roles con `is_synthetic=1`. `user_role` y `user_team` son tablas de enlace dedicadas (no genéricas) porque son una relación entre dos tipos de entidad específicos y fijos (User↔Role, User↔Team) — no cruzan todas las entidades del sistema, a diferencia de la asignación de equipos a *registros de negocio*, que sí lo hace (siguiente punto).

**Asignación de equipo a registros de negocio (`entity_team`) — genérica, no por entidad.** Esta es la pieza que más cambió respecto a la v1. Confirmado contra el `Account.json` real de EspoCRM (`relationName: "entityTeam"`): una sola tabla (`entity_type` + `entity_id` + `team_id`) sirve para que *cualquier* entidad — Account, Contact, Task, y cualquier entidad que agregue el Entity Manager en la Fase 2 — tenga alcance `team` sin necesitar su propia tabla de enlace. El único costo real: los índices son sobre `(entity_type, entity_id)` en vez de una FK directa a una sola tabla, así que una consulta de alcance `team` siempre incluye el filtro `entity_type = 'Account'` explícito — no es opcional, es lo que mantiene la tabla utilizable a medida que crece con todas las entidades del sistema mezcladas.

**Motor de permisos (`role_permission`, `role_permission_field`).** Sin cambios de fondo respecto a la v1 más allá del idioma: `access_level` sigue siendo `no/own/team/all`, `role_permission_field` sigue siendo un booleano simple `can_read`/`can_edit` por rol y campo — confirmado contra la documentación de EspoCRM que el nivel de campo es binario, sin scope propio. El `CHECK (can_edit=0 OR can_read=1)` es un agregado nuestro, no algo que EspoCRM imponga a nivel de base de datos.

**Entidades de negocio (`account`, `contact`, `task`).** Las tres separan `created_by_id`/`modified_by_id` (auditoría) de `assigned_user_id` (el campo que de verdad resuelve el alcance `own` — ver docs/00 §1). `account.credit_limit` es el campo sensible de ejemplo. `task` tiene `parent_type`/`parent_id` como su **único** mecanismo de relación con Account o Contact — confirmado contra el `Task.json` real de EspoCRM (`type: linkParent`, columnas `parentType`/`parentId`, sin ninguna relación many-to-many dedicada hacia Account o Contact).

**Relación dedicada Account↔Contact (`account_contact`).** A diferencia de la asignación de equipos, esta sí es una tabla de enlace dedicada — confirmado literalmente contra tu propio dump de EspoCRM (`ejemplo_entidad.sql`), que trae `account_contact` con exactamente esta forma: `id` autoincremental propio (no compuesto), `UNIQUE(account_id, contact_id)`, un índice por lado, y `deleted`. La diferencia de fondo con `entity_team`: Account↔Contact es una relación entre dos tipos específicos y conocidos de antemano, mientras que la asignación de equipo es un concepto transversal a todas las entidades del sistema — esa es la línea que separa "tabla dedicada" de "tabla genérica" en todo este esquema.

## Por qué ninguna tabla tiene FOREIGN KEY

Confirmado contra `ejemplo_entidad.sql`: ninguna tabla del dump real de tu EspoCRM tiene una FK, ni siquiera `account_contact`. Solo hay índices — simples y compuestos, incluyendo `UNIQUE` para las relaciones. La integridad referencial vive enteramente en la capa de acceso a datos. Esto es lo que permite crear y borrar entidades y campos sin romper el esquema — literalmente el requisito que planteaste — porque no hay ninguna cadena de dependencias de FK que resolver al hacer `DROP TABLE` o `ALTER TABLE`.

## Por qué el `UNIQUE` de las tablas de enlace no incluye `deleted`

Detalle no evidente que confirmé mirando el dump real: `account_contact` tiene `UNIQUE KEY (account_id, contact_id)`, sin `deleted` en la clave. Esto significa que en EspoCRM (y ahora aquí) no se puede volver a insertar una fila para el mismo par después de "borrarla" (soft delete) — hay que actualizar la fila existente (`deleted = 0`) en vez de insertar una nueva. Es una responsabilidad de la capa de acceso al vincular/desvincular relaciones (ver docs/03), no algo que la base de datos resuelva por sí sola.

## Verificación realizada

Contra MariaDB 10.11.14 real, con el esquema y el seed actuales (dominio: CRM B2B, departamentos Sales/Account Management/Finance):

1. `schema.sql` se ejecuta limpio de principio a fin — 13 tablas, cero FKs (verificado consultando `information_schema.KEY_COLUMN_USAGE`, que devuelve cero filas con `REFERENCED_TABLE_NAME` no nulo).
2. `seed_demo.sql` se ejecuta limpio sobre el esquema anterior.
3. La cuenta "Constructora Andes Sur SpA" devuelve efectivamente 2 equipos (`Sales`, `Account Management`) vía `entity_team`.
4. El usuario Rocío Fernández devuelve efectivamente 2 roles (`Sales Representative`, `Account Manager`) vía `user_role`.
5. `role_permission_field` para `credit_limit` devuelve `can_read=0` para Sales Representative y `can_read=1` para Account Manager/Finance Analyst/Administrator — con `can_edit=1` solo para Account Manager y Administrator.
6. Simulación manual de alcance `team` sobre Account para Matías (equipo Sales): devuelve ambas cuentas del seed (Andes Sur, porque incluye Sales entre sus equipos; El Pilar, porque es puramente de Sales) — el filtro de intersección vía `entity_team` funciona con datos reales.
7. Prueba negativa: insertar una fila de `role_permission_field` con `can_edit=1, can_read=0` fue rechazada por el `CHECK constraint`, confirmando que la restricción está activa.
8. La relación Account↔Contact vía `account_contact` devuelve correctamente ambos contactos con su cuenta y su `role` ("Decision Maker").
