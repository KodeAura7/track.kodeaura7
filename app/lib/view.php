<?php
declare(strict_types=1);

/** Escape for HTML output (text and attributes). */
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Up to two initials of a name, for avatars. */
function initials(?string $name): string
{
    $out = '';
    foreach (array_slice(array_filter(preg_split('/\s+/', trim((string) $name)) ?: []), 0, 2) as $part) {
        $out .= mb_strtoupper(mb_substr($part, 0, 1));
    }
    return $out !== '' ? $out : '?';
}

/** Render app/views/<name>.php inside the layout. */
function render(string $name, array $vars = [], int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    extract($vars, EXTR_SKIP);
    ob_start();
    require APP_ROOT . '/views/' . $name . '.php';
    $content = ob_get_clean();
    require APP_ROOT . '/views/layout.php';
}

/** True for the AJAX/JSON endpoints: any /api/ path, or a client that asks for JSON. */
function wants_json(): bool
{
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    return (is_string($path) && str_starts_with($path, '/api/'))
        || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
}

/** Send a JSON response and stop. */
function json_out(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Request fields: the decoded JSON body when sent as application/json, otherwise $_POST. */
function request_input(): array
{
    if (stripos((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== false) {
        $data = json_decode((string) file_get_contents('php://input'), true);
        return is_array($data) ? $data : [];
    }
    return $_POST;
}

function redirect(string $path): never
{
    header('Location: ' . $path, true, 303);
    exit;
}

/** Error pages. Wording from docs/COPY.md section 6. */
function render_error(int $status): never
{
    $pages = [
        403 => ['No access', 'This area is only for the KodeAura7 team.'],
        404 => ['Page not found', "We can't find that page, or you don't have access to it."],
        419 => ['Please try again', 'This page was open for too long. Please reload it and try again.'],
        500 => ['Something went wrong', "It's on our side, not yours. Please try again in a moment."],
    ];
    [$title, $message] = $pages[$status] ?? $pages[500];
    if (wants_json()) {
        json_out(['ok' => false, 'error' => $message, 'status' => $status], $status);
    }
    render('error', ['title' => $title, 'message' => $message], $status);
    exit;
}
