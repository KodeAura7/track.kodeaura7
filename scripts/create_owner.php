<?php
declare(strict_types=1);
// Usage: php scripts/create_owner.php "Owner Name" owner@example.com 'password'
// Creates the single owner account. Refuses if an owner already exists.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
if ($argc !== 4) { fwrite(STDERR, "Usage: php scripts/create_owner.php NAME EMAIL PASSWORD\n"); exit(1); }
[, $name, $email, $password] = $argv;
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { fwrite(STDERR, "Invalid email.\n"); exit(1); }
if (strlen($password) < 10) { fwrite(STDERR, "Password must be at least 10 characters.\n"); exit(1); }

$file = dirname(__DIR__) . '/app/config.php';
if (!is_file($file)) { fwrite(STDERR, "Create app/config.php first.\n"); exit(1); }
$db = (require $file)['db'];
$pdo = new PDO("mysql:host={$db['host']};dbname={$db['name']};charset={$db['charset']}", $db['user'], $db['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

if ($pdo->query("SELECT COUNT(*) FROM users WHERE role='owner'")->fetchColumn() > 0) {
    fwrite(STDERR, "An owner account already exists.\n"); exit(1);
}
$pdo->prepare("INSERT INTO users (role, name, email, password_hash, is_active, can_create_tasks) VALUES ('owner', ?, ?, ?, 1, 1)")
    ->execute([$name, strtolower($email), password_hash($password, PASSWORD_DEFAULT)]);
echo "Owner created: $email\n";
