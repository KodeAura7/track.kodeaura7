<?php
declare(strict_types=1);

// Front controller: every request lands here (see .htaccess).
define('APP_ROOT', dirname(__DIR__) . '/app');

$configFile = APP_ROOT . '/config.php';
$GLOBALS['config'] = is_file($configFile) ? require $configFile : [];
if (!is_file($configFile) && getenv('KA7_DB_NAME') === false) {
    http_response_code(500);
    exit('Missing app/config.php - copy app/config.sample.php and fill it in.');
}

require APP_ROOT . '/bootstrap.php';

try {
    handle_request();
} catch (Throwable $e) {
    error_log('[tracker] ' . $e);
    if (!headers_sent()) {
        render_error(500);
    }
}
