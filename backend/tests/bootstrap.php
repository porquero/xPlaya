<?php

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__) . '/vendor/autoload.php';

// phpunit.xml.dist fija APP_ENV=test antes de que esto corra, así que
// bootEnv() carga .env y --si existiera-- .env.test, pero SALTA los .local
// (.env.local, .env.test.local) por diseño de Symfony: son overrides de
// desarrollador y en test conviene que todos corran con la misma base.
//
// Sin este archivo, `vendor/bin/phpunit` nunca leía el DATABASE_URL de
// backend/.env: el contenedor arrancaba sin la variable y cualquier test
// que tocara el kernel (ContainerWiringTest, DataAccessTest,
// GlobalPermissionTest) fallaba con EnvNotFoundException antes de llegar
// a ejecutar una sola aserción. No es un problema de la reestructuración
// de docs/11 - phpunit.xml.dist apuntaba a vendor/autoload.php a secas
// desde la migración original a Symfony, y nadie había corrido la suite
// completa end-to-end sin la variable ya exportada a mano en la terminal.
if (method_exists(Dotenv::class, 'bootEnv')) {
    (new Dotenv())->bootEnv(dirname(__DIR__) . '/.env');
}
