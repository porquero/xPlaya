---
title: Estructura de directorios (v3 — Symfony 7.4 LTS, motor como paquete)
fecha: 2026-08-31
---

# Estructura de directorios

```
xPlaya/
├── packages/
│   └── xplaya-core/                 EL MOTOR — paquete Composer propio (playa/xplaya-core)
│       ├── composer.json            se instala en cada instancia; nunca se edita por cliente
│       └── src/
│           ├── XplayaCoreBundle.php
│           ├── DependencyInjection/
│           │   ├── XplayaCoreExtension.php     autoconfigura toda EntityDefinition
│           │   ├── Configuration.php
│           │   └── CompilerPass/
│           │       └── ConnectionIsolationPass.php   impide inyectar la conexión fuera de la allowlist
│           ├── Access/             EL MOTOR — no importa NADA de las capas de abajo (docs/11 §2)
│           │   ├── DataAccess.php       único punto de entrada a lectura y escritura (docs/03)
│           │   ├── ScopeResolver.php    unión de predicados — verificado (docs/05)
│           │   ├── FieldSecurity.php    enmascarado por acceso a fila — verificado
│           │   ├── RowMapper.php        frontera camelCase/snake_case + aplicación de la máscara
│           │   ├── GlobalPermissionResolver.php   tercer eje de permisos (docs/09)
│           │   ├── UserContext.php
│           │   ├── Contract/        las interfaces que el motor DECLARA necesitar
│           │   ├── Meta/            EntityMeta, FieldDefinition, FieldVisibility, TableNaming
│           │   ├── Permission/      Action, AccessLevel, UserType, GlobalPermission
│           │   ├── Query/           QueryCriteria, ScopePredicate, ResultCollection
│           │   └── Exception/
│           ├── Schema/              EL PRODUCTOR DE METADATOS — depende de Access, nunca al revés
│           │   ├── EntityDefinition.php   toMeta() es el único puente hacia el motor (docs/04 §1)
│           │   ├── EntityRegistry.php
│           │   └── Definition/      Clase+Modelo+Layout por entidad (docs/04)
│           ├── Admin/               Entity Manager — declarado y vacío (docs/11 §2)
│           ├── Security/            puente hacia Symfony Security: XplayaVoter, UserContextFactory
│           ├── Infrastructure/
│           │   ├── Persistence/     PdoFactory, PdoPermissionGateway, DbalEntityGateway — único lugar con SQL
│           │   └── IdGenerator.php
│           └── Resources/
│               ├── config/services.yaml
│               └── i18n/            labels por idioma
├── backend/                         UNA INSTANCIA — app Symfony delgada
│   ├── composer.json                require: playa/xplaya-core (vía path repository en dev)
│   ├── config/
│   │   ├── bundles.php
│   │   ├── services.yaml
│   │   ├── routes.yaml
│   │   └── packages/{framework,doctrine,security,xplaya_core}.yaml + test/
│   ├── src/
│   │   ├── Kernel.php
│   │   └── Custom/                  TODO lo específico de este cliente/vertical
│   │       ├── CustomBundle.php
│   │       ├── DependencyInjection/
│   │       ├── Entity/              entidades adicionales (se autoetiquetan)
│   │       └── Resources/config/services.yaml
│   ├── public/index.php
│   ├── bin/console
│   ├── tests/{Unit,Integration}/
│   ├── phpunit.xml.dist
│   └── phpstan.neon
├── frontend/{core,custom}/          Vue 3 + Tailwind — sin código todavía
├── database/{schema.sql,seed_demo.sql}
├── docs/
├── deptrac.yaml                     las reglas de arquitectura, ejecutables
├── CLAUDE.md                        instrucciones para asistentes de IA
└── ejemplo_entidad.sql              dump de referencia de EspoCRM
```

## Por qué el motor es un paquete y no una carpeta

Es la diferencia entre "core intocable" como disciplina y como hecho. Si el motor y lo custom comparten repositorio y `composer.json`, nada impide editar el núcleo un viernes a las siete. Como paquete Composer separado, el núcleo llega a la instancia dentro de `vendor/`: editarlo ahí es absurdo y se pierde en el siguiente `composer update`. Actualizar el motor en un cliente pasa a ser `composer update playa/xplaya-core`, sin tocar una línea de lo suyo.

En desarrollo los dos viven en este mismo repositorio y se enlazan con un *path repository* (ver `backend/composer.json`), así se editan juntos sin publicar nada. El día que convenga, publicarlo en un Satis privado es cambiar el bloque `repositories`.

## Las tres formas de extender sin tocar el núcleo

1. **Agregar una entidad** — una clase que extienda `EntityDefinition` en `backend/src/Custom/Entity/`. La autoconfiguración la etiqueta `xplaya.entity` y `EntityRegistry` la recoge por inyección. Cero archivos de core editados.
2. **Cambiar comportamiento del núcleo** — decorar el servicio (`decorates:` + `@.inner`). El contrato es la interfaz; el original sigue disponible.
3. **Reaccionar a algo** — un `EventSubscriber` en el bundle custom.

La regla de dependencia es de una sola vía: `packages/xplaya-core/` nunca referencia `backend/src/Custom/`. No es una convención escrita — `deptrac.yaml` la verifica y una violación rompe el build.

## Namespaces

| Namespace | Ruta |
|---|---|
| `Xplaya\Core\` | `packages/xplaya-core/src/` |
| `App\` | `backend/src/` |
| `App\Custom\` | `backend/src/Custom/` |
| `Xplaya\Tests\` | `backend/tests/` |

Todo el código — clases, namespaces, propiedades, comentarios de código — está en inglés. Los documentos de `docs/` y `CLAUDE.md` se mantienen en español porque son para leer y decidir, no para ejecutar.
