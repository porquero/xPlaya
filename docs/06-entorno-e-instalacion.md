---
title: Entorno de ejecución e instalación de herramientas
fecha: 2026-08-29
---

# Qué es exactamente el "puente" a tu carpeta

Antes de instalar nada, confirmé algo que tú mismo anticipaste: el shell remoto con el que opero sobre tu carpeta (`$HOME/mnt/xPlaya`) **no es tu WSL real**. Es una VM Linux propia de esta sesión, aislada, sin privilegios de root (`sudo` está bloqueado explícitamente) y sin salida general a internet (el proxy de red rechaza todo con 403, incluido `apt-get update`). Lo único que comparte con tu máquina es el contenido de esa carpeta - ni tu PHP, ni tu Composer, ni tu MariaDB locales son visibles ni usables desde ahí.

Por separado, mi propio entorno cloud (donde sí tengo PHP 8.4, Composer y puedo instalar MariaDB) tampoco tiene salida a Packagist (`repo.packagist.org` da 403 en el proxy de red de esta organización, mientras que sí puedo llegar a otros registros como npm/PyPI) - es una política de red de la organización, no algo que pueda sortear. Es decir: **ni el puente a tu carpeta ni mi propio sandbox pueden ejecutar `composer install` por ti.** Tiene que correr en tu WSL real, que es el único de los tres entornos con salida a internet sin restricciones.

Esto cierra la pregunta 1 de `docs/00`: no instalé Slim/Doctrine DBAL porque no puedo, no porque decidiera esperar.

# Qué validé igual, sin poder instalar

Con PHP 8.4 (ya presente en mi sandbox) armé una réplica exacta de `backend/core/` y corrí dos scripts contra ella:

1. Un smoke test de `Schema/*` (el registro de las 6 entidades, el mapeo camelCase↔snake_case, las exclusiones de campos System/Internal, que cada layout referencia campos que existen) - 100% en PHP puro, sin dependencias.
2. Un test de integración de `Access/ScopeResolver.php` y `Access/FieldSecurity.php` contra una MariaDB real (instalada solo en mi sandbox, con tu `schema.sql` + `seed_demo.sql` cargados) - usando `PdoPermissionGateway`, que habla PDO puro, sin Doctrine.

Los 15 escenarios pasaron, incluyendo los 3 requisitos de validación del prototipo (ver docs/05 para el detalle). El código que quedó en tu carpeta es exactamente el que pasó esas pruebas (mismos checksums) - no es una versión "a ciegas" sin verificar, sólo no puede ejecutarse en tu propia máquina todavía.

# Comandos para tu WSL

Corre esto en tu terminal WSL (Ubuntu/Debian), no aquí:

```bash
# 1) PHP 8.2+ y las extensiones que composer.json necesita
sudo apt update
sudo apt install -y php8.3 php8.3-cli php8.3-mbstring php8.3-xml php8.3-curl \
    php8.3-mysql php8.3-zip php8.3-bcmath php8.3-dom

# 2) Composer
curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer

# 3) MariaDB (servidor local para desarrollo)
sudo apt install -y mariadb-server mariadb-client
sudo service mariadb start
sudo mysql -e "CREATE DATABASE xplaya CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
sudo mysql -e "CREATE DATABASE xplaya_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
sudo mysql -e "CREATE USER 'xplaya'@'localhost' IDENTIFIED BY 'CAMBIA_ESTA_CLAVE';"
sudo mysql -e "GRANT ALL PRIVILEGES ON xplaya.* TO 'xplaya'@'localhost';"
sudo mysql -e "GRANT ALL PRIVILEGES ON xplaya_test.* TO 'xplaya'@'localhost';"

# 4) Dependencias PHP del proyecto (esto SÍ necesita tu internet, no el mío)
cd /mnt/c/Users/criff/OneDrive/Documentos/Prgs/xPlaya/backend
composer install

# 5) Cargar el esquema y los datos de ejemplo en xplaya (desarrollo)
mysql -u xplaya -p xplaya < ../database/schema.sql
mysql -u xplaya -p xplaya < ../database/seed_demo.sql

# xplaya_test la recarga phpunit solo, en cada corrida (DROP/CREATE +
# seed_demo.sql antes de cada test de integracion) - alcanza con que exista
# y que xplaya tenga privilegios, no hace falta cargarle nada a mano.
mysql -u xplaya -p xplaya_test < ../database/schema.sql

# 6) Correr los tests
vendor/bin/phpunit
```

El paso 6 ya no necesita variables de entorno: `backend/.env.test` fija
`DATABASE_URL` apuntando a `xplaya_test`, y `tests/bootstrap.php` la carga
antes de que arranque el kernel. `XPLAYA_TEST_DSN` y compañía eran de los
scripts PHP crudos previos a la migración a Symfony (docs/07) - ya no
existen, así que si los ves mencionados en algún lado viejo, ignóralos.

