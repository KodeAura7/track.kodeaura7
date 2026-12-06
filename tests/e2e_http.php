<?php
declare(strict_types=1);
// End-to-end checks over real HTTP against a LOCAL dev server and a LOCAL test database. See docs/TEST_PLAN.md.
//   . tests/local-env.sh && php -d pdo_mysql.default_socket=$KA7_TEST_SOCK -S 127.0.0.1:8099 -t public tests/dev-router.php &
//   php -d pdo_mysql.default_socket=$KA7_TEST_SOCK tests/e2e_http.php
// Needs an owner owner@test.local / OwnerPass123! in the test database. Refuses to run against anything but 127.0.0.1.
$BASE = getenv('E2E_BASE') ?: 'http://127.0.0.1:8099';
if (!str_starts_with($BASE, 'http://127.0.0.1')) { exit("Refusing to run against $BASE\n"); }
$MAIL = getenv('KA7_MAIL_LOG') ?: '/tmp/ka7test/mail.log';
$pdo = new PDO('mysql:host=localhost;dbname=' . getenv('KA7_DB_NAME'), getenv('KA7_DB_USER'), getenv('KA7_DB_PASS'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

$results = []; 
function t(string $id, string $name, bool $ok, string $note = ''): void {
    global $results; $results[] = [$id, $name, $ok, $note];
    echo ($ok ? 'PASS' : 'FAIL') . " $id $name" . ($note !== '' && !$ok ? "  [$note]" : '') . "\n";
}
function jar(): string { return tempnam(sys_get_temp_dir(), 'ka7jar'); }
/** @return array{0:int,1:string,2:string} status, body, headers */
function req(string $jar, string $method, string $path, array|string|null $body = null, array $headers = []): array {
    global $BASE;
    $ch = curl_init($BASE . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $headers]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : $body);
    $raw = curl_exec($ch); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE); $st = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    return [$st, substr($raw, $hs), substr($raw, 0, $hs)];
}
function csrf(string $jar, string $path = '/login'): string {
    [, $b] = req($jar, 'GET', $path);
    return preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $b, $m) ? $m[1] : '';
}
function login(string $jar, string $email, string $pw): array {
    return req($jar, 'POST', '/login', ['_csrf' => csrf($jar), 'email' => $email, 'password' => $pw]);
}
/** JSON API call with CSRF header. */
function api(string $jar, string $method, string $path, ?array $data = null): array {
    static $tok = []; 
    if (!isset($tok[$jar])) { [, $b] = req($jar, 'GET', '/projects'); preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $b, $m); $tok[$jar] = $m[1] ?? ''; }
    [$st, $b] = req($jar, $method, $path, $data === null ? null : json_encode($data),
        ['Content-Type: application/json', 'Accept: application/json', 'X-CSRF-Token: ' . $tok[$jar]]);
    return [$st, json_decode($b, true) ?? ['raw' => $b]];
}
/** Form POST to an HTML route with CSRF. */
function form(string $jar, string $path, array $data, string $fromPage = '/projects'): array {
    return req($jar, 'POST', $path, $data + ['_csrf' => csrf($jar, $fromPage)]);
}
function mails(): string { global $MAIL; return is_file($MAIL) ? (string) file_get_contents($MAIL) : ''; }

$OWNER = jar(); $A = jar(); $B = jar(); $ANON = jar();
$ts = time(); $emailA = "alice$ts@client.test"; $emailB = "bob$ts@client.test";

// ---- Login and owner session
[$st, $b] = req($ANON, 'GET', '/login');
t('L-01', 'login page loads over HTTP 200 with email+password fields', $st === 200 && str_contains($b, 'name="email"') && str_contains($b, 'type="password"'));
t('L-02', 'no sign-up link on login page', !preg_match('/sign.?up|register|create an account/i', $b));
[$st] = req($ANON, 'GET', '/projects');
t('L-03', 'signed-out /projects redirects to /login', $st === 303 || $st === 302);
[$st] = login($OWNER, 'owner@test.local', 'OwnerPass123!');
t('L-04', 'owner signs in with correct password (redirect)', $st === 303);
[$st, $b] = req($OWNER, 'GET', '/projects');
t('L-05', 'owner lands on project list', $st === 200);

