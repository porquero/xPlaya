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