Ajusta la ruta del paso 4 a donde OneDrive monta la carpeta dentro de tu WSL (normalmente bajo `/mnt/c/Users/...`, como en el ejemplo). Si `php8.3` no existe en tus repositorios de apt (depende de tu versión de Ubuntu), el paquete equivalente en Ubuntu 24.04 es `php8.3`, y en versiones más viejas puede requerir el PPA `ppa:ondrej/php` - dime qué versión de Ubuntu corre tu WSL (`lsb_release -a`) si el primer bloque falla y te doy los comandos exactos.

Cuando corras `composer install`, avísame si algo falla - puede haber un conflicto de versiones que no vi porque nunca llegué a resolver el árbol de dependencias real contra Packagist.

# Auth + API (docs/12)

Esta sección se agregó junto con la implementación de docs/12. Tres pasos nuevos sobre lo de arriba.

## 1) Actualizar dependencias

`packages/xplaya-core/composer.json` ahora declara explícitamente `symfony/security-http`, `symfony/routing`, `symfony/console` y `symfony/event-dispatcher`. Ya estaban instalados como dependencias transitivas de `symfony/security-bundle` y `symfony/framework-bundle` (por eso los tests pueden correr sin este paso), pero conviene regenerar el lock para que quede prolijo:

```bash
cd backend
composer update playa/xplaya-core --with-all-dependencies
```

## 2) Cargar la base con la columna nueva

`schema.sql` sumó `api_token_selector` a `xplaya_user`. Si ya tenías `xplaya`/`xplaya_test` cargadas de antes, hay que recrearlas (no hay migraciones todavía - `SchemaSynchronizer` es justamente lo que falta para no tener que hacer esto a mano, ver docs/10):

```bash
mysql -u xplaya -p xplaya < ../database/schema.sql
mysql -u xplaya -p xplaya < ../database/seed_demo.sql
mysql -u xplaya -p xplaya_test < ../database/schema.sql
```

## 3) Probar la API a mano

`seed_demo.sql` trae una credencial de servicio de prueba ya activa (`user-svc-bi`, rol "Integration Service", solo lectura y sin ver `creditLimit` - ver database/seed_demo.sql). Es un token de demo, no un secreto real, pensado exactamente para esto:

```bash
curl -H "Authorization: Bearer 0b2a7b64d426530f785a2875.b866f08b943fbae461ecf9e2a5c1d453848c49c34423d2736c13c468d40688e4" \
     http://localhost:8000/api/entities/Account
```

Para crear una credencial propia (la única forma que existe hoy - no hay UI, ver docs/12 §6):

```bash
bin/console xplaya:api-credential:create "Autofocus produccion" "Integration Service"
```

El token se muestra una sola vez, en esa salida. Si se pierde, no hay forma de recuperarlo - solo crear uno nuevo.

# SchemaSynchronizer (docs/10 §7)

`schema.sql` sumó `xplaya_entity_definition` y `xplaya_field_definition` - si recargaste la base para la sección anterior ya las tenés; si no, repetí el paso 2 de arriba.

Crear una entidad nueva (tabla vacía, solo columnas de sistema) y agregarle un campo - las dos únicas operaciones que existen hoy, sin cola y sin cambio de tipo (docs/10 §7):

```bash
bin/console xplaya:schema:create-entity "Vendor" "vendor" --own-scope
bin/console xplaya:schema:add-field "Vendor" "taxId" "tax_id" string
bin/console xplaya:schema:add-field "Vendor" "active" "active" bool --not-null --default=1
```

Una vez creada, "Vendor" es una entidad más para el resto del motor: aparece en `/api/entities/Vendor` igual que Account o Task en cuanto algún rol tenga permiso sobre ella en `role_permission` (eso todavía se hace a mano, no hay Entity Manager - ver docs/10 §7 sobre qué falta).

# Cambio de tipo de un campo (docs/10 §8)

Esta sección se agregó junto con la Fase 2 de `SchemaSynchronizer`: cambio de tipo de un campo vía *expand and contract*. A diferencia de todo lo anterior, esto trae **tres paquetes nuevos de Symfony** que hay que instalar de verdad - no son transitivos de nada que ya estuviera.

## 1) Instalar Symfony Messenger, Lock y Workflow

`packages/xplaya-core/composer.json` ya declara `symfony/messenger`, `symfony/lock` y `symfony/workflow` (todos `^7.4`), pero eso solo dice qué se necesita - hasta que corras esto no están en `vendor/`:

```bash
cd backend
composer update playa/xplaya-core --with-all-dependencies
```

Sin este paso el contenedor no arranca: `services.yaml` referencia `Symfony\Component\Lock\Store\PdoStore`, `Symfony\Component\Lock\LockFactory` y los handlers de Messenger apenas se carga.

## 2) Cargar la base con las tablas y columna nuevas

`schema.sql` sumó `xplaya_schema_job`, `xplaya_lock_keys` (la tabla que espera el `PdoStore` de Symfony Lock) y la columna `deprecated` en `xplaya_field_definition`. Recargá igual que en los pasos anteriores:

```bash
mysql -u xplaya -p xplaya < ../database/schema.sql
mysql -u xplaya -p xplaya < ../database/seed_demo.sql
mysql -u xplaya -p xplaya_test < ../database/schema.sql
```

