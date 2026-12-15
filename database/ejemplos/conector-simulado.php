<?php

// Sistema externo de mentira para probar los conectores de xPlaya.
// Arranque:  php -S 127.0.0.1:8099 database/ejemplos/conector-simulado.php
//
//   GET  /health                    -> 200
//   POST /tickets/{id}/estado       -> 200, y anota la llamada en conector-simulado.log
//                                      (503 mientras exista el archivo conector-simulado.falla)
//   GET  /tickets?desde=&pagina=    -> lista de tickets en data.tickets, 2 paginas de 2
//
// Solo para pruebas locales: no pide credenciales ni valida nada.

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$dir = __DIR__;
header('Content-Type: application/json');

if ($path === '/health') {
    echo '{"ok":true}';
    return;
}

if ($method === 'POST' && preg_match('#^/tickets/([^/]+)/estado$#', $path, $m)) {
    $line = date('c') . ' ' . $path . ' idem=' . ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '-')
        . ' auth=' . (isset($_SERVER['HTTP_AUTHORIZATION']) ? 'si' : 'no') . ' body=' . file_get_contents('php://input') . "\n";
    file_put_contents($dir . '/conector-simulado.log', $line, FILE_APPEND);
    if (is_file($dir . '/conector-simulado.falla')) {
        http_response_code(503);
        echo '{"error":"no disponible"}';

        return;
    }
    echo json_encode(['ok' => true, 'id' => $m[1]]);

    return;
}

if ($method === 'GET' && $path === '/tickets') {
    $pages = [
        1 => [['id' => 'TCK-1', 'titulo' => 'Primer ticket', 'prioridad' => ['codigo' => 1]], ['id' => 'TCK-2', 'titulo' => 'Segundo ticket', 'prioridad' => ['codigo' => 2]]],
        2 => [['id' => 'TCK-3', 'titulo' => 'Tercer ticket', 'prioridad' => ['codigo' => 9]]],
    ];
    echo json_encode(['data' => ['tickets' => $pages[(int) ($_GET['pagina'] ?? 1)] ?? []]]);

    return;
}

http_response_code(404);
echo '{"error":"no existe"}';
