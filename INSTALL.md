# Instalación y puesta en marcha

Guía para clonar xPlaya desde GitHub y dejarlo corriendo, en desarrollo y en
producción. Volver al [README](README.md).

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

Después de traer cambios (`git pull`), antes de probar nada:

1. Ejecuta de nuevo `composer install` en `backend/`. Cada versión puede sumar dependencias; por ejemplo, la impresión de registros a PDF usa `dompdf/dompdf`, y sin instalarla la vista previa falla con `Attempted to load class "Options" from namespace "Dompdf"`. Para comprobarlo: `composer show dompdf/dompdf`.
2. Aplica, en orden, los archivos nuevos de `database/migraciones/` que tu base aún no tenga (la impresión de registros trae `98-impresion-de-registros.sql`).
3. Vacía la caché: `php bin/console cache:clear`. La impresión escribe en `var/cache/<entorno>/xplaya_print`, así que `var/` debe ser escribible por el usuario del servidor web.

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
mysql -u xplaya -p xplaya -e "source ../database/seed_demo.sql"
```

- `schema.sql` ya trae el esquema en su forma final. Los archivos de `database/migraciones/` sirven solo para actualizar una base que ya existía; en una instalación nueva no se ejecutan.
- `seed_demo.sql` carga roles, usuarios de ejemplo, el menú lateral y datos de demostración (un CRM B2B de ejemplo). Sin él el menú queda vacío.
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
- Ajusta `serverVersion` a tu servidor (por ejemplo `8.0.36` para MySQL 8).
- `backend/.env` trae valores de ejemplo (`USUARIO`, `BASEDATOS`). `.env.local` los reemplaza, así que no necesitas editar `.env`.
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

5. Apunta el servidor web (Apache, nginx) a `backend/public` como raíz del sitio, con reescritura de las rutas que no son archivos hacia `index.php`. `php -S` es solo para desarrollo.

Después de cada despliegue:
- Ejecuta `php bin/console cache:clear`. En producción el catálogo de esquema se guarda en una caché de archivos que un cambio de código no vacía por sí solo.
- Si cambió algo en `assets/`, vuelve a ejecutar `asset-map:compile`.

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
| Error de conexión a la base | Revisa `DATABASE_URL` en `.env.local`: usuario, clave, nombre de la base y `serverVersion`. |
| El menú lateral aparece vacío | Falta cargar `seed_demo.sql` (paso 2). |
