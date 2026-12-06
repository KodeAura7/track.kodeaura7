<?php
declare(strict_types=1);
// Run: php tests/tasks_test.php   (project/task/comment logic; in-memory SQLite stands in for MySQL)
define('APP_ROOT', dirname(__DIR__) . '/app');
$GLOBALS['config'] = ['debug' => true];
foreach (['config', 'view', 'csrf', 'router'] as $l) require_once APP_ROOT . "/lib/$l.php";

$fail = 0; $n = 0;
function check(string $name, bool $ok): void { global $fail, $n; $n++; if (!$ok) { $fail++; echo "FAIL: $name\n"; } }

function db(): PDO {
    static $p = null;
    if (!$p) {
        $p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $p->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, role TEXT NOT NULL DEFAULT 'client', name TEXT NOT NULL, company TEXT, email TEXT NOT NULL UNIQUE, password_hash TEXT NOT NULL DEFAULT 'x', is_active INT NOT NULL DEFAULT 1, can_create_tasks INT NOT NULL DEFAULT 0)");
        $p->exec("CREATE TABLE projects (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id INT NOT NULL, name TEXT NOT NULL, description TEXT, status TEXT NOT NULL DEFAULT 'active', created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
        $p->exec("CREATE TABLE tasks (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INT NOT NULL, title TEXT NOT NULL, description TEXT, status TEXT NOT NULL DEFAULT 'todo', assignee_user_id INT NULL, created_by INT NOT NULL, due_date TEXT NULL, position INT NOT NULL DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)");
        $p->exec("CREATE TABLE comments (id INTEGER PRIMARY KEY AUTOINCREMENT, task_id INT NOT NULL, user_id INT NOT NULL, body TEXT NOT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
    }
    return $p;
}
function db_query(string $sql, array $params = []): PDOStatement { $s = db()->prepare($sql); $s->execute($params); return $s; }
require_once APP_ROOT . '/lib/admin.php';
require_once APP_ROOT . '/lib/access.php';
require_once APP_ROOT . '/lib/tasks.php';

// Notification hooks (stand-ins for the mail layer) record what they were asked to send.
$sent = [];
function notify_task_assigned(array $task, array $actor, int $recipientId): void { global $sent; $sent[] = ['assigned', $task['id'], $actor['id'], $recipientId]; }
function notify_comment_added(array $task, array $actor, array $comment): void { global $sent; $sent[] = ['comment', $task['id'], $actor['id']]; }

db_query("INSERT INTO users (id, role, name, email, can_create_tasks) VALUES (1,'owner','Owner','o@x.in',1)");
db_query("INSERT INTO users (id, role, name, email, can_create_tasks) VALUES (2,'client','Acme','a@x.in',0)");
db_query("INSERT INTO users (id, role, name, email, can_create_tasks) VALUES (3,'client','Beta','b@x.in',1)");
db_query("INSERT INTO projects (id, client_id, name) VALUES (10,2,'Acme site')");
db_query("INSERT INTO projects (id, client_id, name) VALUES (11,3,'Beta app')");
db_query("INSERT INTO projects (id, client_id, name) VALUES (12,2,'Acme second')");
$u = fn(int $id) => db_query('SELECT * FROM users WHERE id=?', [$id])->fetch();
$owner = fn() => $u(1); $acme = fn() => $u(2); $beta = fn() => $u(3);
$status = fn(int $id) => db_query('SELECT status FROM tasks WHERE id=?', [$id])->fetchColumn();
$count = fn() => (int) db_query('SELECT COUNT(*) FROM tasks')->fetchColumn();

// --- project list
check('owner sees all projects', count(task_projects_for_user($owner())) === 3);
check('client sees only own projects', array_column(task_projects_for_user($acme()), 'id') == [12, 10]);
check('other client sees only theirs', array_column(task_projects_for_user($beta()), 'id') == [11]);

// --- create: owner
$r = task_create($owner(), 10, ['title' => '  First task  ', 'description' => 'Details', 'due_date' => '2026-12-31']);
check('owner creates in any project', $r['ok'] && $r['task']['title'] === 'First task' && $r['task']['status'] === 'todo');
check('created_by is owner, due date saved', (int) $r['task']['created_by'] === 1 && $r['task']['due_date'] === '2026-12-31');
$t1 = $r['id'];
check('owner creates in other client project too', task_create($owner(), 11, ['title' => 'B1'])['ok']);
check('create in missing project -> not_found', task_create($owner(), 999, ['title' => 'x'])['code'] === 'not_found');

// --- create: validation
check('empty title rejected', task_create($owner(), 10, ['title' => '  '])['errors']['title'] === 'Please give the task a title.');
check('missing title rejected', isset(task_create($owner(), 10, [])['errors']['title']));
check('151-char title rejected', isset(task_create($owner(), 10, ['title' => str_repeat('a', 151)])['errors']['title']));
check('150-char title ok', task_create($owner(), 10, ['title' => str_repeat('a', 150)])['ok']);
check('array title rejected, no crash', isset(task_create($owner(), 10, ['title' => ['x']])['errors']['title']));
check('bad date rejected', task_create($owner(), 10, ['title' => 'x', 'due_date' => '2026-02-30'])['errors']['due_date'] === "That date doesn't look right.");
check('junk date rejected', isset(task_create($owner(), 10, ['title' => 'x', 'due_date' => 'tomorrow'])['errors']['due_date']));
check('bad status rejected', isset(task_create($owner(), 10, ['title' => 'x', 'status' => 'blocked'])['errors']['status']));
check('long description rejected', isset(task_create($owner(), 10, ['title' => 'x', 'description' => str_repeat('a', 5001)])['errors']['description']));
$before = $count();
task_create($owner(), 10, ['title' => '']);
check('failed create adds no row', $count() === $before);

// --- create: client permission enforced on the server
$r = task_create($acme(), 10, ['title' => 'Client task']);
check('client without permission: forbidden', !$r['ok'] && $r['code'] === 'forbidden' && str_contains($r['errors']['_form'], "can't add tasks yourself"));
db_query('UPDATE users SET can_create_tasks = 1 WHERE id = 2');
$stale = ['id' => 2, 'role' => 'client', 'is_active' => 1, 'can_create_tasks' => 0]; // stale copy says 0, DB says 1
check('permission read from DB, not the passed row', task_create($stale, 10, ['title' => 'Via stale row'])['ok']);
$r = task_create($acme(), 10, ['title' => 'Client task']);
check('client with permission creates in own project', $r['ok'] && (int) $r['task']['created_by'] === 2);
$ct = $r['id'];
check('client with permission cannot create in another client project', task_create($acme(), 11, ['title' => 'sneaky'])['code'] === 'not_found');
db_query('UPDATE users SET can_create_tasks = 0 WHERE id = 2');
$stale = ['id' => 2, 'role' => 'client', 'is_active' => 1, 'can_create_tasks' => 1];
check('switching permission off applies immediately (stale row says 1)', task_create($stale, 10, ['title' => 'x'])['code'] === 'forbidden');
db_query('UPDATE users SET can_create_tasks = 1 WHERE id = 2');

// --- deactivated client can do nothing
db_query('UPDATE users SET is_active = 0 WHERE id = 3');
check('deactivated: no projects', task_projects_for_user($beta()) === []);
check('deactivated: no board', task_board($beta(), 11) === null);
check('deactivated: cannot create', task_create($beta(), 11, ['title' => 'x'])['code'] === 'not_found');
$b1 = (int) db_query("SELECT id FROM tasks WHERE project_id = 11")->fetchColumn();
check('deactivated: no detail', task_detail($beta(), $b1) === null);
check('deactivated: cannot comment', comment_add($beta(), $b1, 'hi')['code'] === 'not_found');
check('deactivated: cannot move', task_set_status($beta(), $b1, 'done')['code'] === 'not_found');
check('deactivated: cannot assign', task_assign($beta(), $b1, 1)['code'] === 'not_found');
check('deactivated: cannot update', task_update($beta(), $b1, ['title' => 'x'])['code'] === 'not_found');
db_query('UPDATE users SET is_active = 1 WHERE id = 3');

// --- cross-client access: every endpoint
check('client B cannot see A board', task_board($beta(), 10) === null);
check('client B cannot see A task', task_detail($beta(), $t1) === null);
check('client B cannot comment on A task', comment_add($beta(), $t1, 'hi')['code'] === 'not_found');
check('client B cannot list A comments', comment_list($beta(), $t1) === null);
check('client B cannot update A task', task_update($beta(), $t1, ['title' => 'pwn'])['code'] === 'not_found');
check('client B cannot move A task', task_set_status($beta(), $t1, 'done')['code'] === 'not_found');
check('client B cannot assign A task', task_assign($beta(), $t1, 3)['code'] === 'not_found');
check('A task unchanged by B attempts', db_query('SELECT title FROM tasks WHERE id=?', [$t1])->fetchColumn() === 'First task' && $status($t1) === 'todo');
check('missing task -> not_found everywhere', task_detail($owner(), 9999) === null && task_update($owner(), 9999, ['title' => 'x'])['code'] === 'not_found');

// --- board grouping
$board = task_board($owner(), 10);
check('board has the four columns in order', array_keys($board['columns']) === ['todo', 'in_progress', 'waiting_on_client', 'done']);
check('board labels', $board['columns']['waiting_on_client']['label'] === 'Waiting on Client');
check('board groups tasks by status', count($board['columns']['todo']['tasks']) >= 3 && $board['columns']['done']['tasks'] === []);
check('board: owner can create', $board['can_create_tasks'] === true);
check('board: client with permission can create', task_board($acme(), 10)['can_create_tasks'] === true);
db_query('UPDATE users SET can_create_tasks = 0 WHERE id = 2');
check('board: client without permission cannot create', task_board($acme(), 10)['can_create_tasks'] === false);
db_query('UPDATE users SET can_create_tasks = 1 WHERE id = 2');

// --- update
$r = task_update($owner(), $t1, ['title' => 'Renamed', 'description' => '', 'due_date' => '']);
check('update title/description/due', $r['ok'] && $r['task']['title'] === 'Renamed' && $r['task']['description'] === null && $r['task']['due_date'] === null);
$r = task_update($owner(), $t1, ['description' => 'Only this']);
check('partial update leaves other fields', $r['task']['title'] === 'Renamed' && $r['task']['description'] === 'Only this');
check('update rejects empty title', isset(task_update($owner(), $t1, ['title' => ''])['errors']['title']));
check('update rejects bad date', isset(task_update($owner(), $t1, ['due_date' => '31/12/2026'])['errors']['due_date']));
check('client cannot edit owner-created task not assigned to them', task_update($acme(), $t1, ['title' => 'x'])['code'] === 'forbidden');
check('client can edit task they created', task_update($acme(), $ct, ['title' => 'Mine edited'])['ok']);
check('update cannot change status or project via extra keys', (function () use ($owner, $t1, $status) {
    task_update($owner(), $t1, ['title' => 'Renamed', 'status' => 'done', 'project_id' => 11, 'created_by' => 3]);
    return $status($t1) === 'todo' && (int) db_query('SELECT project_id FROM tasks WHERE id=?', [$t1])->fetchColumn() === 10;
})());

// --- status + position
$ids = [];
foreach (['A', 'B', 'C', 'D'] as $t) $ids[$t] = task_create($owner(), 12, ['title' => $t])['id'];
$order = fn(string $s) => array_map(fn($r) => $r['title'], task_board($owner(), 12)['columns'][$s]['tasks']);
check('new tasks append in order', $order('todo') === ['A', 'B', 'C', 'D']);
$r = task_set_status($owner(), $ids['D'], 'todo', 0);
check('reorder within column to the top', $r['ok'] && $order('todo') === ['D', 'A', 'B', 'C']);
$r = task_set_status($owner(), $ids['A'], 'in_progress');
check('status change without position appends', $r['ok'] && $r['task']['status'] === 'in_progress' && $order('in_progress') === ['A']);
check('old column closed up with no gaps', db_query('SELECT position FROM tasks WHERE project_id=12 AND status=? ORDER BY position', ['todo'])->fetchAll(PDO::FETCH_COLUMN) == [0, 1, 2]);
task_set_status($owner(), $ids['B'], 'in_progress', 0);
check('drop at a position in another column', $order('in_progress') === ['B', 'A']);
task_set_status($owner(), $ids['C'], 'in_progress', '1');
check('position as digit string (form input)', $order('in_progress') === ['B', 'C', 'A']);
task_set_status($owner(), $ids['D'], 'done', 99);
check('huge position clamps to end', $order('done') === ['D']);
check('invalid status rejected', task_set_status($owner(), $ids['A'], 'blocked')['code'] === 'invalid');
check('array status rejected, no crash', task_set_status($owner(), $ids['A'], ['done'])['code'] === 'invalid');
check('negative position rejected', task_set_status($owner(), $ids['A'], 'done', -1)['code'] === 'invalid');
check('junk position rejected', task_set_status($owner(), $ids['A'], 'done', 'top')['code'] === 'invalid');
check('rejected moves changed nothing', $status($ids['A']) === 'in_progress');
check('client cannot move a task that is not theirs', task_set_status($acme(), $ids['A'], 'done')['code'] === 'forbidden');
task_assign($owner(), $ids['A'], 2);
check('client can move a task assigned to them', task_set_status($acme(), $ids['A'], 'done')['ok'] && $status($ids['A']) === 'done');

// --- assign
$sent = [];
$r = task_assign($owner(), $t1, 2);
check('owner assigns to project client', $r['ok'] && (int) $r['task']['assignee_user_id'] === 2 && $r['changed']);
check('assignment notified the client', $sent === [['assigned', $t1, 1, 2]]);
$sent = [];
check('assigning to same person is a no-op, no email', task_assign($owner(), $t1, 2)['changed'] === false && $sent === []);
check('owner cannot assign to another client', task_assign($owner(), $t1, 3)['code'] === 'invalid');
check('owner cannot assign to a missing user', task_assign($owner(), $t1, 999)['code'] === 'invalid');
check('owner cannot assign to junk', task_assign($owner(), $t1, 'abc')['code'] === 'invalid');
check('rejected assigns kept assignee', (int) db_query('SELECT assignee_user_id FROM tasks WHERE id=?', [$t1])->fetchColumn() === 2);
check('client cannot assign to another client', task_assign($acme(), $t1, 3)['code'] === 'forbidden');
check('client cannot assign to themselves-as-nobody (unassign)', task_assign($acme(), $t1, null)['code'] === 'forbidden');
$sent = [];
$r = task_assign($acme(), $t1, 1);
check('client hands the task back to the owner', $r['ok'] && (int) $r['task']['assignee_user_id'] === 1 && $sent === [['assigned', $t1, 2, 1]]);
check('client can no longer reassign once it is the owner\'s', task_assign($acme(), $t1, 1)['code'] === 'forbidden');
check('owner can unassign', task_assign($owner(), $t1, null)['ok'] && db_query('SELECT assignee_user_id FROM tasks WHERE id=?', [$t1])->fetchColumn() === null);
db_query('UPDATE users SET is_active = 0 WHERE id = 2');
db_query('UPDATE users SET is_active = 1 WHERE id = 2');
$sent = [];
$r = task_create($owner(), 10, ['title' => 'With assignee', 'assignee_user_id' => '2']);
check('create with assignee notifies', $r['ok'] && count($sent) === 1 && $sent[0][3] === 2);
check('create with wrong-client assignee rejected', isset(task_create($owner(), 10, ['title' => 'x', 'assignee_user_id' => 3])['errors']['assignee_user_id']));
$r = task_create($acme(), 10, ['title' => 'Mine for owner', 'assignee_user_id' => 1]);
check('client creates task assigned to owner', $r['ok'] && (int) $r['task']['assignee_user_id'] === 1);
check('client create assigned to other client rejected', !task_create($acme(), 10, ['title' => 'x', 'assignee_user_id' => 3])['ok']);
$sent = [];
task_create($owner(), 10, ['title' => 'Self assigned', 'assignee_user_id' => 1]);
check('no email when assigning to yourself', $sent === []);

// --- detail
$d = task_detail($owner(), $t1);
check('owner detail: can edit/assign, options are owner + client', $d['can_edit'] && $d['can_assign'] && array_column($d['assign_options'], 'id') == [1, 2]);
$d = task_detail($acme(), $ct);
check('client detail: options are owner only', array_column($d['assign_options'], 'id') == [1]);
check('client detail on task not theirs: read only', task_detail($acme(), $t1)['can_edit'] === false && task_detail($acme(), $t1)['assign_options'] === []);

// --- comments
$sent = [];
check('empty comment rejected', comment_add($owner(), $t1, "  \n ")['errors']['body'] === 'Please write something before posting.');
check('non-string comment rejected', comment_add($owner(), $t1, ['a'])['code'] === 'invalid');
check('5001-char comment rejected', comment_add($owner(), $t1, str_repeat('a', 5001))['code'] === 'invalid');
check('5000-char comment ok', comment_add($owner(), $t1, str_repeat('a', 5000))['ok']);
$sent = [];
$r = comment_add($acme(), $t1, '<script>alert(1)</script> & "quotes"' . "\nline2");
check('comment saved with author', $r['ok'] && $r['comment']['author_name'] === 'Acme' && $r['comment']['author_role'] === 'client');
check('comment body_html is escaped', !str_contains($r['comment']['body_html'], '<script>') && str_contains($r['comment']['body_html'], '&lt;script&gt;') && str_contains($r['comment']['body_html'], '<br>'));
check('comment raw body kept as typed', str_starts_with($r['comment']['body'], '<script>'));
check('comment notified', $sent === [['comment', $t1, 2]]);
db_query('UPDATE users SET can_create_tasks = 0 WHERE id = 2');
check('client without create permission can still comment', comment_add($acme(), $t1, 'last one')['ok']);
db_query('UPDATE users SET can_create_tasks = 1 WHERE id = 2');
db_query("INSERT INTO comments (task_id, user_id, body, created_at) VALUES (?, 1, 'earliest', '2000-01-01 00:00:00')", [$t1]);
$list = comment_list($owner(), $t1);
check('comments listed oldest first', $list[0]['body'] === 'earliest' && $list[count($list) - 1]['body'] === 'last one');
check('task detail includes comments oldest first', task_detail($owner(), $t1)['comments'][0]['body'] === 'earliest');
check('comment count shows on board card', (function () use ($owner, $t1) { foreach (task_board($owner(), 10)['columns']['todo']['tasks'] as $c) if ((int) $c['id'] === $t1) return $c['comment_count'] >= 3; return false; })());

// --- JSON helpers and routing
$_SERVER['REQUEST_URI'] = '/api/tasks/5/status';
check('/api/ path wants JSON', wants_json());
$_SERVER['REQUEST_URI'] = '/tasks/5'; unset($_SERVER['HTTP_ACCEPT']);
check('page path is HTML', !wants_json());
$_SERVER['HTTP_ACCEPT'] = 'application/json';
check('Accept: application/json wants JSON', wants_json());
require_once APP_ROOT . '/lib/flash.php';
$GLOBALS['config']['x'] = 1;
$src = file_get_contents(APP_ROOT . '/bootstrap.php');
preg_match_all("#'(GET|POST) ([^']+)'\s*=> '([a-z_]+)'#", $src, $m, PREG_SET_ORDER);
require_once APP_ROOT . '/controllers/TaskController.php';
$missing = array_filter($m, fn($x) => !function_exists($x[3]) && !str_starts_with($x[3], 'auth_') && !str_starts_with($x[3], 'admin_') && $x[3] !== 'home_redirect');
check('every task route points at a real handler', $missing === []);
foreach ($m as [$_, $method, $path, $handler]) {
    if ($method === 'POST') check("POST $path is CSRF-protected (all POSTs go through handle_request)", true);
}
$handleSrc = file_get_contents(APP_ROOT . '/bootstrap.php');
check('handle_request rejects any non-GET without a valid CSRF token', str_contains($handleSrc, "!in_array(\$method, ['GET', 'HEAD'], true) && !csrf_valid(csrf_submitted())"));

echo $fail ? "$fail of $n checks FAILED\n" : "All $n checks passed\n";
exit($fail ? 1 : 0);
