# xPlaya — Motor CRM base

Motor de CRM propio (cuentas, contactos, tareas) con permisos granulares por rol × entidad × acción × alcance, construido para reemplazar la dependencia de EspoCRM en el software de Playa SPA — tomando de EspoCRM lo que funciona como ingeniería (Entity Manager sin código, motor de permisos, esquema flexible sin FK), no como framework. Stack: Symfony 7.4 LTS, sin ORM (PDO/DBAL puro) — ver `docs/07` para por qué se dejó Slim, y `docs/13` para por qué la UI es Symfony+Twig (monolito) y no una SPA separada. Este README describe el repositorio a alto nivel; **`CLAUDE.md` tiene el estado actual real y las reglas no negociables**, y se mantiene al día con cada pieza nueva — este archivo, en las secciones de abajo que listan el filesystem, no siempre lo está.

## Estado actual

El esquema de base de datos y el diseño de la capa de acceso están aprobados. El motor de permisos (`ScopeResolver` + `FieldSecurity`) tiene una primera implementación real, verificada contra MariaDB con los 3 requisitos de validación del prototipo — ver `docs/05`. Lo que falta para tener el prototipo completo corriendo en tu máquina es instalar Composer/PHP/MariaDB en tu WSL (no pude hacerlo por ti — ver `docs/06` para el porqué exacto y los comandos) y, una vez instalado, construir `DataAccess` (la fachada CRUD completa), que necesita Doctrine DBAL.

## Orden de lectura sugerido

1. `docs/00-decisiones-y-contrapuntos.md` — qué cambió en la segunda vuelta y por qué, con las fuentes verificadas, y el estado de cada pregunta abierta (todas resueltas a esta fecha).
2. `docs/01-estructura-directorios.md` — la separación core/custom (backend y frontend) y por qué.
3. `docs/02-esquema-base-datos.md` — el esquema de base de datos, sin FKs, y su verificación.
4. `docs/03-capa-acceso-datos.md` — el diseño de la capa de acceso a datos centralizada (contratos y algoritmo).
5. `docs/04-definicion-de-entidades.md` — la estructura Clase/Modelo/Layout/i18n por entidad, y el mapeo camelCase/snake_case.
6. `docs/05-motor-de-permisos-implementacion.md` — la implementación real de `ScopeResolver`/`FieldSecurity`, y cómo se verificó.
7. `docs/06-entorno-e-instalacion.md` — por qué no pude instalar Composer/Slim por ti, y los comandos exactos para tu WSL.
8. `docs/07-propuesta-symfony.md` — la migración a Symfony 7.4 LTS: estructura de paquetes, mecanismos de extensión y qué sobrevivió intacto. Aprobada y ejecutada.
9. `docs/08-permisos-explicitos-y-datos-personales.md` — cómo se combinan el permiso explícito del rol y la herencia de campos, y por qué "dato personal" es un eje distinto.
10. `docs/09-permisos-globales-del-rol.md` — el tercer eje (asignación, exportación, privacidad de datos...) y la regla que unifica los tres.

## Qué hay hoy en el filesystem

- `database/schema.sql` — DDL completo para MySQL 8 / MariaDB 10.6+, 13 tablas, sin una sola llave foránea, ejecutado y verificado contra una instancia real.
- `database/seed_demo.sql` — datos de ejemplo (CRM B2B con departamentos Sales / Account Management / Finance) que ilustran los 3 requisitos de validación: un campo sensible (`account.creditLimit`), un recurso multi-equipo (la cuenta "Constructora Andes Sur SpA") y un usuario multi-rol (Rocío Fernández: Sales Representative + Account Manager).
- `packages/xplaya-core/src/Schema/Definition/` — la definición de las 6 entidades fijas (Clase+Modelo+Layout por entidad, ver docs/04), con el mapeo camelCase (lógico) / snake_case (columna física).
- `packages/xplaya-core/src/Access/` — el motor de permisos (`ScopeResolver`, `FieldSecurity`), la fachada `DataAccess` y el `RowMapper` que traduce entre nombres lógicos y columnas.
- `packages/xplaya-core/src/Infrastructure/Persistence/` — los dos únicos servicios con acceso a la base: `PdoPermissionGateway` (tablas del motor de permisos) y `DbalEntityGateway` (entidades de negocio).
- `backend/tests/` — `Unit/` (sin base de datos) e `Integration/` (contra MariaDB real) — listos para correr apenas exista `vendor/`.
- `backend/src/Custom/` — vacío a propósito; es donde va cualquier entidad, extensión o servicio específico de cliente, nunca en `core/`.
- `backend/` — la app Symfony de una instancia; `packages/xplaya-core/` es el motor, empaquetado aparte.
- `frontend/core/`, `frontend/custom/` — misma separación, sin código todavía.
- `ejemplo_entidad.sql` — tu dump de referencia de EspoCRM; se mantiene en el repo como fuente de verdad para futuras decisiones de fidelidad al modelo de Espo.

## Qué falta explícitamente (fuera de alcance en esta fase)

Dashboards y pantallas de negocio (CRUD real sobre entidades — hoy solo existen login/logout y un dashboard vacío, ver docs/13), contactabilidad avanzada, campañas de email, Entity Manager dinámico, y cualquier lógica de dominio automotor. `DataAccess`, la autenticación (de servicio y humana) y la API HTTP genérica ya están implementadas — ver `CLAUDE.md` § Estado actual para el detalle real y qué falta de cada pieza.
