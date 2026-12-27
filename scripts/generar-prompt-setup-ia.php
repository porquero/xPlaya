<?php

declare(strict_types=1);

/**
 * Regenera docs/setup-ia-prompt-autonomo.md y la copia de lectura
 * docs/setup-ia-contexto-xplaya.md a partir de las fuentes reales
 * (prompt-contexto.md, prompt-formato.md y OperationCatalog.php).
 * No necesita Composer ni base de datos.
 *
 * Uso, desde la raíz del repositorio:  php scripts/generar-prompt-setup-ia.php
 */

$root = dirname(__DIR__);
$setupIa = $root . '/packages/xplaya-core/src/Admin/SetupIa/';
$resources = $root . '/packages/xplaya-core/src/Resources/setup_ia/';

require $setupIa . 'OperationCatalog.php';

use Xplaya\Core\Admin\SetupIa\OperationCatalog;

$read = static function (string $path): string {
    $text = file_get_contents($path);
    if ($text === false) {
        fwrite(STDERR, "No se pudo leer $path\n");
        exit(1);
    }

    return $text;
};

$validator = $read($setupIa . 'SetupPlanValidator.php');
if (!preg_match('/MAX_OPERATIONS = (\d+)/', $validator, $maxOps) || !preg_match('/MAX_NEW_ENTITIES = (\d+)/', $validator, $maxEntities)) {
    fwrite(STDERR, "No se encontraron MAX_OPERATIONS / MAX_NEW_ENTITIES en SetupPlanValidator.php\n");
    exit(1);
}

$context = rtrim($read($resources . 'prompt-contexto.md'));
$format = $read($resources . 'prompt-formato.md');

$hint = static fn (string $type): string => match ($type) {
    'bool' => ' (true/false)',
    'list' => ' (lista)',
    'map' => ' (objeto)',
    default => '',
};
$operations = [];
foreach (OperationCatalog::names() as $op) {
    $args = [];
    foreach (OperationCatalog::required($op) as $name => $type) {
        $args[] = $name . '*' . $hint($type);
    }
    foreach (OperationCatalog::optional($op) as $name => $type) {
        $args[] = $name . $hint($type);
    }
    $operations[] = '- `' . $op . '`: ' . implode(', ', $args);
}
$format = rtrim(strtr($format, [
    '{{OPERACIONES}}' => implode("\n", $operations),
    '{{MAX_OPERACIONES}}' => $maxOps[1],
    '{{MAX_ENTIDADES}}' => $maxEntities[1],
]));

// 1) Copia de lectura del contexto: se conserva su encabezado (todo hasta la primera línea "---").
$copyPath = $root . '/docs/setup-ia-contexto-xplaya.md';
$copy = str_replace("\r\n", "\n", $read($copyPath));
$cut = strpos($copy, "\n---\n");
if ($cut === false) {
    fwrite(STDERR, "docs/setup-ia-contexto-xplaya.md no tiene la línea de corte '---'\n");
    exit(1);
}
file_put_contents($copyPath, substr($copy, 0, $cut + 5) . "\n" . $context . "\n");

// 2) Prompt autónomo para un chat sin la instalación.
$head = <<<'H'
# Setup IA: prompt autónomo para un chat sin la instalación

Generado con `scripts/generar-prompt-setup-ia.php` a partir de `prompt-contexto.md`, `prompt-formato.md` y `OperationCatalog.php` (es una copia: la fuente de verdad son esos archivos; no se edita a mano). Pega TODO lo que está bajo la línea de corte como instrucciones del chat y, en el primer mensaje, entrega el requerimiento. Sin instalación no hay foto del esquema real, así que di en el requerimiento qué entidades ya existen (o «instancia nueva»). La IA debe anotar en `supuestos` lo que no pudo verificar (ids de rol, conectores, moneda base). El plan que salga solo queda validado cuando se pega en la pantalla de Setup IA de una instancia real.

---


H;
file_put_contents($root . '/docs/setup-ia-prompt-autonomo.md', $head . $context . "\n\n" . $format . "\n");

echo "Listo: docs/setup-ia-contexto-xplaya.md y docs/setup-ia-prompt-autonomo.md\n";
