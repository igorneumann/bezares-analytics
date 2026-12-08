<?php
/** Punto de entrada único de analytics.bezares.com */
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
    return false; // servidor de pruebas de PHP: los archivos reales tal cual
}
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/ui.php';
require dirname(__DIR__) . '/app/web.php';

$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = $path === '/index.php' ? '/' : (strlen($path) > 1 ? rtrim($path, '/') : $path);
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

// Las visitas que manda visitas.js desde las webs (público, sin sesión ni redirección a https: el script ya llama por https)
if ($path === '/visitas') {
    try {
        DB::ensure_schema();
    } catch (Throwable $e) {
        log_error('BD: ' . $e->getMessage());
        http_response_code(204);
        exit;
    }
    Web::collect($method);
}

enforce_https();
require dirname(__DIR__) . '/app/check.php';
require dirname(__DIR__) . '/app/admin.php';
Admin::handle($method, $path);
