<?php
declare(strict_types=1);

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

/** Hidden input for forms. */
function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

/** True when the submitted token (POST field or X-CSRF-Token header) matches the session token. */
function csrf_valid(?string $submitted): bool
{
    $expected = $_SESSION['csrf'] ?? '';
    return is_string($submitted) && $expected !== '' && hash_equals($expected, $submitted);
}

function csrf_submitted(): ?string
{
    $t = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? request_input()['_csrf'] ?? null;
    return is_string($t) ? $t : null;
}
