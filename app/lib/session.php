<?php
declare(strict_types=1);

const SESSION_LIFETIME = 28800; // 8 hours

function start_secure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    session_name((string) config('session_name', 'ka7_tracker'));
    session_set_cookie_params([
        'lifetime' => 0,
        // Always Secure in production; only relaxed when debug is on (local http testing).
        'secure'   => !config('debug', false),
        'httponly' => true,
        'samesite' => 'Lax',
        'path'     => '/',
    ]);
    session_start();

    // Absolute lifetime: an old session is wiped.
    $now = time();
    if (isset($_SESSION['started_at']) && $now - (int) $_SESSION['started_at'] > SESSION_LIFETIME) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['started_at'] ??= $now;
}

function destroy_session(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 3600, 'path' => $p['path'], 'domain' => $p['domain'],
            'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax',
        ]);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}
