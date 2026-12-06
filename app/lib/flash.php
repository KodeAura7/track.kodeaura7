<?php
declare(strict_types=1);

/** One-shot messages shown after a redirect. 'notice' shares the key the login page already reads. */
function flash_set(string $kind, string $message): void
{
    $_SESSION[$kind === 'error' ? 'flash_error' : 'flash'] = $message;
}

/** @return array{notice: ?string, flash_error: ?string} */
function flash_pull(): array
{
    $out = ['notice' => $_SESSION['flash'] ?? null, 'flash_error' => $_SESSION['flash_error'] ?? null];
    unset($_SESSION['flash'], $_SESSION['flash_error']);
    return $out;
}
