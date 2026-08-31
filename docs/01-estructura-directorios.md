---
title: Estructura de directorios (v2 — core/custom, en inglés)
fecha: 2026-08-28
---

# Estructura de directorios

```
xPlaya/
├── backend/                         Slim 4 · PHP 8.2+
│   ├── bin/                         scripts de consola — vacío, reservado
│   ├── config/                      settings/dependencias/rutas — vacío, no se toca hasta aprobar la capa de acceso
│   ├── core/                        EL SISTEMA BASE — intocable por customizaciones de cliente
│   │   ├── Domain/
│   │   │   ├── Entity/              Clase+Modelo+Layout por entidad (FieldDefinition, EntityDefinition, {Entity}Definition, EntityRegistry) — ver docs/04
│   │   │   └── Permission/          Action, AccessLevel, UserType (enums)
│   │   ├── Contract/                interfaces estables: DataAccessInterface, ScopeResolverInterface, FieldSecurityInterface, UserContext, EntityMeta, ScopePredicate, QueryFragment, QueryCriteria, ResultCollection
│   │   ├── Access/
│   │   │   ├── ScopeResolver.php    implementación real del algoritmo de union de predicados — ver docs/05
│   │   │   ├── FieldSecurity.php    implementación real del enmascarado de campos — ver docs/05
│   │   │   └── Exception/           AccessException y sus subclases
│   │   ├── Infrastructure/
│   │   │   ├── Persistence/         PdoPermissionGateway.php (motor de permisos, PDO puro) — ver docs/05. El adaptador Doctrine DBAL para las entidades de negocio sigue pendiente de `composer install`
│   │   │   ├── Repository/          wrappers delgados por entidad — vacío, pendiente de DataAccess
│   │   │   └── IdGenerator.php      generador de ids estilo EspoCRM (string aleatorio de 17 caracteres)
│   │   └── Resources/
│   │       └── i18n/                labels por idioma, ver README ahí — ejemplo completo para Account
│   ├── custom/                      EXTENSIÓN — lo único que cambia por cliente/vertical. Ver custom/README.md
│   │   ├── Entity/                  entidades adicionales a las 6 fijas (ej. un hipotético "Contract") — vacío en Fase 1
│   │   ├── Extension/               extensiones de entidades del sistema base (campos adicionales, etc.)
│   │   ├── Service/                 servicios de aplicación custom (ej. el futuro addon de contactabilidad)
│   │   └── Resource/                otros recursos custom (metadata, overrides de i18n, etc.)
│   ├── public/
│   │   └── index.php                front controller — no se implementa en esta fase
│   ├── tests/
│   │   ├── Unit/                    EntityRegistryTest.php — cobertura del mapeo camelCase/snake_case, sin base de datos
│   │   └── Integration/             AccessLayerTest.php — contra MySQL/MariaDB real, no mocks (ver docs/05)
│   └── composer.json                slim/slim, slim/psr7, doctrine/dbal declarados — NO instalado todavía, ver docs/06 (por qué, y los comandos para tu WSL)
├── frontend/                        Vue 3 (Composition API) + Tailwind
│   ├── core/                        UI base genérica — vacío, placeholder
│   └── custom/                      UI específica de cliente/vertical — vacío, placeholder
├── database/
│   ├── schema.sql                   DDL completo, sin FKs, validado contra MariaDB 10.11 real
│   ├── seed_demo.sql                datos de ejemplo (CRM B2B, 3 departamentos)
│   └── migraciones/                 vacío — herramienta de migraciones a definir cuando se apruebe avanzar
├── docs/
│   ├── 00-decisiones-y-contrapuntos.md
│   ├── 01-estructura-directorios.md
│   ├── 02-esquema-base-datos.md
│   ├── 03-capa-acceso-datos.md
│   ├── 04-definicion-de-entidades.md
│   ├── 05-motor-de-permisos-implementacion.md
│   ├── 06-entorno-e-instalacion.md
│   └── diagramas/
├── ejemplo_entidad.sql              tu dump de referencia de EspoCRM — se mantiene en el repo como fuente de verdad
└── README.md
```

## Por qué core/custom y no otra cosa

Es exactamente la separación que pediste, calcada de EspoCRM: `application/Espo/Core/` (motor, intocable) vs. `custom/Espo/Custom/` (todo lo que varía por instalación/cliente). La regla de dependencia es de una sola vía — `core/` nunca importa nada de `custom/` — para que actualizar el motor base no dependa de qué customizaciones tenga cada instancia desplegada. Con el modelo de despliegue instancia-por-cliente, esto es lo que hace posible, en teoría, actualizar `core/` en todas las instancias sin tocar lo que cada cliente agregó en su propio `custom/`.

**Namespaces:** `Xplaya\Core\` mapea a `backend/core/`, `Xplaya\Custom\` mapea a `backend/custom/` (ver `composer.json`, autoload PSR-4). Todo el código — clases, namespaces, propiedades, comentarios de código — está en inglés; los documentos de `docs/` se mantienen en español porque son para tu lectura y decisión, no código.

**`Domain/Entity/` ya no está vacío.** Tu propuesta de estructura (Clase, Modelo, Layout, i18n) quedó implementada ahí: un `{Entity}Definition.php` por cada una de las 6 entidades fijas, más `FieldDefinition`/`EntityDefinition`/`EntityRegistry` como la infraestructura compartida. Ver docs/04 para el diseño completo y por qué i18n se queda deliberadamente fuera de esta carpeta.

**`Resources/i18n/` tiene un ejemplo completo, no las 6 entidades.** El objetivo de esta fase era probar la convención (nombres técnicos en inglés, labels resueltos por idioma desde un diccionario separado, sin tocar código ni esquema para agregar un idioma), no traducir un sistema que todavía no tiene UI donde mostrar esas etiquetas. `Account.json` en `en_US`/`es_ES` es la prueba de concepto.
