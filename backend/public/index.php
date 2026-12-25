<?php

declare(strict_types=1);

use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;
use Xplaya\Core\Access\Install\InstallState;
use Xplaya\Core\Admin\Install\InstallService;
use Xplaya\Core\Http\Install\WebInstaller;
use Xplaya\Core\Infrastructure\Install\EnvFileWriter;
use Xplaya\Core\Infrastructure\Install\KernelPostInstall;
use Xplaya\Core\Infrastructure\Install\PdoInstallDatabase;

// No anunciar la versión de PHP en cada respuesta.
header_remove('X-Powered-By');

// Comprobación previa, antes de cargar nada: sin esto el fallo es una página en blanco.
$missing = null;
if (\PHP_VERSION_ID < 80200) {
    $missing = 'PHP 8.2 o superior (este servidor tiene ' . \PHP_VERSION . ').';
} elseif (!is_file(dirname(__DIR__) . '/vendor/autoload.php')) {
    $missing = 'las dependencias: ejecuta "composer install" dentro de backend/.';
}
if ($missing !== null) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Falta para continuar: ' . $missing;
    exit;
}

require dirname(__DIR__) . '/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__) . '/.env');

// Una instancia sin instalar muestra el asistente, fuera de la aplicación.
$projectDir = dirname(__DIR__);
if (!InstallState::isInstalled($projectDir, $_SERVER['DATABASE_URL'] ?? null)) {
    $database = new PdoInstallDatabase();
    $installer = new InstallService(
        $database,
        new EnvFileWriter($projectDir),
        new KernelPostInstall(new Kernel('prod', false)),
        dirname($projectDir) . '/database',
        $projectDir,
    );
    (new WebInstaller($projectDir, $installer, $database))->handle(Request::createFromGlobals())->send();
    exit;
}

$kernel = new Kernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']);

$request = Request::createFromGlobals();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
