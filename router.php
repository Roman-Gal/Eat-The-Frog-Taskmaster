<?php
// Development server: php -S 127.0.0.1:8098 -t public router.php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/time.mjs') { header('Content-Type: application/javascript; charset=utf-8'); readfile(__DIR__.'/public/time.mjs'); return true; }
if (in_array($path, ['/app.js', '/app.css'], true)) { return false; }
require __DIR__.'/public/index.php';