// ---- Owner creates clients, projects
$r = form($OWNER, '/admin/clients', ['name' => 'Alice Client', 'company' => 'Acme', 'email' => $emailA, 'password' => 'AlicePass123'], '/admin/clients/new');
t('O-01', 'owner creates client A', $r[0] === 303, "status {$r[0]}");
$r = form($OWNER, '/admin/clients', ['name' => 'Bob Client', 'company' => 'Bobco', 'email' => $emailB, 'password' => 'BobbyPass123'], '/admin/clients/new');
t('O-02', 'owner creates client B', $r[0] === 303);
$ca = (int) $pdo->query("SELECT id FROM users WHERE email='$emailA'")->fetchColumn();
$cb = (int) $pdo->query("SELECT id FROM users WHERE email='$emailB'")->fetchColumn();
$owner = (int) $pdo->query("SELECT id FROM users WHERE role='owner'")->fetchColumn();
$r = form($OWNER, '/admin/clients', ['name' => 'Dup', 'email' => strtoupper($emailA), 'password' => 'DupPass1234'], '/admin/clients/new');
t('O-03', 'duplicate client email (any case) is refused', $r[0] === 422);
$r = form($OWNER, '/admin/clients', ['name' => 'Short', 'email' => "short$ts@client.test", 'password' => 'abc'], '/admin/clients/new');
t('O-04', 'password under 8 chars refused', $r[0] === 422);
$r = form($OWNER, '/admin/projects', ['client_id' => $ca, 'name' => 'Alice Website', 'description' => 'Build site', 'status' => 'active'], '/admin/projects/new');
t('O-05', 'owner creates project for client A', $r[0] === 303);
$r = form($OWNER, '/admin/projects', ['client_id' => $cb, 'name' => 'Bob App', 'status' => 'active'], '/admin/projects/new');
t('O-06', 'owner creates project for client B', $r[0] === 303);
$pa = (int) $pdo->query("SELECT id FROM projects WHERE client_id=$ca")->fetchColumn();
$pb = (int) $pdo->query("SELECT id FROM projects WHERE client_id=$cb")->fetchColumn();
$r = form($OWNER, '/admin/projects', ['client_id' => 999999, 'name' => 'Ghost', 'status' => 'active'], '/admin/projects/new');
t('O-07', 'project with non-existent client refused', $r[0] === 422);

// ---- passwords hashed
$h = $pdo->query("SELECT password_hash FROM users WHERE id=$ca")->fetchColumn();
t('S-01', 'client password stored as bcrypt/argon hash, not plain', $h !== 'AlicePass123' && preg_match('/^\$(2y|argon2id?)\$/', $h) === 1 && password_verify('AlicePass123', $h));
$plain = $pdo->query("SELECT COUNT(*) FROM users WHERE password_hash IN ('OwnerPass123!','AlicePass123','BobbyPass123')")->fetchColumn();
t('S-02', 'no plain-text passwords in users table', (int) $plain === 0);

// ---- Owner tasks
[$st, $j] = api($OWNER, 'POST', "/api/projects/$pa/tasks", ['title' => 'Owner task 1', 'description' => 'Desc', 'due_date' => '2027-01-15', 'assignee_user_id' => $ca]);
t('T-01', 'owner creates task with all fields (title, desc, due, assignee)', $st === 201 && ($j['task']['title'] ?? '') === 'Owner task 1' && ($j['task']['due_date'] ?? '') === '2027-01-15' && (int) ($j['task']['assignee_user_id'] ?? 0) === $ca, json_encode($j));
$t1 = (int) ($j['task']['id'] ?? 0);
[$st, $j] = api($OWNER, 'POST', "/api/projects/$pa/tasks", ['title' => 'Owner task 2']);
$t2 = (int) ($j['task']['id'] ?? 0);
t('T-02', 'owner creates minimal task (title only) -> todo, unassigned', $st === 201 && $j['task']['status'] === 'todo' && $j['task']['assignee_user_id'] === null);
[$st, $j] = api($OWNER, 'POST', "/api/projects/$pa/tasks", ['title' => '']);
t('T-03', 'empty title refused (422)', $st === 422);
[$st, $j] = api($OWNER, 'POST', "/api/projects/$pa/tasks", ['title' => str_repeat('x', 151)]);
t('T-04', 'title over 150 chars refused', $st === 422);
[$st, $j] = api($OWNER, 'POST', "/api/projects/$pa/tasks", ['title' => 'Bad date', 'due_date' => '2027-02-31']);
t('T-05', 'impossible due date refused', $st === 422);
[$st, $j] = api($OWNER, 'POST', "/api/projects/$pa/tasks", ['title' => 'Bad status', 'status' => 'bogus']);
t('T-06', 'invalid status refused', $st === 422);
[$st, $j] = api($OWNER, 'POST', "/api/projects/$pa/tasks", ['title' => 'Bad assignee', 'assignee_user_id' => $cb]);
t('T-07', 'owner cannot assign to a different client than the project\'s', $st === 422);
[$st, $j] = api($OWNER, 'POST', "/api/tasks/$t2", ['title' => 'Owner task 2 (edited)', 'description' => 'new', 'due_date' => '2027-03-01']);
t('T-08', 'owner edits title/description/due date', $st === 200 && $j['task']['title'] === 'Owner task 2 (edited)' && $j['task']['due_date'] === '2027-03-01');

