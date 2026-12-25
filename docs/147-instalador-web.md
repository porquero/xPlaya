# 147 — Instalador web

Estado: implementado. Dos cambios respecto del plan:

- El asistente no es un controlador (`Http/Controller/Install*`) sino que corre
  **fuera de la aplicación**: `public/index.php` lo atiende antes de arrancar
  Symfony (`Http/Install/WebInstaller.php`). Así no dependen de la base ni el
  firewall, ni el menú, ni las etiquetas, y una instancia instalada no tiene
  ninguna ruta de instalación.
- El zip de `empaquetar.ps1` lleva ahora `database/` y `backend/.env` como
  `.env.dist`; sin eso un paquete recién descomprimido no arrancaba.

## Objetivo

Al entrar a la URL de una instancia sin instalar aparece un asistente. Al
terminar, el sistema queda listo para operar, sin datos de demostración, y el
instalador no se puede volver a ejecutar.

## Qué se hace antes del asistente

El navegador no corre Composer ni descarga assets. Hace falta una de dos:

- subir un paquete que ya trae `vendor/` y `assets/vendor/`
  (`scripts/empaquetar.ps1 -IncluirVendor`), o
- ejecutar `composer install` y `php bin/console importmap:install`.

Además, la base de datos debe existir (en hosting compartido se crea desde el
panel). El instalador no la crea.

`public/index.php` revisa en PHP simple, antes de cargar Symfony, la versión de
PHP, `vendor/` y los assets. Si falta algo, muestra una página que lo explica.

## Pasos del asistente

1. **Acceso.** Clave de instalación: se genera en `var/install.key` y hay que
   copiarla desde el servidor. Sin ella, cualquiera que llegue primero a la URL
   podría quedarse con la instancia.
2. **Requisitos.** Reutiliza `Admin/SystemRequirements`, más: `.env.local` y
   `var/` escribibles. Un error impide avanzar; una advertencia no.
3. **Base de datos.** Servidor, puerto, base, usuario y clave. Se prueba la
   conexión, se detecta `serverVersion`, se exige MariaDB 10.6+ o MySQL 8,
   permisos para crear tablas y que no haya tablas `xplaya_`.
4. **Primer administrador.** Nombre, correo y contraseña (dos veces).
   Se crea con `is_admin = 1` y el rol Administrador.
5. **Regionales.** Zona horaria, idioma, formato de fecha y hora, moneda base
   (código, nombre, símbolo).
6. **Correo (opcional).** `MAILER_DSN` y remitente.
7. **Confirmar e instalar.** Resumen, sin mostrar contraseñas.

Se generan solos: `APP_SECRET`, `INSTANCE_ID`, `APP_URL` (desde la petición),
`APP_ENV=prod` y `APP_DEBUG=0`.

## Qué ejecuta al instalar

1. Carga `schema.sql`.
2. Carga `database/seed_base.sql` (nuevo): rol Administrador y sus permisos,
   menú, etiquetas es_ES y en_US.
3. Crea el usuario, la moneda y la configuración general.
4. Importa la ayuda contextual.
5. Marca todas las migraciones como aplicadas.
6. Escribe `.env.local`.
7. Crea la marca de instalado, borra la clave de instalación y muestra los
   comandos de cron y el enlace al inicio de sesión.

Si algo falla, informa el paso y borra solo las tablas que creó esa ejecución.

## Impedir la reinstalación

Las tres comprobaciones son independientes; basta una para cerrar el instalador:

- existe la marca `config/installed.lock` (fuera de `var/`, que se suele borrar);
- la base ya tiene tablas `xplaya_`;
- `.env.local` ya trae una `DATABASE_URL` que no es la de ejemplo.

Instalado, las rutas de instalación responden 404. Si la base está caída, se
muestra un error y nunca el instalador. Las instancias actuales (sin marca) se
reconocen por las otras dos y no ven el asistente. Reinstalar exige borrar a
mano la base y los archivos en el servidor.

## Separar datos base y demo

`seed_demo.sql` mezcla hoy lo necesario (menú, etiquetas, moneda, rol
administrador) con el CRM de ejemplo. Se parte en `seed_base.sql` y
`seed_demo.sql`; desarrollo y pruebas cargan los dos.

`schema.sql` además define Account y Contact, que son ejemplo de CRM.
Recomendación: moverlas a la demo y dejar Task, Moneda y Parameter.

## Dónde va el código

- `Infrastructure/Install/`: conexión de prueba, carga de SQL, `.env.local`.
- `Http/Controller/Install*`: asistente con plantilla propia, sin menú ni
  consultas a la base.
- `Command/InstallCommand.php` (`xplaya:install`): el mismo proceso por consola.
- Textos es/en en un diccionario propio: antes de instalar no hay etiquetas.

## Entregas

1. `seed_base.sql`, ajuste de las pruebas y un test que compare una instalación
   nueva contra una base migrada (datos que solo existan en migraciones).
2. Servicio de instalación y `xplaya:install`, con tests sobre MariaDB.
3. Asistente web, bloqueo y comprobación previa.
4. `INSTALL.md`, README y empaquetado.

## Fuera de alcance

Actualizaciones desde el navegador (siguen con `xplaya:migrate`), creación de la
base de datos y cambio del prefijo de tablas.