## 3) Probar el cambio de tipo a mano

```bash
bin/console xplaya:schema:create-entity "Vendor" "vendor"
bin/console xplaya:schema:add-field "Vendor" "amount" "amount" int

bin/console xplaya:schema:change-field-type "Vendor" "amount" "amountDecimal" "amount_decimal" decimal
# imprime un job id - con el transporte sincrono por defecto (sin
# "routing:" en framework.yaml) el backfill ya termino cuando el comando
# devuelve el control, no hace falta un worker aparte.

bin/console xplaya:schema:job-status <job-id>
bin/console xplaya:schema:contract-field-type <job-id>
# recien aca "amount" pasa a deprecated=1 y desaparece de listFields/detailFields
```

## Verificación de esta fase - lo importante

Todo lo que es SQL/lógica de negocio (la conversión de tipos, el backfill por lotes, la exclusión de un campo deprecado del layout) se verificó contra MariaDB real. Lo que **no** se pudo verificar en mi entorno de desarrollo, por no tener acceso a Packagist para instalar `symfony/messenger`/`lock`/`workflow`, es el cableado real de esos tres componentes con el contenedor de Symfony - eso es exactamente lo que corre por primera vez cuando ejecutás `vendor/bin/phpunit` después del paso 1 de arriba. `backend/tests/Integration/FieldTypeChangeTest.php` es la prueba de eso: si algo en `services.yaml` está mal cableado, o algún nombre de la API de Symfony Lock/Workflow no es el que asumí, es ahí donde va a fallar - no en un test que yo ya corrí con un stand-in.

# Checklist al subir de LTS de Symfony

Esta sección nace de un susto concreto: al implementar docs/10 §7,
`ApiTokenHandler` (docs/12) tenía mal el namespace de
`AccessTokenHandlerInterface` desde el día en que se escribió - no porque
Symfony lo hubiera movido entre versiones tuyas, sino porque se escribió
sin una instalación real de Symfony contra la cual verificarlo, y nadie lo
detectó hasta el primer `vendor/bin/phpunit` de verdad. La política
acordada es que todas las instancias de xPlaya suben de LTS juntas, cuando
vos decidís - así que esto no hace falta correrlo seguido, pero cuando
toque, es esta lista y no una improvisación:

1. **Subir las constraints de una sola vez.** En `packages/xplaya-core/composer.json`, todas las líneas `symfony/*` (hoy `^7.4`) suben juntas a la nueva LTS en el mismo commit. Nunca debería pasar lo que pasó con tu `composer.lock` local (algunos paquetes en v8.x, otros no) sin que sea una decisión explícita.
2. **`composer update` y revisar el diff completo del lock**, no solo los paquetes `symfony/*` - `doctrine/dbal` y otras dependencias transitivas también pueden traer cambios de forma.
3. **Re-auditar a mano cada `use` en `Security/`, `Http/` e `Infrastructure/`** contra el código fuente real de la nueva versión instalada (`vendor/symfony/...`). Son las únicas tres carpetas que `deptrac.yaml` deja importar símbolos de Symfony - todo lo demás (`Access/`, `Schema/`, `Admin/`) es PHP puro y no debería necesitar ni un cambio. Si algo movió de namespace (como pasó hoy con `AccessTokenHandlerInterface`, que vive en `Http\AccessToken\` y no en `Http\Authenticator\`), es en esas tres carpetas donde va a doler.
4. **Correr `deptrac.phar` real contra el árbol completo**, no la auditoría manual que se usó como sustituto en esta pasada por costo de transferencia - una migración de LTS es exactamente el momento de no atajar esto.
5. **`vendor/bin/phpunit` en verde es la condición de cierre**, no un paso opcional al final. Ninguna migración de LTS se da por terminada con tests en rojo, sin importar cuán chico parezca el fallo.
6. **Actualizar esta sección y `CLAUDE.md`** si algo del entorno cambió (versión de PHP requerida, nombres de paquetes apt, etc.) - para que la próxima subida de LTS parta de instrucciones vigentes, no de las de la vez anterior.

## Contraseñas con caracteres especiales en `DATABASE_URL`

Una URL no admite sin escapar `# ? / @ [ ] { } ~ %`; Doctrine fallaba con
`Malformed parameter "url"` ante una contraseña como `sZ9~#1HbOIR}[WlP`. Desde ahora
`config/packages/doctrine.yaml` pasa la variable por el procesador `xplaya_dsn`
(`Infrastructure/Persistence/DatabaseUrlEnvProcessor.php`, en el núcleo). Ojo: si el servidor tiene una copia vieja del núcleo en `vendor/`, `doctrine.yaml` pide un procesador que no existe y falla con `Unsupported env var prefix`; hay que refrescar esa copia (`composer reinstall playa/xplaya-core`), que escapa usuario y contraseña
antes de que Doctrine analice la URL: se puede pegar la contraseña tal cual. Si ya viene
escapada (`%23`) se respeta. Único caso ambiguo: una contraseña con un `%` literal seguido de
dos dígitos hexadecimales.
