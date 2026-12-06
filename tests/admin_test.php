<?php
declare(strict_types=1);
// Run: php tests/admin_test.php   (owner admin logic; uses an in-memory SQLite stand-in for MySQL)
define('APP_ROOT', dirname(__DIR__) . '/app');
$GLOBALS['config'] = ['debug' => true];
foreach (['config', 'view', 'csrf', 'router'] as $l) require_once APP_ROOT . "/lib/$l.php";

$fail = 0; $n = 0;
function check(string $name, bool $ok): void { global $fail, $n; $n++; if (!$ok) { $fail++; echo "FAIL: $name\n"; } }

function db(): PDO {
    static $p = null;
    if (!$p) {
        $p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $p->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, role TEXT NOT NULL DEFAULT 'client', name TEXT NOT NULL, company TEXT, email TEXT NOT NULL UNIQUE, password_hash TEXT NOT NULL, is_active INT NOT NULL DEFAULT 1, can_create_tasks INT NOT NULL DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
        $p->exec("CREATE TABLE projects (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id INT NOT NULL, name TEXT NOT NULL, description TEXT, status TEXT NOT NULL DEFAULT 'active', created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
        $p->exec("CREATE TABLE tasks (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INT NOT NULL, title TEXT, assignee_user_id INT NULL)");
        $p->exec("CREATE TABLE login_attempts (id INTEGER PRIMARY KEY, email TEXT, ip TEXT, attempted_at TEXT)");
    }
    return $p;
}
function db_query(string $sql, array $params = []): PDOStatement { $s = db()->prepare($sql); $s->execute($params); return $s; }
require_once APP_ROOT . '/lib/admin.php';
require_once APP_ROOT . '/lib/flash.php';

db_query("INSERT INTO users (id, role, name, email, password_hash) VALUES (1,'owner','Owner','owner@x.in','x')");

// --- create client
$r = admin_create_client(['name' => ' Asha ', 'company' => 'Asha Ltd', 'email' => ' Asha@Example.COM ', 'password' => 'longenough1']);
check('create ok', $r['ok'] === true && $r['id'] > 1);
$row = db_query('SELECT * FROM users WHERE id = ?', [$r['id']])->fetch();
check('email lowercased + trimmed', $row['email'] === 'asha@example.com');
check('name trimmed', $row['name'] === 'Asha');
check('role is client', $row['role'] === 'client');
check('password hashed, not plain', $row['password_hash'] !== 'longenough1' && password_verify('longenough1', $row['password_hash']));
check('new client cannot create tasks by default', (int) $row['can_create_tasks'] === 0 && (int) $row['is_active'] === 1);
$asha = $r['id'];

$r = admin_create_client(['name' => 'Dup', 'email' => 'ASHA@example.com', 'password' => 'longenough1']);
check('duplicate email rejected (case-insensitive)', !$r['ok'] && $r['errors']['email'] === 'That email is already in use. Please use a different one.');
$r = admin_create_client(['name' => '', 'email' => '', 'password' => '']);
check('empty fields: all three errors', $r['errors']['name'] === 'Please enter a name.' && $r['errors']['email'] === 'Please enter a valid email.' && $r['errors']['password'] === 'The password needs at least 8 characters.');
check('invalid email', admin_create_client(['name' => 'N', 'email' => 'nope', 'password' => 'longenough1'])['errors']['email'] === 'Please enter a valid email.');
check('7-char password rejected', isset(admin_create_client(['name' => 'N', 'email' => 'n@x.in', 'password' => '1234567'])['errors']['password']));
check('8-char password accepted', admin_create_client(['name' => 'N', 'email' => 'n8@x.in', 'password' => '12345678'])['ok']);
check('73-byte password rejected', isset(admin_create_client(['name' => 'N', 'email' => 'n73@x.in', 'password' => str_repeat('a', 73)])['errors']['password']));
check('long name rejected', isset(admin_create_client(['name' => str_repeat('a', 151), 'email' => 'l@x.in', 'password' => '12345678'])['errors']['name']));
check('failed create adds no row', (int) db_query("SELECT COUNT(*) FROM users WHERE email IN ('nope','l@x.in')")->fetchColumn() === 0);
$r = admin_create_client(['name' => ['x'], 'email' => ['y@x.in'], 'password' => ['abcdefgh']]);
check('array input rejected, no crash', !$r['ok'] && isset($r['errors']['name'], $r['errors']['email'], $r['errors']['password']));

// --- edit client
$r = admin_update_client($asha, ['name' => 'Asha K', 'company' => '', 'email' => 'asha@example.com']);
check('edit keeps own email (not "duplicate")', $r['ok'] && $r['client']['name'] === 'Asha K' && $r['client']['company'] === null);
$other = admin_create_client(['name' => 'Ben', 'email' => 'ben@x.in', 'password' => 'longenough1'])['id'];
check('edit to another client\'s email rejected', isset(admin_update_client($other, ['name' => 'Ben', 'email' => 'asha@example.com'])['errors']['email']));
check('edit missing client -> null', admin_update_client(999, ['name' => 'x', 'email' => 'q@x.in']) === null);
check('cannot edit the owner row via client edit', admin_update_client(1, ['name' => 'Hacked', 'email' => 'h@x.in']) === null);

// --- reset password
db_query("INSERT INTO login_attempts (email, ip, attempted_at) VALUES ('ben@x.in','1.1.1.1','2026-01-01 00:00:00')");
$r = admin_reset_client_password($other, 'brandnewpass');
check('reset ok', $r['ok']);
$h = db_query('SELECT password_hash FROM users WHERE id = ?', [$other])->fetchColumn();
check('new password works, old does not', password_verify('brandnewpass', $h) && !password_verify('longenough1', $h));
check('reset clears login lock', (int) db_query('SELECT COUNT(*) FROM login_attempts')->fetchColumn() === 0);
check('reset too short', isset(admin_reset_client_password($other, 'short')['errors']['password']));
check('reset too short leaves hash alone', password_verify('brandnewpass', db_query('SELECT password_hash FROM users WHERE id = ?', [$other])->fetchColumn()));
check('reset missing -> null', admin_reset_client_password(999, 'brandnewpass') === null);
check('reset cannot hit owner', admin_reset_client_password(1, 'brandnewpass') === null);

// --- deactivate / reactivate
check('deactivate ok', admin_set_client_active($other, false, 1)['ok'] && (int) db_query('SELECT is_active FROM users WHERE id = ?', [$other])->fetchColumn() === 0);
check('reactivate ok', admin_set_client_active($other, true, 1)['ok'] && (int) db_query('SELECT is_active FROM users WHERE id = ?', [$other])->fetchColumn() === 1);
check('owner cannot deactivate self', admin_set_client_active(1, false, 1)['errors']['_form'] === "You can't deactivate your own account.");
check('owner still active', (int) db_query('SELECT is_active FROM users WHERE id = 1')->fetchColumn() === 1);
check('deactivate missing -> null', admin_set_client_active(999, false, 1) === null);

// --- can_create_tasks
check('permission on', admin_set_can_create_tasks($asha, true)['ok'] && (int) db_query('SELECT can_create_tasks FROM users WHERE id = ?', [$asha])->fetchColumn() === 1);
check('permission off', admin_set_can_create_tasks($asha, false)['ok'] && (int) db_query('SELECT can_create_tasks FROM users WHERE id = ?', [$asha])->fetchColumn() === 0);
check('permission missing -> null', admin_set_can_create_tasks(999, true) === null);
check('permission only per client', (int) db_query('SELECT can_create_tasks FROM users WHERE id = ?', [$other])->fetchColumn() === 0);

// --- list clients excludes owner
$list = admin_list_clients();
check('list has clients only', count($list) === 3 && !in_array('owner', array_column($list, 'name'), true));
check('list has no password hashes', !array_key_exists('password_hash', $list[0]));

// --- projects
$p = admin_create_project(['name' => ' Website ', 'description' => '', 'client_id' => (string) $asha]);
check('project create ok', $p['ok'] && $p['client']['name'] === 'Asha K');
$pid = $p['id'];
$prow = db_query('SELECT * FROM projects WHERE id = ?', [$pid])->fetch();
check('project linked, trimmed, active', (int) $prow['client_id'] === $asha && $prow['name'] === 'Website' && $prow['status'] === 'active' && $prow['description'] === null);
check('project needs a name', admin_create_project(['name' => ' ', 'client_id' => (string) $asha])['errors']['name'] === 'Please enter a project name.');
check('project needs a client', admin_create_project(['name' => 'X'])['errors']['client_id'] === 'Please choose a client for this project.');
check('project cannot link to owner', isset(admin_create_project(['name' => 'X', 'client_id' => '1'])['errors']['client_id']));
check('project cannot link to missing client', isset(admin_create_project(['name' => 'X', 'client_id' => '999'])['errors']['client_id']));
check('project bad client id text', isset(admin_create_project(['name' => 'X', 'client_id' => '1 OR 1=1'])['errors']['client_id']));
check('project bad status', isset(admin_create_project(['name' => 'X', 'client_id' => (string) $asha, 'status' => 'bogus'])['errors']['status']));
check('failed project creates nothing', (int) db_query('SELECT COUNT(*) FROM projects')->fetchColumn() === 1);

db_query("INSERT INTO tasks (project_id, title, assignee_user_id) VALUES (?, 'T1', ?), (?, 'T2', 1)", [$pid, $asha, $pid]);
$r = admin_update_project($pid, ['name' => 'Website v2', 'description' => 'New', 'client_id' => (string) $asha]);
check('project edit ok, status kept when omitted', $r['ok'] && admin_find_project($pid)['name'] === 'Website v2' && admin_find_project($pid)['status'] === 'active');
admin_update_project($pid, ['name' => 'Website v2', 'client_id' => (string) $asha, 'status' => 'on_hold']);
check('project status change', admin_find_project($pid)['status'] === 'on_hold');
admin_update_project($pid, ['name' => 'Website v2', 'client_id' => (string) $other]);
check('status kept again on later edit', admin_find_project($pid)['status'] === 'on_hold');
check('moving client re-links project', (int) admin_find_project($pid)['client_id'] === $other);
check('moving client unassigns old client\'s task only', db_query("SELECT assignee_user_id FROM tasks WHERE title='T1'")->fetchColumn() === null && (int) db_query("SELECT assignee_user_id FROM tasks WHERE title='T2'")->fetchColumn() === 1);
check('project edit missing -> null', admin_update_project(999, ['name' => 'x', 'client_id' => (string) $asha]) === null);
check('project edit validation error', isset(admin_update_project($pid, ['name' => '', 'client_id' => (string) $asha])['errors']['name']));
$list = admin_list_projects();
check('project list joins client + task count', count($list) === 1 && $list[0]['client_name'] === 'Ben' && (int) $list[0]['task_count'] === 2);

// --- routes: present, correct verbs, every handler guarded by require_owner
require_once APP_ROOT . '/controllers/AdminController.php';
$src = file_get_contents(APP_ROOT . '/bootstrap.php');
preg_match_all("/'(GET|POST) (\/admin[^']*)'\s*=>\s*'(\w+)'/", $src, $m, PREG_SET_ORDER);
check('14 admin routes registered', count($m) === 14);
$all = file_get_contents(APP_ROOT . '/controllers/AdminController.php');
foreach ($m as [, $verb, $path, $fn]) {
    check("handler $fn exists", function_exists($fn));
    if ($fn === 'admin_clients_deactivate' || $fn === 'admin_clients_reactivate') {
        $body = $fn === 'admin_clients_deactivate' ? 'admin_clients_set_active($id, false)' : 'admin_clients_set_active($id, true)';
        check("$fn delegates to guarded helper", str_contains($all, $body));
        continue;
    }
    preg_match('/function ' . $fn . '\([^)]*\): void\s*\{\s*(?:\$\w+ = )?require_owner\(\)/', $all, $mm);
    check("$fn starts with require_owner()", !empty($mm));
}
check('set_active helper is guarded', (bool) preg_match('/function admin_clients_set_active\([^)]*\): void\s*\{\s*\$owner = require_owner\(\)/', $all));
check('state changes are POST only', !array_filter($m, fn($x) => $x[1] === 'GET' && preg_match('/deactivate|reactivate|password|can-create/', $x[2])));

echo $fail ? "$fail of $n checks FAILED\n" : "All $n checks passed\n";
exit($fail ? 1 : 0);
