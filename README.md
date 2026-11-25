# xPlaya — Motor CRM base

Motor de CRM propio (cuentas, contactos, tareas) con permisos granulares por rol × entidad × acción × alcance, construido para reemplazar la dependencia de EspoCRM en el software de Playa SPA — tomando de EspoCRM lo que funciona como ingeniería (Entity Manager sin código, motor de permisos, esquema flexible sin FK), no como framework. Stack: Symfony 7.4 LTS, sin ORM (PDO/DBAL puro) — ver `docs/07` para por qué se dejó Slim, y `docs/13` para por qué la UI es Symfony+Twig (monolito) y no una SPA separada. Este README describe el repositorio a alto nivel; **`CLAUDE.md` tiene el estado actual real y las reglas no negociables**, y se mantiene al día con cada pieza nueva — este archivo, en las secciones de abajo que listan el filesystem, no siempre lo está.

## Estado actual

El motor corre completo: autenticación de personas (formulario) y de servicio (token), motor de permisos, API HTTP genérica, administración de esquema, menú, fórmulas y Setup IA (configuración asistida por IA). `CLAUDE.md` § Estado actual tiene el detalle pieza por pieza.

## Puesta en marcha después de clonar desde GitHub

### Requisitos

- Git y acceso a internet (Composer y el instalador de assets descargan paquetes).
- PHP 8.2 o superior, con las extensiones `pdo_mysql`, `mbstring`, `xml`, `curl`, `zip`, `bcmath` y `dom`.
- Composer 2.
- MariaDB 10.6+ o MySQL 8.

En Debian/Ubuntu/WSL, `docs/06` trae los comandos `apt` exactos.

### 1. Clonar e instalar dependencias

```
git clone https://github.com/porquero/xPlaya.git
cd xPlaya/backend
composer install
```

El motor vive en `packages/xplaya-core` y `backend/` lo toma como paquete local, así que un solo `composer install` en `backend/` deja todo listo.

### 2. Crear las bases de datos

Una base para desarrollo (`xplaya`) y otra descartable para los tests (`xplaya_test`). Cambia la clave por una tuya:

```
mysql -u root -p -e "CREATE DATABASE xplaya CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -u root -p -e "CREATE DATABASE xplaya_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -u root -p -e "CREATE USER 'xplaya'@'localhost' IDENTIFIED BY 'CAMBIA_ESTA_CLAVE';"
mysql -u root -p -e "GRANT ALL PRIVILEGES ON xplaya.* TO 'xplaya'@'localhost';"
mysql -u root -p -e "GRANT ALL PRIVILEGES ON xplaya_test.* TO 'xplaya'@'localhost';"
```

Carga el esquema y los datos iniciales (desde `backend/`):

```
mysql -u xplaya -p xplaya -e "source ../database/schema.sql"
mysql -u xplaya -p xplaya -e "source ../database/seed_demo.sql"
```

- `schema.sql` ya trae el esquema en su forma final. Los archivos de `database/migraciones/` sirven solo para actualizar una base que ya existía; en una instalación nueva no se ejecutan.
- `seed_demo.sql` carga roles, usuarios de ejemplo, el menú lateral y datos de demostración (un CRM B2B de ejemplo). Sin él el menú queda vacío.
- La forma `-e "source ..."` funciona igual en PowerShell, CMD, Linux y macOS.

### 3. Configurar el entorno

Crea `backend/.env.local`. Es un archivo personal que Git ignora, y ahí van tus datos reales:

```
APP_ENV=dev
APP_DEBUG=1
APP_SECRET=una-cadena-aleatoria-larga
DATABASE_URL="mysql://xplaya:CAMBIA_ESTA_CLAVE@127.0.0.1:3306/xplaya?serverVersion=10.11.14-MariaDB&charset=utf8mb4"
```

- `APP_DEBUG=1` es necesario en desarrollo para ver los estilos y scripts: en modo `dev`, AssetMapper solo sirve los assets si el debug está encendido. Sin él, la pantalla carga pero todos los `/assets/...` responden 404.
- Una forma de generar `APP_SECRET`: `php -r "echo bin2hex(random_bytes(16));"`.
- Ajusta `serverVersion` a tu servidor (por ejemplo `8.0.36` para MySQL 8).
- `backend/.env` trae valores de ejemplo (`USUARIO`, `BASEDATOS`). `.env.local` los reemplaza, así que no necesitas editar `.env`.
- Para los tests de integración, `backend/.env.test` apunta a la base `xplaya_test`. Ajusta ahí el usuario y la clave de tu entorno, sin subir tu clave real a Git.

### 4. Descargar los assets de la interfaz

La interfaz usa Tabler, que se descarga con AssetMapper y no queda versionado en el repositorio:

```
php bin/console importmap:install
```

### 5. Crear tu primer usuario administrador