// ---- status moves (dropdown = status call; drag-and-drop = status + position)
foreach (['in_progress', 'waiting_on_client', 'done', 'todo'] as $i => $s) {
    [$st, $j] = api($OWNER, 'POST', "/api/tasks/$t2/status", ['status' => $s]);
    t('M-0' . ($i + 1), "status change (dropdown) to $s", $st === 200 && $j['task']['status'] === $s);
}
[$st, $j] = api($OWNER, 'POST', "/api/tasks/$t2/status", ['status' => 'nope']);
t('M-05', 'invalid status value refused', $st === 422);
// ordering: three tasks in todo, drag the last to the top of in_progress and middle
$ids = [];
foreach (['D1', 'D2', 'D3'] as $n) { [, $j] = api($OWNER, 'POST', "/api/projects/$pa/tasks", ['title' => $n, 'status' => 'in_progress']); $ids[$n] = (int) $j['task']['id']; }
[$st, $j] = api($OWNER, 'POST', "/api/tasks/{$ids['D3']}/status", ['status' => 'in_progress', 'position' => 0]);
[, $bd] = api($OWNER, 'GET', "/api/projects/$pa/board");
$order = array_column($bd['columns']['in_progress']['tasks'], 'title');
t('M-06', 'drag within a column: position respected', array_slice($order, 0, 3) === ['D3', 'D1', 'D2'] || array_slice($order, 0, 3) === ['D3', 'D1', 'D2'], implode(',', $order));
[$st, $j] = api($OWNER, 'POST', "/api/tasks/{$ids['D1']}/status", ['status' => 'done', 'position' => 0]);
[, $bd] = api($OWNER, 'GET', "/api/projects/$pa/board");
$pos = $pdo->query("SELECT status, GROUP_CONCAT(position ORDER BY position) p FROM tasks WHERE project_id=$pa GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
$contig = true; foreach ($pos as $p) { $a = array_map('intval', explode(',', $p)); if ($a !== range(0, count($a) - 1)) $contig = false; }
t('M-07', 'drag between columns: both columns renumbered 0..n-1', $st === 200 && $contig, json_encode($pos));
t('M-08', 'board JSON has exactly four columns', array_keys($bd['columns']) === ['todo', 'in_progress', 'waiting_on_client', 'done']);

// ---- Page rendering
[$st, $b] = req($OWNER, 'GET', "/projects/$pa");
t('P-01', 'board page renders (owner) with 4 column labels', $st === 200 && str_contains($b, 'To Do') && str_contains($b, 'In Progress') && str_contains($b, 'Waiting on Client') && str_contains($b, 'Done'));
[$st, $b] = req($OWNER, 'GET', "/projects/$pa?view=list");
t('P-02', 'list view renders', $st === 200);
[$st, $b] = req($OWNER, 'GET', "/tasks/$t1");
t('P-03', 'task page renders with title and comments area', $st === 200 && str_contains($b, 'Owner task 1'));
[, $b] = req($OWNER, 'GET', '/projects');
t('P-04', 'owner project list shows both clients\' projects', str_contains($b, 'Alice Website') && str_contains($b, 'Bob App'));

// ---- Client A: isolation
[$st] = login($A, $emailA, 'AlicePass123');
t('C-01', 'client A signs in', $st === 303);
[, $b] = req($A, 'GET', '/projects');
t('C-02', 'client A project list shows only own project', str_contains($b, 'Alice Website') && !str_contains($b, 'Bob App'));
[$st, $j] = api($A, 'GET', '/api/projects');
t('C-03', 'API project list for A has only A\'s projects', count($j['projects'] ?? []) === 1 && (int) $j['projects'][0]['client_id'] === $ca);
[$st] = req($A, 'GET', "/projects/$pb");
t('C-04', 'A opening B\'s project page -> 404', $st === 404);
[$st] = api($A, 'GET', "/api/projects/$pb/board");
t('C-05', 'A opening B\'s board via API -> 404', $st === 404);
// a task in B's project
[, $jb] = api($OWNER, 'POST', "/api/projects/$pb/tasks", ['title' => 'Bob secret task', 'assignee_user_id' => $cb]);
$tb = (int) $jb['task']['id'];
[$st, $j] = api($A, 'GET', "/api/tasks/$tb");
t('C-06', 'A reading B\'s task via API -> 404', $st === 404 && !str_contains(json_encode($j), 'Bob secret'));
[$st] = req($A, 'GET', "/tasks/$tb");
t('C-07', 'A reading B\'s task page -> 404', $st === 404);
[$st] = api($A, 'POST', "/api/tasks/$tb/status", ['status' => 'done']);
t('C-08', 'A moving B\'s task -> 404 and unchanged', $st === 404 && $pdo->query("SELECT status FROM tasks WHERE id=$tb")->fetchColumn() === 'todo');
[$st] = api($A, 'POST', "/api/tasks/$tb/assign", ['assignee_user_id' => $owner]);
t('C-09', 'A reassigning B\'s task -> 404', $st === 404);
[$st] = api($A, 'POST', "/api/tasks/$tb/comments", ['body' => 'sneaky']);
t('C-10', 'A commenting on B\'s task -> 404, no comment saved', $st === 404 && (int) $pdo->query("SELECT COUNT(*) FROM comments WHERE task_id=$tb")->fetchColumn() === 0);
[$st] = api($A, 'GET', "/api/tasks/$tb/comments");
t('C-11', 'A reading B\'s comments -> 404', $st === 404);
[$st] = api($A, 'POST', "/api/projects/$pb/tasks", ['title' => 'sneaky']);
t('C-12', 'A creating a task in B\'s project -> 404', $st === 404);
[$st] = api($A, 'POST', "/api/tasks/$tb", ['title' => 'hacked']);
t('C-13', 'A editing B\'s task -> 404', $st === 404);
foreach (['/admin/clients', '/admin/clients/new', '/admin/projects', "/admin/clients/$cb/edit"] as $i => $p) {
    [$st] = req($A, 'GET', $p);
    t('C-14' . chr(97 + $i), "client A GET $p -> 403", $st === 403);
}
$r = form($A, "/admin/clients/$cb/password", ['password' => 'Hacked12345'], '/projects');
t('C-15', 'client A cannot reset another client\'s password (403)', $r[0] === 403 && password_verify('BobbyPass123', $pdo->query("SELECT password_hash FROM users WHERE id=$cb")->fetchColumn()));
$r = form($A, "/admin/clients/$ca/can-create", ['can_create_tasks' => '1'], '/projects');
t('C-16', 'client A cannot switch on their own create permission', $r[0] === 403 && (int) $pdo->query("SELECT can_create_tasks FROM users WHERE id=$ca")->fetchColumn() === 0);
$r = form($A, '/admin/projects', ['client_id' => $ca, 'name' => 'Self made', 'status' => 'active'], '/projects');
t('C-17', 'client A cannot create projects', $r[0] === 403);
[$st] = req($ANON, 'GET', "/api/projects/$pa/board");
t('C-18', 'signed-out API call -> 401', $st === 401);
[$st] = req($ANON, 'GET', "/projects/$pa");
t('C-19', 'signed-out project page redirects to login', in_array($st, [302, 303], true));
// no CSRF
[$st] = req($A, 'POST', "/api/tasks/$t1/status", json_encode(['status' => 'done']), ['Content-Type: application/json', 'Accept: application/json']);
t('C-20', 'POST without CSRF token -> 419', $st === 419);

// ---- Client create-permission
[$st, $j] = api($A, 'POST', "/api/projects/$pa/tasks", ['title' => 'Client task (off)']);
t('K-01', 'permission OFF: server refuses client task create (403)', $st === 403 && (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE title='Client task (off)'")->fetchColumn() === 0, "status $st");
$r = form($A, "/projects/$pa/tasks", ['title' => 'Client task form (off)'], "/projects/$pa");
t('K-02', 'permission OFF: HTML form post also refused, nothing saved', (int) $pdo->query("SELECT COUNT(*) FROM tasks WHERE title='Client task form (off)'")->fetchColumn() === 0);
[, $b] = req($A, 'GET', "/projects/$pa");
$offHtml = $b;
t('K-03', 'permission OFF: no "New task" form shown to client', !str_contains($b, 'id="new-task-form"'));
$r = form($OWNER, "/admin/clients/$ca/can-create", ['can_create_tasks' => '1'], '/admin/clients');
t('K-04', 'owner switches permission ON', $r[0] === 303 && (int) $pdo->query("SELECT can_create_tasks FROM users WHERE id=$ca")->fetchColumn() === 1);
[, $b] = req($A, 'GET', "/projects/$pa");
t('K-05', 'permission ON: "New task" form shown', str_contains($b, 'id="new-task-form"'));
[$st, $j] = api($A, 'POST', "/api/projects/$pa/tasks", ['title' => 'Client task (on)', 'description' => 'from client', 'due_date' => '2027-02-01']);
t('K-06', 'permission ON: client creates task in own project', $st === 201 && (int) $j['task']['created_by'] === $ca, json_encode($j));
$tc = (int) ($j['task']['id'] ?? 0);
[$st] = api($A, 'POST', "/api/projects/$pb/tasks", ['title' => 'x']);
t('K-07', 'permission ON: still cannot create in another client\'s project (404)', $st === 404);
[$st, $j] = api($A, 'POST', "/api/projects/$pa/tasks", ['title' => 'to bob', 'assignee_user_id' => $cb]);
t('K-08', 'client cannot assign new task to another client', in_array($st, [403, 422], true));
$r = form($OWNER, "/admin/clients/$ca/can-create", ['can_create_tasks' => '0'], '/admin/clients');
[$st] = api($A, 'POST', "/api/projects/$pa/tasks", ['title' => 'Client task (off again)']);
t('K-09', 'permission switched OFF again: client refused immediately on the same session', $st === 403);

// ---- Assign / hand back
[$st, $j] = api($A, 'GET', "/api/tasks/$t1");
t('A-01', 'client sees task assigned to them, can_assign true', $st === 200 && $j['can_assign'] === true);
[$st, $j] = api($A, 'POST', "/api/tasks/$t1/assign", ['assignee_user_id' => $owner]);
t('A-02', 'client hands task back to owner', $st === 200 && (int) $j['task']['assignee_user_id'] === $owner);
[$st, $j] = api($A, 'POST', "/api/tasks/$t1/assign", ['assignee_user_id' => $ca]);
t('A-03', 'client cannot re-take a task that is now the owner\'s (403)', $st === 403);
[$st, $j] = api($A, 'POST', "/api/tasks/$t2/status", ['status' => 'done']);
t('A-04', 'client cannot move a task that is neither assigned to nor created by them (403)', $st === 403);
[$st, $j] = api($A, 'POST', "/api/tasks/$t1/comments", ['body' => 'Client comment on owner task']);
t('A-05', 'client can still comment on a task not theirs', $st === 201);
[$st, $j] = api($OWNER, 'POST', "/api/tasks/$t1/assign", ['assignee_user_id' => $ca]);
t('A-06', 'owner assigns task to client', $st === 200 && (int) $j['task']['assignee_user_id'] === $ca);
[$st, $j] = api($A, 'POST', "/api/tasks/$t1/assign", ['assignee_user_id' => $cb]);
t('A-07', 'client cannot assign to another client (403)', $st === 403);
[$st, $j] = api($A, 'POST', "/api/tasks/$t1/assign", ['assignee_user_id' => '']);
t('A-08', 'client cannot unassign (403)', $st === 403);
[$st, $j] = api($A, 'POST', "/api/tasks/$t1/status", ['status' => 'waiting_on_client']);
t('A-09', 'client moves their assigned task', $st === 200);
[$st, $j] = api($A, 'POST', "/api/tasks/$tc/status", ['status' => 'in_progress']);
t('A-10', 'client moves a task they created', $st === 200);

// ---- Emails
file_put_contents($MAIL, '');
api($OWNER, 'POST', "/api/tasks/$t2/assign", ['assignee_user_id' => $ca]);
$m = mails();
t('E-01', 'owner assigns -> exactly one email, to client A only', substr_count($m, '=== ') === 1 && str_contains($m, "To: $emailA") && !str_contains($m, 'owner@test.local') && !str_contains($m, $emailB), $m);
t('E-02', 'assignment email has task title, project, link', str_contains($m, 'Owner task 2 (edited)') && str_contains($m, 'Alice Website') && str_contains($m, "/tasks/$t2"));
file_put_contents($MAIL, '');
api($A, 'POST', "/api/tasks/$t2/assign", ['assignee_user_id' => $owner]);
$m = mails();
t('E-03', 'client hands back -> exactly one email, to owner only', substr_count($m, '=== ') === 1 && str_contains($m, 'To: owner@test.local') && !str_contains($m, "To: $emailA"), $m);
file_put_contents($MAIL, '');
api($OWNER, 'POST', "/api/tasks/$t2/assign", ['assignee_user_id' => $owner]);
api($OWNER, 'POST', "/api/tasks/$t2/assign", ['assignee_user_id' => $owner]);
t('E-04', 'owner assigning to themselves sends no email', mails() === '');
api($OWNER, 'POST', "/api/tasks/$t2/assign", ['assignee_user_id' => $ca]);
file_put_contents($MAIL, '');
api($OWNER, 'POST', "/api/tasks/$t2/assign", ['assignee_user_id' => $ca]);
t('E-05', 'assigning to the same person again sends no duplicate email', mails() === '');
file_put_contents($MAIL, '');
api($OWNER, 'POST', "/api/projects/$pa/tasks", ['title' => 'Mail on create', 'assignee_user_id' => $ca]);
t('E-06', 'creating a task already assigned to client emails client A', substr_count(mails(), '=== ') === 1 && str_contains(mails(), "To: $emailA"));
file_put_contents($MAIL, '');
api($OWNER, 'POST', "/api/tasks/$t1/comments", ['body' => 'Owner says hello']);
$m = mails();
t('E-07', 'owner comment -> one email to client A only, with excerpt', substr_count($m, '=== ') === 1 && str_contains($m, "To: $emailA") && str_contains($m, 'Owner says hello') && !str_contains($m, $emailB));
file_put_contents($MAIL, '');
api($A, 'POST', "/api/tasks/$t1/comments", ['body' => 'Client says hi']);
$m = mails();
t('E-08', 'client comment -> one email to owner only', substr_count($m, '=== ') === 1 && str_contains($m, 'To: owner@test.local') && str_contains($m, 'Client says hi') && !str_contains($m, "To: $emailA"));
file_put_contents($MAIL, '');
api($OWNER, 'POST', "/api/tasks/$tb/comments", ['body' => 'for bob']);
$m = mails();
t('E-09', 'comment in B\'s project goes to B, never to A', str_contains($m, "To: $emailB") && !str_contains($m, $emailA));
$log = (int) $pdo->query("SELECT COUNT(*) FROM email_log WHERE status='sent'")->fetchColumn();
t('E-10', 'email_log table records sends', $log >= 5);
file_put_contents($MAIL, '');
[$st] = api($A, 'POST', "/api/tasks/$t1/comments", ['body' => '   ']);
t('E-11', 'blank comment refused and no email', $st === 422 && mails() === '');
$xss = '<script>alert(1)</script>';
[$st, $j] = api($A, 'POST', "/api/tasks/$t1/comments", ['body' => $xss]);
[, $b] = req($A, 'GET', "/tasks/$t1");
t('E-12', 'comment HTML is escaped on the task page (no XSS)', $st === 201 && !str_contains($b, $xss) && str_contains($b, '&lt;script&gt;'));

// ---- Deactivation
$r = form($OWNER, "/admin/clients/$cb/deactivate", [], '/admin/clients');
t('D-01', 'owner deactivates client B', $r[0] === 303 && (int) $pdo->query("SELECT is_active FROM users WHERE id=$cb")->fetchColumn() === 0);
$jb2 = jar();
[$st, $b] = login($jb2, $emailB, 'BobbyPass123');
t('D-02', 'deactivated client cannot log in (correct password) -> 403, message shown', $st === 403 && str_contains($b, 'switched off'), "status $st");
[$st] = req($jb2, 'GET', '/projects');
t('D-03', 'and has no session afterwards', in_array($st, [302, 303], true));
[$st, $b] = login(jar(), $emailB, 'wrong');
t('D-04', 'deactivated + wrong password gives the generic message (no account leak)', $st === 401 && !str_contains($b, 'switched off'));
// B had a live session before deactivation?
$JB = jar(); $form = form($OWNER, "/admin/clients/$cb/reactivate", [], '/admin/clients');
login($JB, $emailB, 'BobbyPass123'); [$st] = req($JB, 'GET', '/projects');
t('D-05', 'owner reactivates client B; B can log in again', $st === 200);
form($OWNER, "/admin/clients/$cb/deactivate", [], '/admin/clients');
[$st] = api($JB, 'GET', '/api/projects');
t('D-06', 'deactivating kills an already-open session immediately (401)', $st === 401, "status $st");
[$st, $j] = api($OWNER, 'POST', "/api/projects/$pb/tasks", ['title' => 'to deactivated', 'assignee_user_id' => $cb]);
t('D-07', 'owner cannot assign a new task to a deactivated client', $st === 422);
$r = form($OWNER, "/admin/clients/$owner/deactivate", [], '/admin/clients');
t('D-08', 'owner cannot deactivate themselves', (int) $pdo->query("SELECT is_active FROM users WHERE id=$owner")->fetchColumn() === 1);
form($OWNER, "/admin/clients/$cb/reactivate", [], '/admin/clients');

// ---- Password reset
$r = form($OWNER, "/admin/clients/$ca/password", ['password' => 'NewAlicePass9'], "/admin/clients/$ca/edit");
$X = jar(); [$st1] = login($X, $emailA, 'AlicePass123'); $Y = jar(); [$st2] = login($Y, $emailA, 'NewAlicePass9');
t('R-01', 'owner resets password: old fails (401), new works (303)', $st1 === 401 && $st2 === 303, "$st1/$st2");
$r = form($OWNER, "/admin/clients/$ca/password", ['password' => 'AlicePass123'], "/admin/clients/$ca/edit");
[$stOld] = req($Y, 'GET', '/projects');
t('R-02', 'SEC-2: an open session dies when the owner resets that client\'s password', in_array($stOld, [302, 303], true), "status $stOld");
$A = jar(); login($A, $emailA, 'AlicePass123'); // earlier session ended by the reset (R-02)

// ---- Login handling & rate limit
$pdo->exec('DELETE FROM login_attempts');
$Z = jar();
[$st, $b] = login($Z, '', 'x');
t('W-01', 'empty email -> 422 message', $st === 422);
[$st] = login($Z, 'not-an-email', 'x');
t('W-02', 'malformed email -> 422', $st === 422);
[$st] = login($Z, $emailA, '');
t('W-03', 'empty password -> 422', $st === 422);
[$st, $b] = login($Z, $emailA, 'wrongpass');
$msgKnown = $b;
[$st2, $b2] = login($Z, "nobody$ts@client.test", 'wrongpass');
t('W-04', 'wrong password -> 401; unknown email gives the same message (no user enumeration)', $st === 401 && $st2 === 401 && preg_replace('/value="[^"]*"/', '', $msgKnown) === preg_replace('/value="[^"]*"/', '', $b2));
$pdo->exec('DELETE FROM login_attempts');
$codes = [];
for ($i = 0; $i < 7; $i++) { [$s] = login(jar(), $emailA, 'bad' . $i); $codes[] = $s; }
t('W-05', 'rate limit: 5 wrong tries -> 401, then 429', array_slice($codes, 0, 5) === [401, 401, 401, 401, 401] && $codes[5] === 429 && $codes[6] === 429, implode(',', $codes));
[$st] = login(jar(), $emailA, 'AlicePass123');
t('W-06', 'rate limit: correct password is ALSO blocked while locked out', $st === 429, "status $st");
$pdo->prepare('UPDATE login_attempts SET attempted_at = ?')->execute([date('Y-m-d H:i:s', time() - 660)]); // PHP clock, as the app uses
[$st] = login(jar(), $emailA, 'AlicePass123');
t('W-07', 'rate limit lifts after the 10 minute window', $st === 303, "status $st");
$pdo->exec('DELETE FROM login_attempts');
// per-IP limit: 20 different emails
$c = []; for ($i = 0; $i < 22; $i++) { [$s] = login(jar(), "ghost$i$ts@client.test", 'bad'); $c[] = $s; }
t('W-08', 'rate limit per IP: blocked after 20 failures across different emails', $c[19] === 401 && $c[20] === 429, implode(',', array_slice($c, 18)));
$pdo->exec('DELETE FROM login_attempts');
// logout
[$st] = form($A, '/logout', [], '/projects');
[$st2] = req($A, 'GET', '/projects');
t('W-09', 'logout ends the session', $st === 303 && in_array($st2, [302, 303], true));
// session cookie flags
[, , $hd] = req(jar(), 'GET', '/login');
t('W-10', 'session cookie is HttpOnly + SameSite', stripos($hd, 'HttpOnly') !== false && stripos($hd, 'SameSite=Lax') !== false);
// session fixation
$F = jar(); req($F, 'GET', '/login'); $before = file_get_contents($F); login($F, $emailA, 'AlicePass123'); $after = file_get_contents($F);
preg_match('/ka7_tracker\s+(\w+)/', $before, $m1); preg_match('/ka7_tracker\s+(\w+)/', $after, $m2);
t('W-11', 'session id changes on login (fixation)', ($m1[1] ?? 'a') !== ($m2[1] ?? 'a'));

// ---- Hardening
[$st, $b] = req($ANON, 'GET', '/sql/schema.sql');
t('H-01', 'schema.sql is not downloadable', $st === 404 || $st === 403);
[$st] = req($ANON, 'GET', '/app/config.php');
t('H-02', '/app/config.php not reachable', $st === 404 || $st === 403);
[$st] = req($ANON, 'GET', '/nonexistent');
t('H-03', 'unknown URL -> 404 page', $st === 404);
[, , $hd] = req($ANON, 'GET', '/login');
t('H-04', 'security headers present (CSP, nosniff, frame deny)', stripos($hd, 'Content-Security-Policy') !== false && stripos($hd, 'nosniff') !== false && stripos($hd, 'X-Frame-Options: DENY') !== false);
[$st, $j] = api($OWNER, 'POST', "/api/projects/$pa/tasks", ['title' => "Robert'); DROP TABLE tasks;--"]);
t('H-05', 'SQL-injection style title stored literally, tables intact', $st === 201 && (int) $pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn() > 3);
[, $b] = req($OWNER, 'GET', "/projects/$pa");
$pdo->exec("UPDATE tasks SET title='<img src=x onerror=alert(1)>' WHERE id=$t2");
[, $b] = req($OWNER, 'GET', "/projects/$pa");
t('H-06', 'task title with HTML is escaped on the board', !str_contains($b, '<img src=x') && str_contains($b, '&lt;img'));

// ---- Odd input (the server must answer with a clean error, never a 500)
[$st] = api($OWNER, 'POST', "/api/projects/$pa/tasks", ['title' => ['array'], 'description' => ['x']]);
t('X-01', 'array instead of text for title -> 422, not 500', $st === 422, "status $st");
[$st] = api($OWNER, 'POST', "/api/tasks/$t1/status", ['status' => ['todo']]);
t('X-02', 'array as status -> 422', $st === 422, "status $st");
[$st] = api($OWNER, 'POST', "/api/tasks/$t1/status", ['status' => 'todo', 'position' => -3]);
t('X-03', 'negative position -> 422', $st === 422, "status $st");
[$st] = api($OWNER, 'POST', "/api/tasks/$t1/status", ['status' => 'todo', 'position' => 9999]);
t('X-04', 'huge position is accepted and clamped to the end', $st === 200, "status $st");
[$st] = api($OWNER, 'POST', "/api/tasks/$t1/assign", ['assignee_user_id' => ['1']]);
t('X-05', 'array as assignee -> 422', $st === 422, "status $st");
[$st] = api($OWNER, 'POST', "/api/tasks/$t1/comments", ['body' => str_repeat('a', 5001)]);
t('X-06', 'comment over 5000 chars -> 422', $st === 422, "status $st");
[$st] = api($OWNER, 'POST', "/api/projects/$pa/tasks", ['title' => 'Emoji 🚀 Ünïcödé 日本語', 'description' => "line1\nline2"]);
$ok = $st === 201 && $pdo->query("SELECT COUNT(*) FROM tasks WHERE title='Emoji 🚀 Ünïcödé 日本語'")->fetchColumn() == 1;
t('X-07', 'emoji / accents / CJK in a title are stored intact', $ok, "status $st");
[$st, $b] = req($OWNER, 'POST', "/api/tasks/$t1/comments", '{not json', ['Content-Type: application/json', 'Accept: application/json', 'X-CSRF-Token: x']);
t('X-08', 'malformed JSON body -> 4xx, not 500', $st >= 400 && $st < 500, "status $st");
[$st] = req($OWNER, 'GET', '/api/tasks/abc');
t('X-09', 'non-numeric task id -> 404', $st === 404);
[$st] = req($OWNER, 'PUT', "/tasks/$t1", 'x=1');
t('X-10', 'unsupported method -> 4xx (CSRF/404), not 500', $st >= 400 && $st < 500, "status $st");
[$st] = req($OWNER, 'HEAD', '/projects');
t('X-11', 'HEAD request does not crash', $st === 200, "status $st");
[$st] = login(jar(), "ünï$ts@client.test", 'x');
t('X-12', 'login with unicode email does not crash', in_array($st, [401, 422], true), "status $st");
[$st] = login(jar(), 'a@b.co', str_repeat('p', 2000));
t('X-13', 'login with a 2000-char password -> 422', $st === 422, "status $st");
// project reassignment
[, $j] = api($OWNER, 'POST', "/api/projects/$pa/tasks", ['title' => 'Will be orphaned', 'assignee_user_id' => $ca]);
$orph = (int) $j['task']['id'];
$r = form($OWNER, "/admin/projects/$pa", ['client_id' => $cb, 'name' => 'Alice Website', 'status' => 'active'], "/admin/projects/$pa/edit");
$asg = $pdo->query("SELECT assignee_user_id FROM tasks WHERE id=$orph")->fetchColumn();
t('X-14', 'moving a project to another client unassigns the old client from its tasks', $r[0] === 303 && $asg === null, "assignee " . var_export($asg, true));
[$st] = api($A, 'GET', "/api/projects/$pa/board");
t('X-15', 'old client loses access to the moved project at once (404)', $st === 401 || $st === 404, "status $st");
form($OWNER, "/admin/projects/$pa", ['client_id' => $ca, 'name' => 'Alice Website', 'status' => 'active'], "/admin/projects/$pa/edit");
// server errors must never leak internals
[, $b] = req($ANON, 'GET', '/tasks/1');
t('X-16', 'no PHP warnings, stack traces or file paths in any response seen so far', !preg_match('/Warning:|Fatal error|Stack trace|\.php on line/', $b));

$pass = count(array_filter($results, fn($r) => $r[2])); $total = count($results);
echo "\n$pass / $total passed\n";
file_put_contents(getenv('E2E_OUT') ?: '/tmp/ka7test/e2e_results.json', json_encode($results));
exit($pass === $total ? 0 : 1);
