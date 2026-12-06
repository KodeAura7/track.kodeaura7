<?php
declare(strict_types=1);

/**
 * Read a setting using dot notation, e.g. config('db.host').
 * An environment variable overrides app/config.php: KA7_ + path in upper case,
 * e.g. KA7_DB_PASS overrides db.pass. This keeps secrets out of files if wanted.
 */
function config(string $path, mixed $default = null): mixed
{
    $env = getenv('KA7_' . strtoupper(str_replace('.', '_', $path)));
    if ($env !== false && $env !== '') {
        return $env;
    }
    $value = $GLOBALS['config'] ?? [];
    foreach (explode('.', $path) as $key) {
        if (!is_array($value) || !array_key_exists($key, $value)) {
            return $default;
        }
        $value = $value[$key];
    }
    return $value;
}
