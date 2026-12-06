<?php
declare(strict_types=1);

/** The signed-in user row, or null. Reloaded from the DB every request so deactivation is immediate. */
function current_user(): ?array
{
    static $cache = [];
    $id = $_SESSION['user_id'] ?? null;
    if (!is_int($id)) {
        return null;
    }
    if (!array_key_exists($id, $cache)) {
        $row = db_query(
            'SELECT id, role, name, email, is_active, can_create_tasks, password_hash FROM users WHERE id = ?', [$id]
        )->fetch();
        $ok = $row && (int) $row['is_active'] === 1
            // A password reset invalidates sessions opened with the old password.
            && hash_equals(password_fingerprint($row['password_hash']), (string) ($_SESSION['pw'] ?? ''));
        if ($row) {
            unset($row['password_hash']);
        }
        $cache[$id] = $ok ? $row : null;
    }
    if ($cache[$id] === null) {
        destroy_session();
    }
    return $cache[$id];
}

function require_login(): array
{
    $user = current_user();
    if ($user === null) {
        if (wants_json()) {
            json_out(['ok' => false, 'error' => 'Please sign in again.', 'status' => 401], 401);
        }
        redirect('/login');
    }
    return $user;
}

function require_owner(): array
{
    $user = require_login();
    if ($user['role'] !== 'owner') {
        render_error(403);
    }
    return $user;
}

/**
 * Check credentials. Returns ['ok'=>true,'user'=>row] or ['ok'=>false,'reason'=>
 * 'invalid'|'blocked'|'deactivated'].
 * 'deactivated' is only returned after a correct password, so it never reveals which emails exist.
 */
function attempt_login(string $email, string $password, string $ip): array
{
    $email = strtolower(trim($email));
    if (login_is_blocked($email, $ip)) {
        return ['ok' => false, 'reason' => 'blocked'];
    }
    $user = db_query('SELECT * FROM users WHERE email = ?', [$email])->fetch();

    // Always run one password_verify so timing does not reveal unknown emails.
    static $dummy = null;
    $dummy ??= password_hash('not-a-real-password', PASSWORD_DEFAULT);
    $valid = password_verify($password, $user['password_hash'] ?? $dummy) && $user;

    if (!$valid) {
        login_record_failure($email, $ip);
        return ['ok' => false, 'reason' => 'invalid'];
    }
    if ((int) $user['is_active'] !== 1) {
        return ['ok' => false, 'reason' => 'deactivated'];
    }
    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
        $user['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        db_query('UPDATE users SET password_hash = ? WHERE id = ?', [$user['password_hash'], $user['id']]);
    }
    login_clear_failures($email);
    return ['ok' => true, 'user' => $user];
}

function password_fingerprint(string $hash): string
{
    return hash('sha256', $hash);
}

/** Start the signed-in session (new session id prevents fixation). */
function login_user(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['role'] = $user['role'];
    $_SESSION['pw'] = password_fingerprint($user['password_hash']);
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    $_SESSION['started_at'] = time();
}
