<?php
// Development server: php -S 127.0.0.1:8098 -t public router.php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/time.mjs') { header('Content-Type: application/javascript; charset=utf-8'); readfile(__DIR__.'/public/time.mjs'); return true; }
if (in_array($path, ['/app.js', '/app.css', '/brand.css', '/fonts.css'], true)) { return false; }
if (str_starts_with($path, '/assets/') || str_starts_with($path, '/fonts/')) {
    $file = realpath(__DIR__.'/public'.$path);
    $public = realpath(__DIR__.'/public').DIRECTORY_SEPARATOR;
    if ($file && str_starts_with($file, $public) && is_file($file)) {
        $type = match (strtolower(pathinfo($file, PATHINFO_EXTENSION))) { 'png' => 'image/png', 'svg' => 'image/svg+xml', 'json' => 'application/json', 'ttf' => 'font/ttf', 'txt' => 'text/plain; charset=utf-8', default => null };
        if ($type !== null) { header('Content-Type: '.$type); readfile($file); return true; }
    }
}
require __DIR__.'/public/index.php';
