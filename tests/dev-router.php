<?php
// Router for `php -S` on your own computer only (mimics the .htaccess rule: real files are served, the rest goes to index.php).
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$file = __DIR__ . '/../public' . $path;
if ($path !== '/' && is_file($file) && !preg_match('/\.php$/', $file)) { return false; }
require __DIR__ . '/../public/index.php';
