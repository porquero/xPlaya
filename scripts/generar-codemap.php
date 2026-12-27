<?php

declare(strict_types=1);

/**
 * Regenera docs/CODEMAP.md a partir de las declaraciones y DocBlocks del
 * motor y de la app. No necesita Composer ni base de datos.
 *
 * Uso, desde la raíz del repositorio:  php scripts/generar-codemap.php
 */

$root = str_replace('\\', '/', dirname(__DIR__));
$target = $root . '/docs/CODEMAP.md';
$core = 'packages/xplaya-core/src';

// Las descripciones escritas a mano (marcadas como inferidas) se conservan.
$inferred = [];
if (is_file($target)) {
    preg_match_all('/^\| (?:★ )?`(\w+)` \|[^|]*\| `([^`]+?):\d+` \| (.+) _\(inferido\)_ \|\r?$/m', (string) file_get_contents($target), $old, PREG_SET_ORDER);
    foreach ($old as $row) {
        $inferred[$row[2] . '#' . $row[1]] = $row[3] . ' _(inferido)_';
    }
}

$firstSentence = static function (string $docBlock): string {
    $lines = [];
    foreach (preg_split('/\R/', $docBlock) as $line) {
        $line = trim(preg_replace('#^\s*(/\*\*|\*/|\*)\s?|\*/\s*$#', '', $line));
        if (str_starts_with($line, '@') || ($line === '' && $lines !== [])) {
            break;
        }
        if ($line !== '') {
            $lines[] = $line;
        }
    }
    $text = implode(' ', $lines);
    if (preg_match('/^(.+?(?<!e\.g|i\.e| ej)\.)(\s|$)/u', $text, $m)) {
        $text = $m[1];
    }
    if (mb_strlen($text) > 240) {
        $text = mb_substr($text, 0, 237) . '...';
    }

    return str_replace('|', '\\|', $text);
};

$symbols = [];
foreach ([$core, 'backend/src'] as $base) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $base, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php' || str_contains(str_replace('\\', '/', $file->getPathname()), '/Resources/')) {
            continue;
        }
        $path = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);
        $source = (string) file_get_contents($file->getPathname());
        if (!preg_match('/^((?:final |abstract |readonly )*)(class|interface|enum|trait) (\w+)([^{]*)/m', $source, $m, PREG_OFFSET_CAPTURE)) {
            continue;
        }
        $name = $m[3][0];
        $head = substr($source, 0, $m[0][1]);
        $doc = '';
        if (preg_match('#(/\*\*(?:(?!\*/).)*\*/)\s*(?:\#\[.*\]\s*)*$#s', $head, $d)) {
            $doc = $d[1];
        }
        $description = $firstSentence($doc);
        if (preg_match('/#\[AsCommand\([^\]]*?name:\s*\'([^\']+)\'[^\]]*?description:\s*\'((?:[^\'\\\\]|\\\\.)*)\'/s', $head, $c)) {
            $description = '`' . $c[1] . '` - ' . str_replace(['\\\'', '|'], ['\'', '\\|'], $c[2]);
        }
        if ($description === '') {
            $description = $inferred[$path . '#' . $name] ?? '(sin DocBlock)';
        }
        preg_match('/\bimplements\s+([^{]+)/', $m[4][0], $i);
        $symbols[$path] = [
            'name' => $name,
            'type' => trim((str_contains($m[1][0], 'final') ? 'final ' : (str_contains($m[1][0], 'abstract') ? 'abstract ' : '')) . $m[2][0]),
            'line' => substr_count($head, "\n") + 1,
            'api' => (bool) preg_match('/^\s*\*\s*@api\b/m', $doc),
            'description' => $description,
            'implements' => isset($i[1]) ? array_map(static fn (string $s): string => basename(str_replace('\\', '/', trim($s))), explode(',', $i[1])) : [],
        ];
    }
}
ksort($symbols);

$table = static function (array $paths) use ($symbols): string {
    $out = "| Símbolo | Tipo | Archivo:línea | Descripción |\n|---|---|---|---|\n";
    foreach ($paths as $path) {
        $s = $symbols[$path];
        $out .= sprintf("| %s`%s` | %s | `%s:%d` | %s |\n", $s['api'] ? '★ ' : '', $s['name'], $s['type'], $path, $s['line'], $s['description']);
    }

    return $out;
};

$api = array_keys(array_filter($symbols, static fn (array $s): bool => $s['api']));
$commit = trim((string) shell_exec('git -C ' . escapeshellarg($root) . ' rev-parse --short HEAD'));

$groups = [];
foreach (array_keys($symbols) as $path) {
    $relative = str_starts_with($path, $core . '/') ? substr($path, strlen($core) + 1) : $path;
    $dir = dirname($relative);
    $groups[$dir === '.' ? '(raíz del motor)' : $dir][] = $path;
}
ksort($groups);

$interfaces = [];
foreach ($symbols as $s) {
    foreach ($s['implements'] as $interface) {
        $interfaces[$interface][] = $s['name'];
    }
}
$own = [];
foreach ($symbols as $s) {
    if ($s['type'] === 'interface' && isset($interfaces[$s['name']])) {
        $own[$s['name']] = ($s['api'] ? '★ ' : '') . '`' . $s['name'] . '` | `' . implode('`, `', $interfaces[$s['name']]) . '`';
    }
}
ksort($own);

$md = "# CODEMAP — índice de símbolos del núcleo\n\n"
    . "> **Commit base:** `$commit` (rama `master`). Los números de línea son los de ese commit; si la base avanzó, regenerar con `php scripts/generar-codemap.php`.\n\n"
    . "Índice de las clases, interfaces y enums del motor (`$core/`) y de la app (`backend/src/`), con archivo, línea de la declaración y una línea de descripción. Complementa a `docs/EXTENDING.md`. **No se edita a mano.**\n\n"
    . "## Cómo leerlo\n\n"
    . "- **★** marca la API pública (`@api` en el DocBlock). Un proyecto extensor puede depender de eso; del resto, no.\n"
    . "- La descripción es la primera frase del DocBlock. _(inferido)_ marca las escritas a partir del código.\n"
    . sprintf("- %d declaraciones: %d en la API pública.\n\n", count($symbols), count($api))
    . "## API pública (`@api`)\n\n" . $table($api);

foreach ($groups as $dir => $paths) {
    $md .= "\n## $dir\n\n" . $table($paths);
}

$md .= "\n## Interfaz → implementación\n\n"
    . "Qué clases implementan cada interfaz. El cableado (alias) está en `$core/Resources/config/services.yaml`.\n\n"
    . "| Interfaz | Implementaciones |\n|---|---|\n";
foreach ($own as $row) {
    $md .= "| $row |\n";
}
$md .= "\n## Eventos\n\nEl núcleo **no define eventos de dominio** (nada que un proyecto extensor pueda escuchar al crear, editar o borrar). Para reaccionar a una operación se usa una regla automática o se decora `DataAccessInterface` (ver `docs/EXTENDING.md`).\n";

file_put_contents($target, $md);
printf("Listo: %d declaraciones, %d en la API pública\n", count($symbols), count($api));
