<?php
// Development router for `php -S` (emulates the Apache rewrite rules).
//   php -S 127.0.0.1:8080 -t public tools/dev/router.php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file(__DIR__ . '/../../public' . $path)) {
    return false;
}
require __DIR__ . '/../../public/index.php';