Los usuarios del seed nacen sin contraseña. Elige uno (por ejemplo `camila.soto@example.com`), asígnale una contraseña y otórgale el privilegio de administración:

```
php bin/console xplaya:user:set-password camila.soto@example.com
php bin/console xplaya:user:set-admin camila.soto@example.com
```

El segundo comando habilita las pantallas de `/admin` (esquema, menú, Setup IA).

### 6. Arrancar

Desde `backend/`:

```
php -S 127.0.0.1:8000 -t public
```

Abre http://127.0.0.1:8000/login e ingresa con el email y la contraseña del paso anterior.

### 7. Verificar la instalación

Desde `backend/`:

```
vendor/bin/phpunit --testsuite unit
vendor/bin/phpunit --testsuite integration
```

Los tests de integración borran y recrean las tablas de `xplaya_test`, nunca las de `xplaya`. Para revisar las reglas de dependencias entre capas, desde la raíz del repositorio:

```
backend/vendor/bin/deptrac analyse --config-file=deptrac.yaml
```

En Windows usa barras invertidas (`vendor\bin\phpunit`).

### Setup IA (opcional)

La pantalla `/admin/setup-ia` permite escribir un requerimiento y recibir un plan de configuración propuesto por una IA, revisarlo y ejecutarlo. Sin clave de IA la pantalla funciona igual con planes pegados a mano. Para activar la generación, agrega al `backend/.env.local` las variables del proveedor que elijas:

```
AI_PROVIDER=claude                    # claude (por defecto) | openrouter
ANTHROPIC_API_KEY=sk-ant-...          # con AI_PROVIDER=claude
SETUP_IA_MODEL=claude-sonnet-5-5      # opcional
SETUP_IA_EFFORT=medium                # opcional: low | medium | high | xhigh | max | off
OPENROUTER_API_KEY=sk-or-...          # con AI_PROVIDER=openrouter
OPENROUTER_MODEL=anthropic/claude-sonnet-4.6   # opcional
```

Las claves viven solo en el servidor. Los detalles están en `docs/79`.

### Pasar a producción

En producción AssetMapper no sirve los assets en caliente: hay que compilarlos a archivos estáticos. Desde `backend/`, en este orden:

1. En `backend/.env.local` del servidor, usa modo producción y una clave propia:

   ```
   APP_ENV=prod
   APP_DEBUG=0
   APP_SECRET=una-cadena-aleatoria-larga-distinta-a-la-de-desarrollo
   DATABASE_URL="mysql://USUARIO:CLAVE@127.0.0.1:3306/BASEDATOS?serverVersion=10.11.14-MariaDB&charset=utf8mb4"
   ```

2. Instala solo las dependencias de ejecución:

   ```
   composer install --no-dev --optimize-autoloader
   ```

3. Descarga y compila los assets (genera `public/assets/`):

   ```
   php bin/console importmap:install
   php bin/console asset-map:compile
   ```

4. Limpia y precalienta la caché:

   ```
   php bin/console cache:clear
   ```

5. Apunta el servidor web (Apache, nginx) a `backend/public` como raíz del sitio, con reescritura de las rutas que no son archivos hacia `index.php`. `php -S` es solo para desarrollo.

Después de cada despliegue:
- Ejecuta `php bin/console cache:clear`. En producción el catálogo de esquema se guarda en una caché de archivos que un cambio de código no vacía por sí solo.
- Si cambió algo en `assets/`, vuelve a ejecutar `asset-map:compile`.

Para volver a desarrollo en la misma carpeta, borra `public/assets/`: si queda, tapa lo que AssetMapper serviría en `dev`.

### Problemas frecuentes

| Síntoma | Qué revisar |
|---|---|
| La pantalla se ve sin estilos | Falta `php bin/console importmap:install` (paso 4). |
| Sin estilos, y el log del servidor muestra `No route found for "GET /assets/..."` (404) | Falta `APP_DEBUG=1` en `.env.local` (paso 3). Corre `cache:clear` y comprueba que diga `debug true`. En `APP_ENV=prod` hay que compilar los assets: ver "Pasar a producción". |
| Error 500 en `/login` con `The asset "./assets/app.js" cannot be found` | Faltan `assets/app.js` y `assets/styles/app.css`, que son del repositorio. Restáuralos con `git restore assets`. |
| Un cambio en `.env.local` o en la configuración no surte efecto | Ejecuta `php bin/console cache:clear` (y `--env=test` para los tests). |
| El login rechaza a un usuario del seed | Asígnale contraseña con `xplaya:user:set-password` (paso 5). |
| `/admin/...` responde acceso denegado | Falta `xplaya:user:set-admin` para ese usuario (paso 5). |
| Error de conexión a la base | Revisa `DATABASE_URL` en `.env.local`: usuario, clave, nombre de la base y `serverVersion`. |
| El menú lateral aparece vacío | Falta cargar `seed_demo.sql` (paso 2). |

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
