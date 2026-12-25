# Instalación y puesta en marcha

Guía para clonar xPlaya desde GitHub y dejarlo corriendo, en desarrollo y en
producción. Volver al [README](README.md).

- [Instalar con el asistente](#instalar-con-el-asistente)
- [Requisitos](#requisitos)
- [1. Clonar e instalar dependencias](#1-clonar-e-instalar-dependencias)
- [2. Crear las bases de datos](#2-crear-las-bases-de-datos)
- [3. Configurar el entorno](#3-configurar-el-entorno)
- [4. Descargar los assets de la interfaz](#4-descargar-los-assets-de-la-interfaz)
- [5. Crear tu primer usuario administrador](#5-crear-tu-primer-usuario-administrador)
- [6. Arrancar](#6-arrancar)
- [7. Verificar la instalación](#7-verificar-la-instalación)
- [Setup IA (opcional)](#setup-ia-opcional)
- [Pasar a producción](#pasar-a-producción)
- [Problemas frecuentes](#problemas-frecuentes)

## Instalar con el asistente

Para una instancia nueva de uso real no hace falta escribir `.env.local` ni cargar SQL a mano. Deja los datos justos para operar: el rol Administrador, el menú, las etiquetas, la ayuda, tu usuario, la zona horaria y la moneda base. No trae datos de ejemplo ni las entidades Cuenta y Contacto.

1. **Sube el código.** Con git: clona y ejecuta, dentro de `backend/`, `composer install --no-dev --optimize-autoloader` y `php bin/console importmap:install`. Sin consola en el servidor: genera el paquete en tu equipo con `scripts/empaquetar.ps1 -IncluirVendor` (con las dependencias y los archivos de la interfaz ya descargados) y descomprímelo en el servidor.
2. **Crea la base de datos** vacía y un usuario con todos los permisos sobre ella (por ejemplo desde cPanel).
3. **Apunta el sitio a `backend/public`.** Si el sitio es una carpeta, copia `backend/_htaccess` como `backend/public/.htaccess` y ajusta `RewriteBase`. El usuario del servidor web debe poder escribir en `backend/`, `backend/var/`, `backend/config/` y `backend/public/`.
4. **Abre la dirección del sitio.** El asistente pide una clave que está en `backend/var/install.key` (así solo instala quien tiene acceso al servidor), revisa los requisitos y pide la base de datos, el primer administrador, la región, la moneda y, si quieres, el correo.
5. **Programa las tareas (cron)** que muestra la última pantalla.

Se instala **una sola vez**: al terminar queda `backend/config/installed.lock`, y el asistente tampoco aparece si ya hay una `DATABASE_URL` configurada ni escribe sobre una base que ya tiene tablas de xPlaya. Si la instalación falla, no deja tablas creadas y se puede reintentar.

Lo mismo se puede hacer por consola, desde `backend/`: `php bin/console xplaya:install` (pregunta lo que falte; con `-n` lee las claves de `XPLAYA_DB_PASSWORD` y `XPLAYA_ADMIN_PASSWORD`).

Los pasos que siguen son la instalación manual, pensada para desarrollo.

## Requisitos

- Git y acceso a internet (Composer y el instalador de assets descargan paquetes).
- PHP 8.2 o superior, con las extensiones `pdo_mysql`, `mbstring`, `xml`, `curl`, `zip`, `bcmath` y `dom`.
- Composer 2.
- MariaDB 10.6+ o MySQL 8.

En Debian/Ubuntu/WSL, `docs/06` trae los comandos `apt` exactos.

## 1. Clonar e instalar dependencias

```
git clone https://github.com/porquero/xPlaya.git
cd xPlaya/backend
composer install
```

El motor vive en `packages/xplaya-core` y `backend/` lo toma como paquete local, así que un solo `composer install` en `backend/` deja todo listo.

### Actualizar una instancia que ya existía

Después de traer cambios (`git pull`), desde `backend/` y en este orden:

1. **Dependencias:** `composer install` (con `--no-dev --optimize-autoloader` en producción). Cada versión puede sumar dependencias; por ejemplo, la impresión de registros a PDF usa `dompdf/dompdf`, y sin instalarla la vista previa falla con `Attempted to load class "Options" from namespace "Dompdf"`. Para comprobarlo: `composer show dompdf/dompdf`.
2. **Copia del núcleo:** si `vendor/playa/xplaya-core` es una carpeta y no un enlace (`ls -la vendor/playa/`), `composer install` no la vuelve a copiar aunque el núcleo haya cambiado. Refréscala con `composer reinstall playa/xplaya-core`. Si no lo haces, el servidor sigue con el núcleo viejo y aparecen errores como `Unsupported env var prefix "xplaya_dsn"` o cambios de plantillas que no se ven.
3. **Migraciones:** `php bin/console xplaya:migrate --status` lista los archivos de `database/migraciones/` que tu base aún no tiene, y `php bin/console xplaya:migrate` los aplica en orden (pregunta si hiciste un respaldo; en un script de despliegue usa `-n`). **La primera vez** en una base que ya existía, ejecuta una sola vez `php bin/console xplaya:migrate --baseline`: marca como aplicado, sin ejecutarlo, lo que la base ya tiene. Antes de marcar comprueba que existan las tablas y columnas que esos archivos crean, y si falta algo se niega y lo lista. Si tu base está atrasada, marca solo hasta la última migración que sí tiene (`--baseline=ARCHIVO.sql`, inclusive) y deja que `xplaya:migrate` aplique el resto; `--force` salta la comprobación. Sin ningún baseline el comando se niega a correr. Un archivo ya aplicado que se modificó bloquea todo: un cambio nuevo va siempre en un archivo nuevo. MariaDB no deshace los cambios de esquema; si un archivo falla a medias, termínalo a mano y márcalo con `--baseline=ARCHIVO.sql`. Los archivos usan el prefijo `xplaya_`; con otro prefijo, ajústalos antes. Si aplicas un `.sql` a mano con `mysql`, agrega `--default-character-set=utf8mb4`; si no, las tildes quedan dañadas (`SelecciÃ³n`). Detalle en [`docs/128`](docs/128-migraciones-automaticas.md).
4. **Ayuda:** si cambió `packages/xplaya-core/src/Resources/help/administracion.yaml`, impórtala: `php bin/console xplaya:help:import ../packages/xplaya-core/src/Resources/help/administracion.yaml`. Una guía solo se actualiza si subió su `version`; las que ya existen y no cambiaron se dejan igual. Con `--dry-run` ves qué haría sin escribir nada.
5. **Assets:** si cambió algo en `backend/assets/` y la instancia es de producción, vuelve a compilar: `php bin/console asset-map:compile`.
6. **Caché:** `php bin/console cache:clear` (en producción, `--env=prod`). Las plantillas Twig y el catálogo de esquema se guardan compilados y un cambio de código no los vacía por sí solo; sin este paso puedes ver la versión anterior de una pantalla (el pie de página, por ejemplo). La impresión escribe en `var/cache/<entorno>/xplaya_print`, así que `var/` debe ser escribible por el usuario del servidor web.
7. **Navegador:** recarga sin caché (Ctrl+F5) para tomar el CSS y el JS nuevos.

## 2. Crear las bases de datos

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
mysql -u xplaya -p xplaya -e "source ../database/seed_base.sql"
mysql -u xplaya -p xplaya -e "source ../database/seed_demo.sql"
```

- `schema.sql` ya trae el esquema en su forma final. Los archivos de `database/migraciones/` sirven solo para actualizar una base que ya existía; en una instalación nueva no se ejecutan. Después de cargar el esquema, ejecuta una vez `php bin/console xplaya:migrate --baseline` para que las futuras actualizaciones partan desde aquí.
- `seed_base.sql` carga lo que toda instalación necesita: el rol Administrador con sus permisos, el menú y las etiquetas en inglés. Sin él el menú queda vacío.
- `seed_demo.sql` es opcional: un CRM B2B de ejemplo con las entidades Cuenta y Contacto, roles, equipos, usuarios y registros. Se carga después de `seed_base.sql`.
- La forma `-e "source ..."` funciona igual en PowerShell, CMD, Linux y macOS.

## 3. Configurar el entorno

Crea `backend/.env.local`. Es un archivo personal que Git ignora, y ahí van tus datos reales:

```
APP_ENV=dev
APP_DEBUG=1
APP_SECRET=una-cadena-aleatoria-larga
DATABASE_URL="mysql://xplaya:CAMBIA_ESTA_CLAVE@127.0.0.1:3306/xplaya?serverVersion=10.11.14-MariaDB&charset=utf8mb4"
```

- `APP_DEBUG=1` es necesario en desarrollo para ver los estilos y scripts: en modo `dev`, AssetMapper solo sirve los assets si el debug está encendido. Sin él, la pantalla carga pero todos los `/assets/...` responden 404.
- Una forma de generar `APP_SECRET`: `php -r "echo bin2hex(random_bytes(16));"`.
- Si abres varias instalaciones desde el mismo host (por ejemplo `localhost` con puertos distintos), agrega a cada `.env.local` un `INSTANCE_ID=` propio (letras, números y guion bajo): el navegador comparte las cookies entre puertos y, sin esto, las instalaciones se pisan la sesión. Con un subdominio por instalación no hace falta.
- Ajusta `serverVersion` a tu servidor (por ejemplo `8.0.36` para MySQL 8).
- Si tu copia no trae `backend/.env`, créalo vacío (`APP_ENV=dev`) o define esas variables en `.env.local`: Symfony y phpunit lo leen al arrancar. No pongas ahí claves reales.
- La clave de `DATABASE_URL` se puede escribir tal cual, con caracteres como `# ? / @ [ ] { } ~`: xPlaya los escapa antes de leer la URL.
- Para los tests de integración, `backend/.env.test` apunta a la base `xplaya_test`. Ajusta ahí el usuario y la clave de tu entorno, sin subir tu clave real a Git.

## 4. Descargar los assets de la interfaz

La interfaz usa Tabler, que se descarga con AssetMapper y no queda versionado en el repositorio:

```
php bin/console importmap:install
```

## 5. Crear tu primer usuario administrador

Los usuarios del seed nacen sin contraseña. Elige uno (por ejemplo `camila.soto@example.com`), asígnale una contraseña y otórgale el privilegio de administración:

```
php bin/console xplaya:user:set-password camila.soto@example.com
php bin/console xplaya:user:set-admin camila.soto@example.com
```

El segundo comando habilita las pantallas de `/admin` (esquema, menú, Setup IA).

## 6. Arrancar

Desde `backend/`:

```
php -S 127.0.0.1:8000 -t public
```

Abre http://127.0.0.1:8000/login e ingresa con el email y la contraseña del paso anterior.

## 7. Verificar la instalación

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

## Setup IA (opcional)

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

## Pasar a producción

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

5. Las reglas programadas (por ejemplo el aviso de tareas por vencer) y el envío de correos necesitan un cron cada minuto: `* * * * * cd /ruta/al/proyecto/backend && php bin/console xplaya:automation:run-scheduled` y, para los correos, `php bin/console xplaya:notification:send`. Las sesiones se guardan en `backend/var/sessions`: esa carpeta debe poder escribirse, y `APP_SECRET` no debe cambiar entre despliegues (si cambia, nadie conserva la sesión).

6. Apunta el servidor web (Apache, nginx) a `backend/public` como raíz del sitio, con reescritura de las rutas que no son archivos hacia `index.php`. `php -S` es solo para desarrollo.

   **Si la API responde con error 500 aunque mandes el token** (`Authorization: Bearer ...`), el servidor está descartando ese encabezado antes de que llegue a PHP. Es habitual en hosting compartido (cPanel con PHP-FPM o CGI). Agrega estas líneas al `.htaccess` de `backend/public`, antes de la regla que redirige a `index.php`:

   ```apache
   RewriteEngine On
   RewriteCond %{HTTP:Authorization} .
   RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
   ```

   En LiteSpeed, si lo anterior no basta, usa `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1`. Para comprobarlo: una llamada a `/api/entities/...` sin token debe dar 401 y con un token válido debe autenticar.

Después de cada despliegue, repite los pasos de [Actualizar una instancia que ya existía](#actualizar-una-instancia-que-ya-existía): dependencias, copia del núcleo, migraciones, ayuda, assets y caché.

Para volver a desarrollo en la misma carpeta, borra `public/assets/`: si queda, tapa lo que AssetMapper serviría en `dev`.

## Problemas frecuentes

| Síntoma | Qué revisar |
|---|---|
| La pantalla se ve sin estilos | Falta `php bin/console importmap:install` (paso 4). |
| Sin estilos, y el log del servidor muestra `No route found for "GET /assets/..."` (404) | Falta `APP_DEBUG=1` en `.env.local` (paso 3). Corre `cache:clear` y comprueba que diga `debug true`. En `APP_ENV=prod` hay que compilar los assets: ver "Pasar a producción". |
| Error 500 en `/login` con `The asset "./assets/app.js" cannot be found` | Faltan `assets/app.js` y `assets/styles/app.css`, que son del repositorio. Restáuralos con `git restore assets`. |
| Un cambio en `.env.local` o en la configuración no surte efecto | Ejecuta `php bin/console cache:clear` (y `--env=test` para los tests). |
| El login rechaza a un usuario del seed | Asígnale contraseña con `xplaya:user:set-password` (paso 5). |
| `/admin/...` responde acceso denegado | Falta `xplaya:user:set-admin` para ese usuario (paso 5). |
| La API da 500 con `Cannot build a UserContext ... got null` pese a enviar el token | El servidor descarta el encabezado `Authorization`: ver el paso 6 de "Pasar a producción" (`.htaccess`). |
| Error de conexión a la base | Revisa `DATABASE_URL` en `.env.local`: usuario, clave, nombre de la base y `serverVersion`. |
| `Unsupported env var prefix "xplaya_dsn"` | El servidor tiene una copia vieja del núcleo en `vendor/`. Ejecuta `composer reinstall playa/xplaya-core` y `php bin/console cache:clear --env=prod`. |
| `Malformed parameter "url"` | Tu versión no trae el escape automático de `DATABASE_URL`: actualiza (ver arriba) o escapa a mano la clave (`#` → `%23`, `}` → `%7D`, `[` → `%5B`). |
| Subí cambios y no se ven en el navegador | `cache:clear` (plantillas compiladas), `asset-map:compile` si tocaste CSS o JS, y Ctrl+F5. |
| Una pantalla de ayuda no muestra lo nuevo | Falta `xplaya:help:import` (la guía solo se actualiza si subió su `version`). |
| El menú lateral aparece vacío | Falta cargar `seed_base.sql` (paso 2). |
| Aparece el asistente de instalación en una instancia que ya funcionaba | Falta su `.env.local` (o la `DATABASE_URL`): restáuralo. No completes el asistente. |
