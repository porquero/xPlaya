# xPlaya

**Un CRM que se configura en vez de programarse: entidades, campos, permisos, reglas y flujos de aprobación definidos desde la interfaz, o por IA a partir de un requerimiento escrito en lenguaje natural.**

![PHP](https://img.shields.io/badge/PHP-%E2%89%A5%208.2-777BB4?logo=php&logoColor=white)
![Symfony](https://img.shields.io/badge/Symfony-7.4%20LTS-000000?logo=symfony&logoColor=white)
![MariaDB](https://img.shields.io/badge/MariaDB-10.6%2B%20%7C%20MySQL%208-003545?logo=mariadb&logoColor=white)
![Sin ORM](https://img.shields.io/badge/ORM-ninguno%20(DBAL)-lightgrey)
![Licencia MIT](https://img.shields.io/badge/licencia-MIT-green)
![Asistido por IA](https://img.shields.io/badge/desarrollo-asistido%20por%20IA-8A2BE2)

xPlaya es un motor CRM sobre Symfony 7.4 LTS con un sistema de permisos granular
(rol × entidad × acción × alcance × campo). Nace para ofrecer una herramienta de
código abierto **preparada para empresas y realmente libre para la comunidad**
(MIT), tomando de [EspoCRM](https://www.espocrm.com) lo que funciona como
ingeniería —Entity Manager sin código, motor de permisos, esquema flexible sin
llaves foráneas— sin heredar su framework ni su licencia (AGPL-3.0).

Es una plataforma para construir aplicaciones de negocio donde **el modelo de
datos, las reglas y las pantallas se administran como datos**, y donde una IA
puede proponer esa configuración y una persona revisarla y ejecutarla.

## Índice

- [Por qué xPlaya](#por-qué-xplaya)
- [Código abierto + IA](#código-abierto--ia)
- [Características](#características)
- [Desarrollo asistido por IA](#desarrollo-asistido-por-ia)
- [Tecnologías y software libre en el que se apoya](#tecnologías-y-software-libre-en-el-que-se-apoya)
- [Inicio rápido](#inicio-rápido)
- [Arquitectura](#arquitectura)
- [Estructura del repositorio](#estructura-del-repositorio)
- [Documentación](#documentación)
- [Pruebas y calidad](#pruebas-y-calidad)
- [Estado del proyecto](#estado-del-proyecto)
- [Contribuir](#contribuir)
- [Licencia](#licencia)

## Por qué xPlaya

- **Configuración, no código.** Una entidad nueva ya trae listado con búsqueda,
  detalle, formularios, borrado, exportación a CSV, permisos, menú e historial.
- **Seguridad que no se puede olvidar.** Todo acceso a datos pasa por una sola
  capa (`DataAccess`). Si un servicio intenta tomar la conexión por su cuenta,
  **el contenedor ni compila**.
- **Pensado para que una IA lo extienda sin romperlo.** Reglas explícitas,
  límites de arquitectura verificados por herramienta, y un asistente de
  configuración con un formato cerrado de operaciones que se valida antes de
  ejecutarse.
- **Una instancia por cliente.** El núcleo se versiona aparte
  (`packages/xplaya-core`) y lo propio de cada cliente vive en
  `backend/src/Custom/`, sin poder tocar al núcleo.
- **Sin ORM, sin magia.** DBAL/PDO puro, SQL en un solo lugar, esquema sin
  llaves foráneas y borrado lógico.

## Código abierto + IA

La IA acelera el desarrollo, pero no reemplaza la solidez. Por eso xPlaya no
inventa su base: se apoya en **décadas de experiencia acumulada en
herramientas de código abierto probadas** —el framework Symfony, PHPUnit,
Deptrac, Doctrine DBAL, Twig, PHPStan…— y usa la IA sobre ese cimiento, no en
su lugar.

- **La IA propone, las herramientas verifican.** Lo que una IA escribe pasa por
  pruebas (PHPUnit), análisis estático (PHPStan), reglas de arquitectura
  (Deptrac) y el compilador del contenedor de Symfony. Un error de diseño se
  detecta en el build, no en producción.
- **Componentes maduros en vez de código inventado.** Autenticación, seguridad,
  colas, bloqueos, máquinas de estado y expresiones son los de Symfony, con
  años de uso y revisión pública; no una reimplementación generada.
- **Libre de verdad.** Licencia MIT, sin núcleo cerrado ni edición "enterprise"
  aparte, y sin depender de un servicio de IA para funcionar: Setup IA es
  opcional y también acepta planes escritos a mano.
- **Preparado para empresas.** Permisos por campo, auditoría de cada registro,
  privacidad de datos personales, una instancia por cliente y una ruta clara de
  actualización de LTS.

## Características

### Modelo de datos administrable (Entity Manager)

- Crear entidades, campos y relaciones desde `/admin/schema`: uno a muchos,
  muchos a muchos, uno a uno y autorrelaciones.
- Tipos de campo: texto, número, decimal, fecha, hora, fecha y hora, sí/no,
  lista (con catálogo propio o alimentada por otra entidad, con colores),
  link (correo, teléfono, URL, WhatsApp), moneda con conversión a la moneda
  base, y campos calculados.
- Validación por formato o por expresión regular, texto de ayuda, valores por
  defecto (también calculados), campos requeridos, solo lectura y
  dependencias dinámicas entre campos (mostrar, exigir o bloquear según el
  valor de otro).
- Cambio de tipo de un campo sin perder datos (*expand and contract*, con
  Messenger, Lock y Workflow de Symfony).
- Etiquetas administrables e idioma real, sin editar archivos.

### Permisos granulares

- Matriz por **rol × entidad × acción × alcance** (propio, equipo, todo), con
  excepciones por campo y permisos globales (exportar, privacidad…).
- Varios roles se combinan por **unión**, nunca por "el más alto".
- Enmascarado de campos calculado solo sobre los roles que dan acceso a esa
  fila concreta.
- Autenticación de personas (sesión) y de servicio (token), y API HTTP
  genérica sobre cualquier entidad.

### Reglas, fórmulas y flujos

- **Fórmulas** por entidad con un lenguaje de expresiones restringido (nada de
  PHP libre).
- **Reglas automáticas** al crear, modificar o borrar: crear y actualizar
  registros, ajustar números de forma atómica, recorrer relaciones, rechazar
  un guardado, comentar el historial. Corren en modo atómico (si falla, se
  deshace todo) o eventual.
- **Reglas programadas** que corren solas con un cron (cada minuto, cada hora,
  todos los días), con condiciones de tiempo y avisos a personas en una bandeja
  con campana y, si se pide, por correo. El sistema trae reglas base de avisos
  de tareas (asignada, por vencer, atrasada y completada) y el botón
  «Completada» en cada tarea pendiente; se editan, se desactivan o se borran
  como cualquier otra.
- **Reglas de selección**: qué registros se pueden elegir al relacionar un
  registro con otro (por ejemplo, solo los productos activos para la venta),
  con condiciones Y/O anidadas, varias reglas por entidad y una por defecto
  que cada relación hereda, cambia o ignora.
- **Informes de ejemplo**: la lista de tareas trae un resumen (pendientes,
  atrasadas y cumplimiento), el estado de las tareas y las pendientes por
  persona.
- **Tareas con botones de acción**: flujos de aprobación (Aprobar / Rechazar /
  Enterado / Ejecutar) donde la respuesta de otra persona dispara su propia
  regla.
- **Historial de actividad** de cada registro: creado, actualizado, borrado,
  comentarios de personas y de reglas, con anonimización por privacidad
  (Ley 21.719, Chile).

### Interfaz

- Pantallas de listado, detalle y edición generadas a partir de la
  configuración, con layouts de detalle administrables en una grilla de 12
  columnas (arrastrar y soltar), columnas de lista configurables, acciones
  masivas y buscador por entidad.
- Panel de registros relacionados con selección, creación desde un modal y
  botones opcionales.
- Menú de navegación administrable, modo claro y oscuro, interfaz en español
  con tuteo.

## Desarrollo asistido por IA

xPlaya se construyó junto a asistentes de IA y está preparado para que
quien lo extienda haga lo mismo.

- **Setup IA** (`/admin/setup-ia`): escribes un requerimiento ("necesito
  llevar proveedores y órdenes de compra, y que un descuento sobre 10%
  requiera aprobación"), una IA propone un plan de operaciones, el sistema lo
  **valida contra el esquema real** y tú lo revisas y ejecutas. Funciona con
  Claude (Anthropic) o con OpenRouter, y sin clave también acepta planes
  pegados a mano. Ejemplos de instrucciones en
  [`docs/93`](docs/93-preparar-tareas-y-alertas-automaticas.md).
- **`CLAUDE.md`**: las reglas que no se negocian (acceso a datos, permisos,
  nombres, límites entre capas) escritas para que un agente las respete, con
  el estado real del proyecto.
- **Guardarraíles verificados por herramienta**: `deptrac` rompe el build si se
  cruzan las capas, y una pasada del compilador de Symfony rechaza cualquier
  servicio que se inyecte la conexión a la base fuera de la lista permitida.
- **Skills y agente de revisión** en `.claude/`: recetas para crear una
  entidad, agregar un campo, un endpoint o un permiso, comportamiento al
  guardar, y un revisor de calidad y experiencia.
- **Guías para proyectos extensores**: [`docs/EXTENDING.md`](docs/EXTENDING.md),
  [`docs/CODEMAP.md`](docs/CODEMAP.md) y
  [`docs/plantilla-CLAUDE-extensor.md`](docs/plantilla-CLAUDE-extensor.md)
  permiten implementar requerimientos en un proyecto que usa xPlaya como
  base sin tener su código fuente a mano.
- **Decisiones documentadas**: [`docs/`](docs/) guarda, por cada pieza, qué se
  decidió, qué alternativas se descartaron y por qué.

## Tecnologías y software libre en el que se apoya

Todo lo que usa xPlaya es de código abierto. Estas son las herramientas
directas del proyecto (las dependencias transitivas están en
`backend/composer.lock`).

**Lenguaje, framework y datos**

| Herramienta | Para qué se usa | Licencia |
|---|---|---|
| [PHP](https://www.php.net) ≥ 8.2 | Lenguaje | PHP License |
| [Symfony](https://symfony.com) 7.4 LTS | Framework: FrameworkBundle, HttpKernel, HttpFoundation, Routing, DependencyInjection, Config, Console, Dotenv, Yaml, Finder, Filesystem | MIT |
| Symfony Security (Core, Http, Csrf, Bundle) | Autenticación de personas y de servicio, CSRF | MIT |
| Symfony Messenger | Backfill de datos al cambiar el tipo de un campo | MIT |
| Symfony Lock | Concurrencia en cambios de esquema | MIT |
| Symfony Workflow | Máquina de estados del cambio de tipo | MIT |
| Symfony ExpressionLanguage | Lenguaje restringido de fórmulas y reglas | MIT |
| Symfony PasswordHasher | Hash de contraseñas | MIT |
| Symfony Cache | Caché del catálogo de esquema | MIT |
| Symfony AssetMapper | Assets de la interfaz sin paso de build de Node | MIT |
| Symfony Twig Bundle / [Twig](https://twig.symfony.com) | Vistas | MIT / BSD-3 |
| [Doctrine DBAL](https://www.doctrine-project.org/projects/dbal.html) 4 y DoctrineBundle | Conexión y consultas (sin ORM) | MIT |
| [MariaDB](https://mariadb.org) 10.6+ / [MySQL](https://www.mysql.com) 8 | Base de datos | GPL-2.0 |
| [Composer](https://getcomposer.org) | Gestión de dependencias | MIT |

**Interfaz**

| Herramienta | Para qué se usa | Licencia |
|---|---|---|
| [Tabler](https://tabler.io) 1.4 (sobre [Bootstrap](https://getbootstrap.com) 5) | Plantilla y componentes | MIT |
| [Tabler Icons](https://tabler.io/icons) | Iconos | MIT |
| [GridStack](https://gridstackjs.com) | Editor de layouts por arrastrar y soltar | MIT |
| [SortableJS](https://sortablejs.github.io/Sortable/) | Reordenar menús y columnas | MIT |
| [bpmn-js](https://bpmn.io/toolkit/bpmn-js/) | Diagrama de las reglas automáticas | [Licencia bpmn.io](https://bpmn.io/license/): exige mantener visible la marca de agua |
| [bpmn-auto-layout](https://github.com/bpmn-io/bpmn-auto-layout) | Ordenar ese diagrama | MIT |

**Calidad y arquitectura**

| Herramienta | Para qué se usa | Licencia |
|---|---|---|
| [PHPUnit](https://phpunit.de) 11 | Pruebas unitarias y de integración | BSD-3 |
| [Deptrac](https://github.com/deptrac/deptrac) | Verifica los límites entre capas en cada build | MIT |
| [PHPStan](https://phpstan.org) y phpstan-symfony | Análisis estático | MIT |
| Symfony PHPUnit Bridge | Avisos de deprecación en las pruebas | MIT |

**Inteligencia artificial (opcional)**

| Servicio | Para qué se usa |
|---|---|
| API de Claude (Anthropic) u [OpenRouter](https://openrouter.ai) | Generar planes de Setup IA. Las claves viven solo en el servidor; sin ellas, el sistema funciona igual |

## Inicio rápido

```bash
git clone https://github.com/porquero/xPlaya.git
cd xPlaya/backend
composer install
```

Para una instancia nueva: crea una base de datos vacía, descarga los assets
(`php bin/console importmap:install`) y abre el sitio: el **asistente de
instalación** pide el resto. Para desarrollo con datos de ejemplo, la
instalación es manual. La guía completa, con la puesta en producción
y los problemas frecuentes, está en **[INSTALL.md](INSTALL.md)**.

### Migraciones de base de datos

Los cambios de esquema para bases ya existentes viven como archivos `.sql` en
`database/migraciones/`, y un comando propio los aplica con control de qué se
ejecutó (Symfony no trae uno; no se usa Doctrine Migrations para respetar esa
convención). Desde `backend/`:

```bash
php bin/console xplaya:migrate --status     # qué falta, sin ejecutar nada
php bin/console xplaya:migrate              # aplica las pendientes (pregunta por el respaldo)
php bin/console xplaya:migrate -n           # sin preguntar, para un script de despliegue
php bin/console xplaya:migrate --baseline   # primera vez en una base existente: marca todo como aplicado
```

- En una base ya existente, o recién creada con `schema.sql`, ejecuta
  `--baseline` **una sola vez**; sin eso el comando se niega a correr. Antes de
  marcar, comprueba que existan las tablas y columnas que esos archivos crean y,
  si falta algo, se niega y lo lista. En una base atrasada, usa
  `--baseline=ARCHIVO.sql` (hasta ese archivo, inclusive) y deja que el comando
  aplique el resto; `--force` salta la comprobación.
- Orden natural por nombre, checksum por archivo y un solo migrador a la vez.
  Un archivo ya aplicado que cambió bloquea todo.
- MariaDB no deshace cambios de esquema: si un archivo falla a medias, el
  mensaje dice qué sentencia falló; se termina a mano y se marca con
  `--baseline=ARCHIVO.sql`. Haz respaldo antes. Si aplicas un `.sql` a mano con
  `mysql`, usa `--default-character-set=utf8mb4` para no dañar las tildes.

Detalle en [`docs/128`](docs/128-migraciones-automaticas.md).

## Arquitectura

```
┌─────────────────────────────────────────────────────────┐
│  backend/        app Symfony de una instancia           │
│    src/Custom/   lo propio de cada cliente              │
├─────────────────────────────────────────────────────────┤
│  packages/xplaya-core/   el motor (paquete Composer)    │
│    Http / Security / Command / Infrastructure           │
│            ▲  únicas capas que tocan Symfony            │
│    Admin  ·  Schema                      PHP puro       │
│    Access   permisos + DataAccess        PHP puro       │
└─────────────────────────────────────────────────────────┘
```

Reglas que sostienen el diseño (el detalle está en [`CLAUDE.md`](CLAUDE.md)):

1. Todo acceso a datos pasa por `DataAccess`; el SQL vive solo en
   `Infrastructure/Persistence/`.
2. Varios roles se unen; "sin establecer" deniega, salvo un campo, que hereda
   de su entidad.
3. El núcleo nunca depende de `Custom/`; la dependencia es de una sola vía.
4. Solo cuatro carpetas importan símbolos de Symfony, así que subir de LTS se
   audita ahí y en ningún otro lugar.
5. Sin llaves foráneas; la integridad la garantiza la capa de acceso. Borrado
   lógico.
6. Nombres: camelCase en el código y snake_case en la columna; el nombre
   lógico y el tipo de un campo son inmutables.

## Estructura del repositorio

| Ruta | Contenido |
|---|---|
| `packages/xplaya-core/` | El motor: `Access/` (permisos, `DataAccess`, reglas), `Schema/`, `Admin/` (Entity Manager, Setup IA), `Http/`, `Security/`, `Infrastructure/`, `Command/` |
| `backend/` | La app Symfony de una instancia: configuración, assets, `src/Custom/` y los tests |
| `database/` | `schema.sql` (instalación nueva), `seed_base.sql` (datos que toda instalación necesita), `seed_demo.sql` (ejemplo, opcional) y `migraciones/` (para bases ya existentes) |
| `docs/` | Decisiones de diseño y guías, una por pieza |
| `.claude/` | Skills y agente de revisión para asistentes de IA |
| `deptrac.yaml` | Reglas de dependencias entre capas |
| `CLAUDE.md` | Reglas no negociables y estado real del proyecto |

## Documentación

- [`INSTALL.md`](INSTALL.md): instalación, producción y solución de problemas.
- [`CLAUDE.md`](CLAUDE.md): reglas y estado actual, pieza por pieza.
- [`docs/EXTENDING.md`](docs/EXTENDING.md) y [`docs/CODEMAP.md`](docs/CODEMAP.md):
  cómo extender xPlaya y dónde está cada cosa.
- [`docs/manual-formulas.md`](docs/manual-formulas.md): el lenguaje de fórmulas.
- [`docs/128`](docs/128-migraciones-automaticas.md): migraciones automáticas (`xplaya:migrate`).

Para entender el porqué del diseño, en este orden:

1. [`00`](docs/00-decisiones-y-contrapuntos.md): decisiones y contrapuntos, con fuentes.
2. [`01`](docs/01-estructura-directorios.md): núcleo y extensión por cliente.
3. [`02`](docs/02-esquema-base-datos.md): esquema sin llaves foráneas.
4. [`03`](docs/03-capa-acceso-datos.md): la capa de acceso a datos.
5. [`04`](docs/04-definicion-de-entidades.md): definición de entidades y nombres.
6. [`05`](docs/05-motor-de-permisos-implementacion.md): el motor de permisos.
7. [`07`](docs/07-propuesta-symfony.md): por qué Symfony 7.4 LTS.
8. [`08`](docs/08-permisos-explicitos-y-datos-personales.md) y
   [`09`](docs/09-permisos-globales-del-rol.md): permisos explícitos, datos
   personales y permisos globales.
9. [`83`](docs/83-diseno-motor-de-reglas-automaticas.md),
   [`93`](docs/93-preparar-tareas-y-alertas-automaticas.md) y
   [`94`](docs/94-historial-de-actividad.md): reglas automáticas, tareas con
   botones e historial.

## Pruebas y calidad

Desde `backend/`:

```bash
vendor/bin/phpunit --testsuite unit
vendor/bin/phpunit --testsuite integration   # usa la base descartable xplaya_test
```

Más de 900 pruebas, las de integración contra MariaDB real. Para las reglas de
dependencias entre capas, desde la raíz:

```bash
backend/vendor/bin/deptrac analyse --config-file=deptrac.yaml
```

## Estado del proyecto

El motor corre completo (autenticación, permisos, API, administración de esquema, reglas, Setup IA e historial). Pendiente: una API para
el historial, un feed global de actividad, disparadores por fecha y más
permisos globales. [`CLAUDE.md`](CLAUDE.md) tiene el estado pieza por pieza y
se mantiene al día con cada cambio.

## Contribuir

Antes de proponer un cambio, lee las reglas de [`CLAUDE.md`](CLAUDE.md): son las
mismas para personas y para asistentes de IA. En particular, todo acceso a
datos pasa por `DataAccess`, el código va en inglés y los textos de la interfaz
en español, y un cambio de esquema se acompaña de su `.sql` en
`database/migraciones/` (se aplica con `xplaya:migrate`). Los cambios de arquitectura se razonan primero en
[`docs/00`](docs/00-decisiones-y-contrapuntos.md) y
[`docs/07`](docs/07-propuesta-symfony.md).

## Licencia

[MIT](LICENSE). Puedes usar, copiar, modificar y distribuir xPlaya, incluso en
proyectos comerciales, conservando el aviso de copyright y la licencia.
