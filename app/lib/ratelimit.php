<?php
declare(strict_types=1);

const LOGIN_WINDOW_SECONDS = 600; // 10 minutes
const LOGIN_MAX_PER_EMAIL = 5; // per email + IP pair, so a stranger cannot lock the real user out
const LOGIN_MAX_PER_IP = 20;

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}

function login_is_blocked(string $email, string $ip): bool
{
    $since = date('Y-m-d H:i:s', time() - LOGIN_WINDOW_SECONDS);
    $byEmail = (int) db_query(
        'SELECT COUNT(*) FROM login_attempts WHERE email = ? AND ip = ? AND attempted_at >= ?', [$email, $ip, $since]
    )->fetchColumn();
    if ($byEmail >= LOGIN_MAX_PER_EMAIL) {
        return true;
    }
    $byIp = (int) db_query(
        'SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at >= ?', [$ip, $since]
    )->fetchColumn();
    return $byIp >= LOGIN_MAX_PER_IP;
}

function login_record_failure(string $email, string $ip): void
{
    db_query('INSERT INTO login_attempts (email, ip, attempted_at) VALUES (?, ?, ?)',
        [substr($email, 0, 190), $ip, date('Y-m-d H:i:s')]);
    // Housekeeping: drop rows older than a day.
    db_query('DELETE FROM login_attempts WHERE attempted_at < ?', [date('Y-m-d H:i:s', time() - 86400)]);
}

function login_clear_failures(string $email): void
{
    db_query('DELETE FROM login_attempts WHERE email = ?', [$email]);
}
