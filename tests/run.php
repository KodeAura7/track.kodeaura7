<?php
declare(strict_types=1);
// Run: php tests/run.php   (no database or framework needed; DB-backed checks use an in-memory SQLite stand-in)
define('APP_ROOT', dirname(__DIR__) . '/app');
$GLOBALS['config'] = ['debug' => true];
foreach (['config', 'view', 'csrf', 'router', 'access'] as $l) require_once APP_ROOT . "/lib/$l.php";

$fail = 0; $n = 0;
function check(string $name, bool $ok): void { global $fail, $n; $n++; if (!$ok) { $fail++; echo "FAIL: $name\n"; } }

// escaping
check('e escapes tags', e('<script>"x"&\'') === '&lt;script&gt;&quot;x&quot;&amp;&#039;');

// csrf
$_SESSION = [];
$t = csrf_token();
check('csrf token is 64 hex', (bool) preg_match('/^[0-9a-f]{64}$/', $t));
check('csrf stable in session', csrf_token() === $t);
check('csrf accepts match', csrf_valid($t));
check('csrf rejects wrong', !csrf_valid('abc'));
check('csrf rejects null', !csrf_valid(null));
$_SESSION = [];
check('csrf rejects when no session token', !csrf_valid(''));

// router
$r = ['GET /projects/(\d+)' => 'show', 'POST /login' => 'login', 'GET /' => 'home'];
check('route params', match_route($r, 'GET', '/projects/12?x=1') === ['show', [12]]);
check('route method mismatch', match_route($r, 'GET', '/login') === null);
check('route root', match_route($r, 'GET', '/')[0] === 'home');
check('route trailing slash', match_route($r, 'POST', '/login/')[0] === 'login');
check('route non-numeric id', match_route($r, 'GET', '/projects/abc') === null);

// access + db-backed pieces via SQLite shim
function db(): PDO { static $p = null; if (!$p) { $p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
  $p->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, role TEXT, name TEXT, email TEXT, password_hash TEXT, is_active INT, can_create_tasks INT)');
  $p->exec('CREATE TABLE projects (id INTEGER PRIMARY KEY, client_id INT, name TEXT)');
  $p->exec('CREATE TABLE login_attempts (id INTEGER PRIMARY KEY, email TEXT, ip TEXT, attempted_at TEXT)'); } return $p; }
function db_query(string $sql, array $params = []): PDOStatement { $s = db()->prepare($sql); $s->execute($params); return $s; }
require_once APP_ROOT . '/lib/ratelimit.php';
require_once APP_ROOT . '/lib/session.php';
require_once APP_ROOT . '/lib/auth.php';

$h = password_hash('correct-horse', PASSWORD_DEFAULT);
db_query("INSERT INTO users VALUES (1,'owner','Owner','o@x.in',?,1,1)", [$h]);
db_query("INSERT INTO users VALUES (2,'client','A','a@x.in',?,1,0)", [$h]);
db_query("INSERT INTO users VALUES (3,'client','B','b@x.in',?,1,0)", [$h]);
db_query("INSERT INTO users VALUES (4,'client','Off','off@x.in',?,0,0)", [$h]);
db_query("INSERT INTO projects VALUES (10,2,'A proj')");
db_query("INSERT INTO projects VALUES (11,3,'B proj')");
$u = fn(int $id) => db_query('SELECT * FROM users WHERE id=?', [$id])->fetch();

check('owner sees any project', can_access_project($u(1), 10) && can_access_project($u(1), 11));
check('owner: missing project false', !can_access_project($u(1), 999));
check('client sees own', can_access_project($u(2), 10));
check('client blocked from other', !can_access_project($u(2), 11));
check('client: missing project false', !can_access_project($u(2), 999));
check('deactivated user denied', !can_access_project($u(4), 10));
check('null user denied', !can_access_project(null, 10));

check('login ok', attempt_login('A@x.in ', 'correct-horse', '1.1.1.1')['ok'] === true);
check('login wrong pw', attempt_login('a@x.in', 'nope', '1.1.1.1')['reason'] === 'invalid');
check('login unknown email same reason', attempt_login('zz@x.in', 'nope', '1.1.1.1')['reason'] === 'invalid');
check('deactivated + wrong pw looks invalid', attempt_login('off@x.in', 'nope', '2.2.2.2')['reason'] === 'invalid');
check('deactivated + right pw', attempt_login('off@x.in', 'correct-horse', '2.2.2.2')['reason'] === 'deactivated');

db_query('DELETE FROM login_attempts');
for ($i = 0; $i < 5; $i++) attempt_login('b@x.in', 'bad', '3.3.3.3');
check('blocked after 5 fails from same IP', attempt_login('b@x.in', 'correct-horse', '3.3.3.3')['reason'] === 'blocked');
check('real user on another IP not locked out by a stranger', attempt_login('b@x.in', 'correct-horse', '9.9.9.9')['ok'] === true);
for ($i = 0; $i < 5; $i++) attempt_login('b@x.in', 'bad', '3.3.3.3');
check('other email not blocked', attempt_login('a@x.in', 'correct-horse', '9.9.9.9')['ok'] === true);
db_query("UPDATE login_attempts SET attempted_at = ?", [date('Y-m-d H:i:s', time() - 700)]);
check('block expires after 10 min', attempt_login('b@x.in', 'correct-horse', '3.3.3.3')['ok'] === true);
db_query('DELETE FROM login_attempts');
for ($i = 0; $i < 20; $i++) login_record_failure("u$i@x.in", '8.8.8.8');
check('ip blocked after 20 fails', login_is_blocked('fresh@x.in', '8.8.8.8'));

echo $fail ? "$fail of $n checks FAILED\n" : "All $n checks passed\n";
exit($fail ? 1 : 0);
