<?php
declare(strict_types=1);

/**
 * Match a request against the route table.
 * Routes: ['METHOD /path/(\d+)' => 'handler_function_name'].
 * Returns [handler, params] or null.
 */
function match_route(array $routes, string $method, string $uri): ?array
{
    $path = parse_url($uri, PHP_URL_PATH);
    $path = is_string($path) ? rawurldecode($path) : '/';
    $path = '/' . trim($path, '/');
    foreach ($routes as $pattern => $handler) {
        [$m, $re] = explode(' ', $pattern, 2);
        if ($m === $method && preg_match('#^' . $re . '$#', $path, $matches)) {
            array_shift($matches);
            return [$handler, array_map('intval_if_numeric', $matches)];
        }
    }
    return null;
}

function intval_if_numeric(string $s): int|string
{
    return ctype_digit($s) ? (int) $s : $s;
}
