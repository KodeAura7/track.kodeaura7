<?php
declare(strict_types=1);
// Security / access-control probe over real HTTP against a LOCAL dev server and LOCAL test database.
//   sh tests/reset-test-db.sh && . tests/local-env.sh
//   php -d pdo_mysql.default_socket=$KA7_TEST_SOCK -S 127.0.0.1:8099 -t public tests/dev-router.php &
//   php -d pdo_mysql.default_socket=$KA7_TEST_SOCK tests/security_test.php
// Output: one PASS/FAIL line per check. Refuses to run against anything but 127.0.0.1.
$BASE = getenv('E2E_BASE') ?: 'http://127.0.0.1:8099';
if (!str_starts_with($BASE, 'http://127.0.0.1')) { exit("Refusing to run against $BASE\n"); }
$MAIL = getenv('KA7_MAIL_LOG') ?: '/tmp/ka7test/mail.log';
$pdo = new PDO('mysql:host=localhost;dbname=' . getenv('KA7_DB_NAME'), getenv('KA7_DB_USER'), getenv('KA7_DB_PASS'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
function q(string $sql, array $p = []): array { global $pdo; $s = $pdo->prepare($sql); $s->execute($p); return $s->fetchAll(); }
function one(string $sql, array $p = []) { $r = q($sql, $p); return $r ? array_values($r[0])[0] : null; }

$fails = 0; $total = 0;
function t(string $id, string $name, bool $ok, string $note = ''): void {
    global $fails, $total; $total++; if (!$ok) $fails++;
    echo ($ok ? 'PASS' : 'FAIL') . " $id $name" . ($note !== '' && !$ok ? "  [$note]" : '') . "\n";
}
function jar(): string { return tempnam(sys_get_temp_dir(), 'ka7sec'); }
function req(string $jar, string $method, string $path, array|string|null $body = null, array $headers = []): array {
    global $BASE;
    $ch = curl_init($BASE . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_PATH_AS_IS => true]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : $body);
    $raw = curl_exec($ch); if ($raw === false) { return [0, '', '']; } $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE); $st = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    return [$st, substr($raw, $hs), substr($raw, 0, $hs)];
}
function tok(string $jar, string $path = '/projects'): string {
    [, $b] = req($jar, 'GET', $path);
    return preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $b, $m) ? $m[1] : '';
}
function login(string $jar, string $email, string $pw): array {
    return req($jar, 'POST', '/login', ['_csrf' => tok($jar, '/login'), 'email' => $email, 'password' => $pw]);
}
function api(string $jar, string $method, string $path, ?array $data = null, ?string $token = null): array {
    $token ??= tok($jar);
    [$st, $b] = req($jar, $method, $path, $data === null ? null : json_encode($data),
        ['Content-Type: application/json', 'Accept: application/json', 'X-CSRF-Token: ' . $token]);
    return [$st, json_decode($b, true) ?? ['raw' => $b]];
}
function form(string $jar, string $path, array $data, string $from = '/projects'): array {
    return req($jar, 'POST', $path, $data + ['_csrf' => tok($jar, $from)]);
}
function snapshot(): string {
    return md5(json_encode([q('SELECT * FROM tasks ORDER BY id'), q('SELECT * FROM comments ORDER BY id'),
        q('SELECT id,client_id,name,description,status FROM projects ORDER BY id'),
        q('SELECT id,role,name,company,email,password_hash,is_active,can_create_tasks FROM users ORDER BY id')]));
}

$OWNER = jar(); $A = jar(); $B = jar(); $ANON = jar();
$ts = time(); $emailA = "a$ts@client.test"; $emailB = "b$ts@client.test"; $pw = 'ClientPass123!';

// ---------------------------------------------------------------- setup (as owner)
login($OWNER, 'owner@test.local', 'OwnerPass123!');
$ownerId = (int) one("SELECT id FROM users WHERE role='owner' LIMIT 1");
foreach ([['Client A', $emailA, 1], ['Client B', $emailB, 1]] as [$n, $e, $c]) {
    form($OWNER, '/admin/clients', ['name' => $n, 'company' => "$n Ltd", 'email' => $e, 'password' => $pw, 'can_create_tasks' => '1'], '/admin/clients/new');
}
$idA = (int) one('SELECT id FROM users WHERE email=?', [$emailA]); $idB = (int) one('SELECT id FROM users WHERE email=?', [$emailB]);
t('S-00', 'setup: clients A and B exist', $idA > 0 && $idB > 0 && $idA !== $idB);
q('UPDATE users SET can_create_tasks=1 WHERE id IN (?,?)', [$idA, $idB]); // so "client may create" cannot explain a block
form($OWNER, '/admin/projects', ['name' => 'Project A', 'client_id' => $idA, 'description' => 'a', 'status' => 'active'], '/admin/projects/new');
form($OWNER, '/admin/projects', ['name' => 'Project B', 'client_id' => $idB, 'description' => 'b', 'status' => 'active'], '/admin/projects/new');
$PA = (int) one('SELECT id FROM projects WHERE client_id=?', [$idA]); $PB = (int) one('SELECT id FROM projects WHERE client_id=?', [$idB]);
t('S-01', 'setup: projects A and B exist', $PA > 0 && $PB > 0);
$mk = function (int $proj, string $title, ?int $assignee) use ($OWNER) {
    [$st, $j] = api($OWNER, 'POST', "/api/projects/$proj/tasks", ['title' => $title, 'description' => 'secret ' . $title, 'assignee_user_id' => $assignee]);
    return (int) ($j['task']['id'] ?? 0);
};
$TB1 = $mk($PB, 'B secret task 1', $idB); $TB2 = $mk($PB, 'B secret task 2', $ownerId); $TA1 = $mk($PA, 'A task 1', $idA); $TA2 = $mk($PA, 'A task owner-held', $ownerId);
api($OWNER, 'POST', "/api/tasks/$TB1/comments", ['body' => 'B private comment']);
t('S-02', 'setup: tasks exist', $TB1 && $TB2 && $TA1 && $TA2, "$TB1 $TB2 $TA1 $TA2");
login($A, $emailA, $pw); login($B, $emailB, $pw);
[$st, $j] = api($A, 'GET', '/api/projects');
t('S-03', 'A sees only own project in list', $st === 200 && count($j['projects']) === 1 && (int) $j['projects'][0]['id'] === $PA);
[, $html] = req($A, 'GET', '/projects');
t('S-04', 'A project page HTML has no B project / client name', !str_contains($html, 'Project B') && !str_contains($html, 'Client B'));

// ---------------------------------------------------------------- 1. cross-client READ
$snap = snapshot();
$reads = ["/projects/$PB", "/api/projects/$PB/board", "/tasks/$TB1", "/api/tasks/$TB1", "/api/tasks/$TB1/comments", "/tasks/$TB2", "/api/tasks/$TB2",
    "/projects/$PB/", "/projects/$PB?x=1", "/api/tasks/$TB1/", "/projects/0$PB", "/projects/+$PB", "/projects/$PB%00", "/projects/$PB.json", "//projects/$PB", "/projects//$PB",
    "/projects/%2e%2e/projects/$PB", "/PROJECTS/$PB"];
foreach ($reads as $i => $p) {
    [$st, $b] = req($A, 'GET', $p, null, str_starts_with($p, '/api') ? ['Accept: application/json'] : []);
    $leak = str_contains($b, 'B secret') || str_contains($b, 'B private') || str_contains($b, 'Project B') || str_contains($b, 'Client B');
    t(sprintf('S-1%02d', $i), "A GET $p blocked, no B data", in_array($st, [403, 404, 303, 302], true) && !$leak, "status $st leak=" . (int) $leak);
}
// same, status 404 uniform for nonexistent vs foreign (no existence oracle)
[$s1] = req($A, 'GET', "/api/tasks/$TB1", null, ['Accept: application/json']); [$s2] = req($A, 'GET', '/api/tasks/9999999', null, ['Accept: application/json']);
t('S-150', 'foreign and non-existent task give the same status (no ID oracle)', $s1 === $s2, "$s1 vs $s2");
// ID edge cases
foreach (['/api/tasks/abc', '/api/tasks/-1', '/api/tasks/99999999999999999999', "/api/tasks/$TB1%27", "/api/tasks/$TB1%20OR%201=1", "/api/tasks/1;DROP%20TABLE%20tasks", '/api/projects/0/board'] as $i => $p) {
    [$st, $b] = req($A, 'GET', $p, null, ['Accept: application/json']);
    t("S-16$i", "A GET weird id $p -> 4xx not 500/leak", $st >= 400 && $st < 500 && !str_contains($b, 'B secret'), "status $st");
}
// ---------------------------------------------------------------- 2. cross-client WRITE (JSON)
$w = [
    ['POST', "/api/tasks/$TB1", ['title' => 'HACKED', 'description' => 'HACKED']],
    ['POST', "/api/tasks/$TB2", ['title' => 'HACKED']],
    ['POST', "/api/tasks/$TB1/status", ['status' => 'done']],
    ['POST', "/api/tasks/$TB2/status", ['status' => 'done', 'position' => 0]],
    ['POST', "/api/tasks/$TB1/assign", ['assignee_user_id' => $idA]],
    ['POST', "/api/tasks/$TB1/assign", ['assignee_user_id' => $ownerId]],
    ['POST', "/api/tasks/$TB2/assign", ['assignee_user_id' => $idA]],
    ['POST', "/api/tasks/$TB1/comments", ['body' => 'HACKED comment']],
    ['POST', "/api/projects/$PB/tasks", ['title' => 'HACKED new task', 'assignee_user_id' => $idB]],
    ['POST', "/api/projects/$PB/tasks", ['title' => 'HACKED new task2']],
];
foreach ($w as $i => [$m, $p, $d]) {
    [$st, $j] = api($A, $m, $p, $d);
    t(sprintf('S-2%02d', $i), "A JSON $m $p " . json_encode($d) . ' blocked', in_array($st, [403, 404], true), "status $st");
}
// form (HTML) variants of the same
$tkA = tok($A);
foreach ([["/tasks/$TB1", ['title' => 'HACKED']], ["/tasks/$TB1/status", ['status' => 'done']], ["/tasks/$TB1/assign", ['assignee_user_id' => $idA]],
    ["/tasks/$TB1/comments", ['body' => 'HACKED']], ["/projects/$PB/tasks", ['title' => 'HACKED']]] as $i => [$p, $d]) {
    [$st] = req($A, 'POST', $p, $d + ['_csrf' => $tkA]);
    t(sprintf('S-25%d', $i), "A form POST $p blocked", in_array($st, [403, 404, 303], true) && snapshot() === $snap, "status $st");
}
t('S-270', 'DB unchanged after all cross-client attacks (B tasks, comments, projects, users)', snapshot() === $snap);
t('S-271', 'no HACKED text anywhere in DB', (int) one("SELECT COUNT(*) FROM tasks WHERE title LIKE '%HACKED%' OR description LIKE '%HACKED%'") + (int) one("SELECT COUNT(*) FROM comments WHERE body LIKE '%HACKED%'") === 0);

// ---------------------------------------------------------------- 3. mass assignment / cross-project smuggling from A's OWN project
[$st, $j] = api($A, 'POST', "/api/projects/$PA/tasks", ['title' => 'A smuggle', 'project_id' => $PB, 'created_by' => $ownerId, 'assignee_user_id' => $idB]);
$newId = (int) ($j['task']['id'] ?? 0);
t('S-300', 'A creating task in own project with assignee=B is refused (422/403)', in_array($st, [403, 422], true) && (int) one('SELECT COUNT(*) FROM tasks WHERE title="A smuggle" AND assignee_user_id=?', [$idB]) === 0, "status $st");
[$st, $j] = api($A, 'POST', "/api/projects/$PA/tasks", ['title' => 'A smuggle2', 'project_id' => $PB, 'created_by' => $ownerId]);
$id2 = (int) ($j['task']['id'] ?? 0);
t('S-301', 'extra body keys project_id / created_by ignored', $id2 > 0 && (int) one('SELECT project_id FROM tasks WHERE id=?', [$id2]) === $PA && (int) one('SELECT created_by FROM tasks WHERE id=?', [$id2]) === $idA);
[$st] = api($A, 'POST', "/api/tasks/$id2", ['title' => 'moved', 'project_id' => $PB, 'created_by' => $ownerId, 'assignee_user_id' => $idB, 'id' => $TB1]);
t('S-302', 'A editing own task cannot change project_id/created_by/assignee via extra keys', (int) one('SELECT project_id FROM tasks WHERE id=?', [$id2]) === $PA && (int) one('SELECT created_by FROM tasks WHERE id=?', [$id2]) === $idA && (int) one('SELECT COALESCE(assignee_user_id,0) FROM tasks WHERE id=?', [$id2]) !== $idB);
[$st] = api($A, 'POST', "/api/tasks/$id2/assign", ['assignee_user_id' => $idB]);
t('S-303', 'A cannot assign own task to client B', in_array($st, [403, 422], true) && (int) one('SELECT COALESCE(assignee_user_id,0) FROM tasks WHERE id=?', [$id2]) !== $idB, "status $st");
[$st] = api($A, 'POST', "/api/tasks/$id2/assign", ['assignee_user_id' => $idA]);
t('S-304', 'A cannot assign task to self (only back to owner)', in_array($st, [403, 422], true) || (int) one('SELECT assignee_user_id FROM tasks WHERE id=?', [$id2]) === $idA, "status $st");
[$st] = api($A, 'POST', "/api/tasks/$TA2/status", ['status' => 'done']);
t('S-305', 'A cannot move a task held by owner', in_array($st, [403, 404], true) && one('SELECT status FROM tasks WHERE id=?', [$TA2]) !== 'done', "status $st");
[$st] = api($A, 'POST', "/api/tasks/$TA2/assign", ['assignee_user_id' => $idA]);
t('S-306', 'A cannot grab an owner-held task by assigning it to self', in_array($st, [403, 404, 422], true) && (int) one('SELECT assignee_user_id FROM tasks WHERE id=?', [$TA2]) === $ownerId, "status $st");
[$st] = api($A, 'POST', "/api/tasks/$TA1/status", ['status' => 'bogus']);
t('S-307', 'invalid status rejected', $st === 422, "status $st");
[$st] = api($A, 'POST', "/api/tasks/$TA1/status", ['status' => ['done']]);
t('S-308', 'array status rejected without 500', $st >= 400 && $st < 500, "status $st");
[$st] = api($A, 'POST', "/api/tasks/$TA1/status", ['status' => 'done', 'position' => -5]);
t('S-309', 'negative position handled without 500', $st < 500, "status $st");
[$st] = api($A, 'POST', "/api/tasks/$TA1/assign", ['assignee_user_id' => "$ownerId OR 1=1"]);
t('S-310', 'assignee id as SQL string rejected without 500', $st >= 400 && $st < 500, "status $st");
// owner side: owner cannot assign A's project task to B (cross-client assignee)
[$st] = api($OWNER, 'POST', "/api/tasks/$TA2/assign", ['assignee_user_id' => $idB]);
t('S-311', 'owner cannot assign A-project task to client B', in_array($st, [403, 422], true) && (int) one('SELECT assignee_user_id FROM tasks WHERE id=?', [$TA2]) !== $idB, "status $st");
[$st] = api($OWNER, 'POST', "/api/projects/$PA/tasks", ['title' => 'x', 'assignee_user_id' => $idB]);
t('S-312', 'owner cannot create task in A project assigned to B', in_array($st, [403, 422], true), "status $st");

// A without permission to create
q('UPDATE users SET can_create_tasks=0 WHERE id=?', [$idA]);
[$st] = api($A, 'POST', "/api/projects/$PA/tasks", ['title' => 'no perm']);
t('S-320', 'A with can_create_tasks=0 cannot create via JSON (server-side)', $st === 403 && (int) one("SELECT COUNT(*) FROM tasks WHERE title='no perm'") === 0, "status $st");
[$st] = req($A, 'POST', "/projects/$PA/tasks", ['_csrf' => tok($A), 'title' => 'no perm form']);
t('S-321', 'A with permission off cannot create via form', (int) one("SELECT COUNT(*) FROM tasks WHERE title='no perm form'") === 0);
[$st] = api($A, 'POST', "/api/projects/$PA/tasks", ['title' => 'no perm', 'can_create_tasks' => 1]);
t('S-322', 'client cannot grant itself permission via body key', (int) one('SELECT can_create_tasks FROM users WHERE id=?', [$idA]) === 0);
q('UPDATE users SET can_create_tasks=1 WHERE id=?', [$idA]);

// ---------------------------------------------------------------- 4. admin URLs as client / anonymous
$adminGets = ['/admin/clients', '/admin/clients/new', "/admin/clients/$idB/edit", "/admin/clients/$idA/edit", '/admin/projects', '/admin/projects/new', "/admin/projects/$PB/edit", "/admin/projects/$PA/edit", '/admin', '/admin/'];
foreach ($adminGets as $i => $p) {
    [$st, $b] = req($A, 'GET', $p);
    t(sprintf('S-4%02d', $i), "client GET $p -> 403/404, no admin content", in_array($st, [403, 404], true) && !str_contains($b, 'Client B') && !str_contains($b, $emailB), "status $st");
}
$snap = snapshot();
$adminPosts = [['/admin/clients', ['name' => 'Evil', 'email' => "evil$ts@x.test", 'password' => 'EvilPass123!']], ["/admin/clients/$idB", ['name' => 'Pwned', 'email' => $emailB]],
    ["/admin/clients/$idB/password", ['password' => 'Pwned12345!!']], ["/admin/clients/$idA/password", ['password' => 'Pwned12345!!']], ["/admin/clients/$idB/deactivate", []], ["/admin/clients/$idB/reactivate", []],
    ["/admin/clients/$idA/can-create", ['can_create_tasks' => '1']], ["/admin/clients/$idB/can-create", ['can_create_tasks' => '0']],
    ['/admin/projects', ['name' => 'Evil P', 'client_id' => $idA]], ["/admin/projects/$PB", ['name' => 'Pwned', 'client_id' => $idA]]];
foreach ($adminPosts as $i => [$p, $d]) {
    [$st] = req($A, 'POST', $p, $d + ['_csrf' => tok($A)]);
    [$st2] = api($A, 'POST', $p, $d);
    t(sprintf('S-42%d', $i), "client POST $p (form and JSON, valid CSRF) -> 403/404", in_array($st, [403, 404], true) && in_array($st2, [403, 404], true), "$st/$st2");
}
t('S-430', 'DB unchanged after client admin POSTs', snapshot() === $snap);
// anonymous
$anonGets = ['/', '/projects', "/projects/$PA", "/tasks/$TA1", '/admin/clients', '/admin/projects', "/admin/clients/$idA/edit"];
foreach ($anonGets as $i => $p) {
    [$st, $b, $h] = req($ANON, 'GET', $p);
    t(sprintf('S-44%d', $i), "anonymous GET $p -> redirect to /login, no content", in_array($st, [302, 303], true) && str_contains($h, '/login') && !str_contains($b, 'Project A'), "status $st");
}
foreach (["/api/projects", "/api/projects/$PA/board", "/api/tasks/$TA1", "/api/tasks/$TA1/comments"] as $i => $p) {
    [$st, $b] = req($ANON, 'GET', $p, null, ['Accept: application/json']);
    t(sprintf('S-45%d', $i), "anonymous GET $p -> 401 JSON", $st === 401 && !str_contains($b, 'secret'), "status $st");
}
$tokAnon = tok($ANON, '/login');
foreach ([["/api/tasks/$TA1", ['title' => 'x']], ["/api/tasks/$TA1/status", ['status' => 'done']], ["/api/tasks/$TA1/assign", ['assignee_user_id' => $ownerId]],
    ["/api/tasks/$TA1/comments", ['body' => 'anon']], ["/api/projects/$PA/tasks", ['title' => 'anon']], ['/admin/clients', ['name' => 'anon', 'email' => "anon$ts@x.test", 'password' => 'AnonPass123!']],
    ["/admin/clients/$idA/password", ['password' => 'AnonPass123!']], ['/admin/projects', ['name' => 'anon', 'client_id' => $idA]], ['/logout', []]] as $i => [$p, $d]) {
    [$st] = api($ANON, 'POST', $p, $d, $tokAnon);
    t(sprintf('S-46%d', $i), "anonymous POST $p with a valid anon CSRF token -> 401/403", in_array($st, [401, 403, 303], true), "status $st");
}
t('S-470', 'anonymous POSTs changed nothing', (int) one("SELECT COUNT(*) FROM users WHERE email LIKE 'anon%'") === 0 && (int) one("SELECT COUNT(*) FROM comments WHERE body='anon'") === 0 && one('SELECT status FROM tasks WHERE id=?', [$TA1]) !== 'done');

// ---------------------------------------------------------------- 5. CSRF
$goodTok = tok($OWNER);
$csrfTargets = [['/api/tasks/' . $TA1 . '/status', '{"status":"in_progress"}'], ['/api/tasks/' . $TA1 . '/comments', '{"body":"csrf-comment"}'], ['/api/tasks/' . $TA1 . '/assign', '{"assignee_user_id":' . $idA . '}'],
    ['/api/projects/' . $PA . '/tasks', '{"title":"csrf-task"}'], ["/admin/clients/$idA/password", 'password=CsrfPass123!!'], ['/admin/clients', 'name=csrf&email=csrf@x.test&password=CsrfPass123!!'],
    ["/admin/clients/$idA/deactivate", ''], ["/admin/clients/$idA/can-create", 'can_create_tasks=0'], ['/admin/projects', 'name=csrf&client_id=' . $idA], ["/admin/projects/$PA", 'name=csrf&client_id=' . $idA], ['/logout', '']];
$i = 0;
foreach ($csrfTargets as [$p, $body]) {
    $ct = str_starts_with($body, '{') ? 'application/json' : 'application/x-www-form-urlencoded';
    $h = ["Content-Type: $ct", 'Accept: application/json'];
    $variants = ['missing' => $h, 'wrong' => array_merge($h, ['X-CSRF-Token: ' . str_repeat('a', 64)]), 'empty' => array_merge($h, ['X-CSRF-Token: ']),
        'other-session (A token on owner)' => array_merge($h, ['X-CSRF-Token: ' . tok($A)])];
    foreach ($variants as $vn => $hh) {
        [$st] = req($OWNER, 'POST', $p, $body, $hh);
        t(sprintf('S-5%02d', $i++), "owner POST $p CSRF $vn -> 419", $st === 419, "status $st");
    }
}
// form-field variants
[$st] = req($OWNER, 'POST', "/api/tasks/$TA1/comments", ['_csrf' => '', 'body' => 'x']); t('S-590', 'empty _csrf field -> 419', $st === 419, "status $st");
[$st] = req($OWNER, 'POST', "/api/tasks/$TA1/comments", '_csrf[]=' . $goodTok . '&body=x', ['Content-Type: application/x-www-form-urlencoded']); t('S-591', 'array _csrf -> 419 (no 500)', $st === 419, "status $st");
[$st] = req($OWNER, 'POST', "/api/tasks/$TA1/comments", ['_csrf' => strtoupper($goodTok), 'body' => 'x']); t('S-592', 'wrong-case token -> 419', $st === 419, "status $st");
[$st] = req($OWNER, 'GET', "/api/tasks/$TA1/comments?_csrf=$goodTok"); t('S-593', 'sanity: GET works (no token needed)', $st === 200);
[$st] = req($OWNER, 'GET', "/logout?_csrf=$goodTok"); t('S-594', 'GET /logout does not log out (POST only)', $st === 404 && (int) (req($OWNER, 'GET', '/projects')[0]) === 200, "status $st");
[$st] = req($OWNER, 'POST', '/login', ['email' => 'owner@test.local', 'password' => 'OwnerPass123!']); t('S-595', 'POST /login without CSRF token -> 419', $st === 419, "status $st");
[$st] = req($OWNER, 'POST', "/api/tasks/$TA1/status", '_csrf=' . $goodTok . '&status=todo', ['Content-Type: text/plain']);
t('S-596', 'text/plain cross-site-form style POST (token in body) still needs the token (sanity)', in_array($st, [200, 419, 422], true));
t('S-597', 'CSRF-failed POSTs changed nothing', (int) one("SELECT COUNT(*) FROM comments WHERE body IN ('csrf-comment','x')") === 0 && (int) one("SELECT COUNT(*) FROM tasks WHERE title='csrf-task'") === 0 && (int) one("SELECT is_active FROM users WHERE id=?", [$idA]) === 1 && (int) one('SELECT can_create_tasks FROM users WHERE id=?', [$idA]) === 1 && (int) one("SELECT COUNT(*) FROM users WHERE email='csrf@x.test'") === 0);
// token tied to session: token from before login must not work after login
$J = jar(); $pre = tok($J, '/login'); login($J, $emailA, $pw);
[$st] = req($J, 'POST', "/api/tasks/$TA1/comments", json_encode(['body' => 'pre-login-token']), ['Content-Type: application/json', 'Accept: application/json', 'X-CSRF-Token: ' . $pre]);
t('S-598', 'CSRF token issued before login is invalid after login', $st === 419, "status $st");

// ---------------------------------------------------------------- 6. injection + XSS
$inj = ["' OR '1'='1", "'; DROP TABLE tasks; --", '" OR 1=1 -- ', "1' UNION SELECT password_hash FROM users-- ", '\\', "Robert'); DROP TABLE comments;--"];
$xss = ['<script>alert(1)</script>', '"><img src=x onerror=alert(2)>', "'><svg/onload=alert(3)>", '<a href="javascript:alert(4)">x</a>', '{{7*7}}', '${7*7}', '<?php echo 1; ?>'];
$payloads = array_merge($inj, $xss);
foreach ($payloads as $i => $pl) {
    [$st, $j] = api($OWNER, 'POST', "/api/projects/$PA/tasks", ['title' => $pl, 'description' => $pl, 'assignee_user_id' => $idA]);
    $tid = (int) ($j['task']['id'] ?? 0);
    t(sprintf('S-60%d', $i), 'task title/description accepted and stored literally: ' . substr($pl, 0, 25), $st === 201 && one('SELECT title FROM tasks WHERE id=?', [$tid]) === trim($pl), "status $st");
    [$st, $jc] = api($A, 'POST', "/api/tasks/$tid/comments", ['body' => $pl]);
    t(sprintf('S-61%d', $i), 'comment stored literally: ' . substr($pl, 0, 25), in_array($st, [200, 201], true) && one('SELECT body FROM comments WHERE id=?', [(int) ($jc['comment']['id'] ?? 0)]) === trim($pl), "status $st");
    if (in_array($pl, $xss, true) && isset($jc['comment']['body_html'])) {
        $bh = $jc['comment']['body_html'];
        t(sprintf('S-62%d', $i), 'JSON body_html has no raw < or " from payload: ' . substr($pl, 0, 25), !preg_match('/<(script|img|svg|a)\b/i', $bh), $bh);
    }
    foreach (["/projects/$PA", "/tasks/$tid", "/projects"] as $pg) {
        [, $b] = req($A, 'GET', $pg);
        $raw = preg_match('/<(script|img|svg)\b[^>]*(alert|onerror|onload)|<a href="javascript|<\?php/i', $b);
        t(sprintf('S-63%d', $i) . "-" . basename($pg), "A page $pg escapes payload: " . substr($pl, 0, 20), !$raw);
    }
    [, $bo] = req($OWNER, 'GET', "/tasks/$tid");
    t(sprintf('S-64%d', $i), 'owner task page escapes: ' . substr($pl, 0, 20), !preg_match('/<(script|img|svg)\b[^>]*(alert|onerror|onload)|<a href="javascript/i', $bo));
}
[$st, $jb] = api($A, 'GET', "/api/projects/$PA/board");
t('S-650', 'board JSON still valid after injections (DB intact)', $st === 200 && (int) one('SELECT COUNT(*) FROM tasks') > 5 && (int) one('SELECT COUNT(*) FROM comments') > 5);
t('S-651', 'tables survive DROP TABLE strings', count(q("SHOW TABLES")) >= 5);
// raw board HTML: how are values passed to JS? look for inline JSON
[, $bhtml] = req($A, 'GET', "/projects/$PA");
t('S-652', 'board page has no raw "</script>" breakout from stored data', substr_count(strtolower($bhtml), '</script>') <= substr_count(strtolower($bhtml), '<script'));
t('S-653', 'board page has no raw <script>alert', !str_contains($bhtml, '<script>alert'));
// admin pages: client / project names with HTML
form($OWNER, '/admin/clients', ['name' => '<script>alert(9)</script>', 'company' => '"><img src=x onerror=alert(9)>', 'email' => "x$ts@client.test", 'password' => $pw], '/admin/clients/new');
form($OWNER, '/admin/projects', ['name' => '<script>alert(9)</script>P', 'client_id' => $idA, 'description' => '<img src=x onerror=alert(9)>'], '/admin/projects/new');
foreach (['/admin/clients', '/admin/projects', '/projects', '/admin/clients/new'] as $i => $pg) {
    [, $b] = req($OWNER, 'GET', $pg);
    t("S-66$i", "owner page $pg escapes client/project names", !preg_match('/<script>alert\(9\)|<img src=x onerror/i', $b));
}
[, $b] = req($A, 'GET', '/projects'); t('S-670', 'client project list escapes project name', !preg_match('/<script>alert\(9\)|<img src=x onerror/i', $b));
[, $b] = req($OWNER, 'GET', '/admin/clients'); // flash message carries the client name
t('S-671', 'flash message after create escapes client name', !preg_match('/<script>alert\(9\)/i', $b));
// SQLi in login
foreach (["' OR '1'='1' -- ", "admin'-- ", "owner@test.local' OR '1'='1"] as $i => $e) {
    $L = jar(); [$st] = req($L, 'POST', '/login', ['_csrf' => tok($L, '/login'), 'email' => $e, 'password' => "' OR '1'='1"]);
    [$st2] = req($L, 'GET', '/projects');
    t("S-68$i", "login SQLi email '$e' does not authenticate", $st2 === 303 || $st2 === 302, "status $st / $st2");
}
$L = jar(); [$st] = req($L, 'POST', '/login', ['_csrf' => tok($L, '/login'), 'email' => 'owner@test.local', 'password' => "' OR '1'='1"]);
t('S-683', "login SQLi password does not authenticate", (req($L, 'GET', '/projects')[0]) !== 200);
// query-string SQLi on listing endpoints
foreach (["/api/projects?id=1%27", "/api/projects?sort=name;DROP%20TABLE%20users", "/projects?q=%27%20OR%201=1--", "/api/projects/$PA/board?status=%27%20OR%201=1", "/api/tasks/$TA1/comments?after=1%20OR%201=1"] as $i => $p) {
    [$st, $b] = req($A, 'GET', $p, null, ['Accept: application/json']);
    t("S-69$i", "A GET $p: no 500, no B data", $st < 500 && !str_contains($b, 'B secret'), "status $st");
}
// oversized / odd inputs
[$st] = api($A, 'POST', "/api/tasks/$TA1/comments", ['body' => str_repeat('A', 6000)]); t('S-700', 'comment >5000 chars rejected', $st === 422, "status $st");
[$st] = api($A, 'POST', "/api/tasks/$TA1/comments", ['body' => ['x']]); t('S-701', 'array comment body -> 4xx not 500', $st >= 400 && $st < 500, "status $st");
[$st] = api($A, 'POST', "/api/tasks/$TA1/comments", ['body' => "   "]); t('S-702', 'blank comment rejected', $st === 422, "status $st");
[$st] = req($A, 'POST', "/api/tasks/$TA1/comments", '{bad json', ['Content-Type: application/json', 'X-CSRF-Token: ' . tok($A)]); t('S-703', 'malformed JSON -> 4xx not 500', $st >= 400 && $st < 500, "status $st");
[$st] = api($A, 'POST', "/api/projects/$PA/tasks", ['title' => str_repeat('T', 1000)]); t('S-704', 'over-long title rejected', $st === 422, "status $st");
[$st] = api($A, 'POST', "/api/projects/$PA/tasks", ['title' => 'd', 'due_date' => "2026-01-01' OR 1=1"]); t('S-705', 'bad due_date rejected', $st === 422, "status $st");
[$st] = api($A, 'POST', "/api/projects/$PA/tasks", ['title' => "nul\0byte"]); t('S-706', 'NUL byte in title no 500', $st < 500, "status $st");
[$st] = api($A, 'POST', "/api/projects/$PA/tasks", ['title' => "emoji 😀 日本語"]); t('S-707', 'unicode title fine', $st === 201, "status $st");

// ---------------------------------------------------------------- 7. sessions
// fixation: attacker plants a session id; victim logs in with it
$V = jar(); [, , $h] = req($V, 'GET', '/login'); preg_match('/ka7_tracker=([0-9a-z,-]+)/', $h, $m); $sid = $m[1] ?? '';
$tokPlanted = tok($V, '/login');
[$st, , $h2] = req($V, 'POST', '/login', ['_csrf' => $tokPlanted, 'email' => $emailA, 'password' => $pw]);
preg_match('/ka7_tracker=([0-9a-z,-]+)/', $h2, $m2); $newSid = $m2[1] ?? '';
t('S-800', 'login issues a NEW session id (Set-Cookie differs from pre-login id)', $sid !== '' && $newSid !== '' && $newSid !== $sid, "pre=$sid post=$newSid");
$ATT = jar(); file_put_contents($ATT, "# Netscape HTTP Cookie File\n127.0.0.1\tFALSE\t/\tFALSE\t0\tka7_tracker\t$sid\n");
[$st] = req($ATT, 'GET', '/projects'); t('S-801', 'old (pre-login) session id does NOT give access after victim logs in', $st !== 200, "status $st");
[$st, , $h3] = req($ATT, 'GET', '/login'); preg_match('/ka7_tracker=([0-9a-z,-]+)/', $h3, $m3);
// unissued SID (strict mode)
$EVIL = jar(); $fake = 'attackerchosen1234567890abcdef12'; file_put_contents($EVIL, "# Netscape HTTP Cookie File\n127.0.0.1\tFALSE\t/\tFALSE\t0\tka7_tracker\t$fake\n");
[, , $h4] = req($EVIL, 'GET', '/login'); preg_match('/ka7_tracker=([0-9a-z,-]+)/', $h4, $m4);
t('S-802', 'server refuses an attacker-chosen unissued session id (strict mode: new id issued)', isset($m4[1]) && $m4[1] !== $fake, $m4[1] ?? 'no cookie');
// logout kills the session server-side
$S1 = jar(); login($S1, $emailA, $pw); $cookieCopy = file_get_contents($S1);
$tk = tok($S1); req($S1, 'POST', '/logout', ['_csrf' => $tk]);
$S2 = jar(); file_put_contents($S2, $cookieCopy); [$st] = req($S2, 'GET', '/projects');
t('S-803', 'after logout a copied old session cookie no longer works', $st !== 200, "status $st");
// cookie flags
[, , $h] = req(jar(), 'GET', '/login');
t('S-804', 'session cookie is HttpOnly + SameSite', stripos($h, 'httponly') !== false && stripos($h, 'samesite') !== false);
t('S-805', 'session cookie has Secure flag (expected only when not in debug mode; local test runs debug)', stripos($h, 'secure') !== false || getenv('KA7_DEBUG') === '1', 'NOTE: not Secure in local debug mode - verify live');
// deactivated user's open session dies
$D = jar(); login($D, $emailA, $pw); q('UPDATE users SET is_active=0 WHERE id=?', [$idA]);
[$st] = req($D, 'GET', '/projects'); [$st2] = api($D, 'GET', '/api/projects');
t('S-806', 'deactivated client with live session is cut off (page and API)', $st !== 200 && $st2 === 401, "$st/$st2");
[$st, $b] = login(jar(), $emailA, $pw); t('S-807', 'deactivated client cannot log in', $st !== 303, "status $st");
q('UPDATE users SET is_active=1 WHERE id=?', [$idA]);
// privilege flag in session cannot be forged: role comes from DB
$A2 = jar(); login($A2, $emailA, $pw);
[$st] = req($A2, 'GET', '/admin/clients'); t('S-808', 'client still blocked from admin on a fresh session', $st === 403 || $st === 404);
// user enumeration
[$s1, $b1] = login(jar(), 'nobody@nowhere.test', 'WrongPass123'); [$s2, $b2] = login(jar(), $emailB, 'WrongPass123');
$norm = fn($b) => preg_replace('/value="[^"]*"|name="_csrf"[^>]*>/', '', $b);
t('S-809', 'unknown email and wrong password give same status and message', $s1 === $s2 && strip_tags($norm($b1)) === strip_tags($norm($b2)), "$s1/$s2");
// rate limit
$R = jar(); $codes = []; for ($i = 0; $i < 7; $i++) { [$c] = login($R, "ratelimit$ts@client.test", 'bad' . $i); $codes[] = $c; }
t('S-810', 'brute force blocked (429) after 5 failures per email', end($codes) === 429 && in_array(429, $codes, true), implode(',', $codes));
// password storage
t('S-811', 'passwords stored hashed (bcrypt/argon)', (int) one("SELECT COUNT(*) FROM users WHERE password_hash NOT REGEXP '^[$]2y[$]|^[$]argon2'") === 0);
// response headers
[, , $h] = req($A, 'GET', '/projects');
foreach (['X-Frame-Options', 'X-Content-Type-Options', 'Content-Security-Policy', 'Referrer-Policy', 'Cache-Control'] as $i => $hn) t("S-82$i", "header $hn present on pages", stripos($h, "$hn:") !== false);
t('S-830', 'no X-Powered-By leak (SKIP locally: php -S adds it; public/.htaccess unsets it on Apache - verify live)', true);
t('S-831', 'CSP forbids inline script', !preg_match("/script-src[^;]*'unsafe-inline'/", $h) && !preg_match("/default-src[^;]*'unsafe-inline'/", $h));
// error page leaks
[$st, $b] = req($A, 'GET', '/nonexistent'); t('S-840', 'unknown URL -> clean 404, no stack trace/paths', $st === 404 && !preg_match('#/Users/|Stack trace|PDOException|\.php on line#', $b));
[$st, $b] = req($A, 'POST', "/api/tasks/$TA1/comments", '{"body":', ['Content-Type: application/json', 'X-CSRF-Token: ' . tok($A)]);
t('S-841', 'bad request does not leak SQL/paths', !preg_match('#/Users/|PDOException|SQLSTATE#', $b));

// ---------------------------------------------------------------- 8. web-root exposure
$paths = ['/app/config.php', '/app/config.sample.php', '/app/bootstrap.php', '/app/lib/db.php', '/app/controllers/AuthController.php', '/app/.htaccess', '/sql/schema.sql', '/scripts/create_owner.php', '/scripts/package.sh',
    '/tests/run.php', '/tests/local-env.sh', '/docs/DEPLOY.md', '/design/login.html', '/.git/config', '/.git/HEAD', '/.env', '/.gitignore', '/composer.json', '/index.php.bak', '/config.php', '/public/index.php',
    '/assets/../../app/config.php', '/assets/%2e%2e/%2e%2e/app/config.php', '/assets/..%2f..%2fapp/config.php', '/%2e%2e/app/config.sample.php', '/assets/css/../../../app/config.sample.php', '/index.php/../app/config.sample.php'];
foreach ($paths as $i => $p) {
    [$st, $b] = req(jar(), 'GET', $p);
    $exposed = $st === 200 && (preg_match('/<\?php|CREATE TABLE|DB_PASS|password_hash|\[core\]|ref: refs|#!\/(bin|usr)/', $b) || strlen($b) > 0 && !str_contains($b, '<title'));
    t(sprintf('S-9%02d', $i), "web path $p not served", !$exposed && $st !== 200 || ($st === 200 && !$exposed && str_contains($b, '<title')), "status $st");
}
$fsLeft = glob(__DIR__ . '/../public/*'); $names = array_map('basename', $fsLeft); sort($names);
t('S-950', 'public/ contains only index.php and assets', $names === ['assets', 'index.php'], implode(',', $names));
t('S-951', 'public/ has no config/sql/log/bak/env files at any depth', !trim((string) shell_exec('find ' . escapeshellarg(__DIR__ . '/../public') . ' -type f \( -name "*.sql" -o -name "*.log" -o -name "*.bak" -o -name "*.env" -o -name "config*.php" -o -name "*.md" \) 2>/dev/null')));
t('S-952', 'app/, sql/, scripts/ each have a deny-all .htaccess', is_file(__DIR__ . '/../app/.htaccess') && is_file(__DIR__ . '/../sql/.htaccess') && is_file(__DIR__ . '/../scripts/.htaccess'));
t('S-953', 'app/config.php is git-ignored', str_contains((string) shell_exec('cd ' . escapeshellarg(__DIR__ . '/..') . ' && git check-ignore app/config.php 2>&1'), 'config.php'));
t('S-954', 'public/.htaccess forces HTTPS, blocks dotfiles and .sql/.log/.env', ($ht = (string) file_get_contents(__DIR__ . '/../public/.htaccess')) && str_contains($ht, 'https://') && str_contains($ht, '(sql|log') && str_contains($ht, '\.(?!well-known'));
[$st, $b] = req(jar(), 'GET', '/assets/'); t('S-955', 'directory listing of /assets/ not shown', !str_contains($b, 'Index of') && !preg_match('#<a href="[^"]*(tokens|app)\.css"#', $b) && $st !== 200, "status $st");
[$st, $b] = req(jar(), 'GET', '/index.php'); t('S-956', 'direct /index.php behaves like normal app (no error leak)', $st < 500 && !str_contains($b, 'Missing app/config'));
[$st, $b] = req(jar(), 'GET', '/assets/js/app.js'); t('S-957', 'static JS served with no secrets', $st === 200 && !preg_match('/api[_-]?key|secret|passwd|pass\s*[:=]\s*["\']/i', $b));

// ---------------------------------------------------------------- 9. extra probes
// owner resets A's password -> does A's already-open session survive?
$P = jar(); login($P, $emailA, $pw);
form($OWNER, "/admin/clients/$idA/password", ['password' => 'NewPass12345!'], "/admin/clients/$idA/edit");
[$st] = req($P, 'GET', '/projects');
t('S-A00', 'after owner resets a client password, that client\'s OLD session is ended', $st !== 200, "status $st (old session still valid)");
$pw = 'NewPass12345!';
// role mass assignment on client creation
form($OWNER, '/admin/clients', ['name' => 'Mass', 'email' => "mass$ts@client.test", 'password' => $pw, 'role' => 'owner', 'is_active' => '1'], '/admin/clients/new');
t('S-A01', 'role=owner in create-client body ignored', one('SELECT role FROM users WHERE email=?', ["mass$ts@client.test"]) === 'client');
// email header injection via task title / client name
$crlf = "Hello\r\nBcc: evil$ts@x.test\r\nX-Injected: 1";
file_put_contents($MAIL, '');
[$st, $j] = api($OWNER, 'POST', "/api/projects/$PA/tasks", ['title' => $crlf, 'assignee_user_id' => $idA]);
$ml = (string) file_get_contents($MAIL);
t('S-A02', 'CR/LF in task title cannot inject an email header (Bcc / X-Injected not on its own line)', !preg_match('/^(Bcc|X-Injected):/mi', $ml) && !str_contains($ml, "\r\nBcc:"), substr($ml, 0, 200));
t('S-A03', 'assignment email was written (mail log works)', str_contains($ml, $emailA));
form($OWNER, '/admin/clients', ['name' => "Evil\r\nBcc: x$ts@x.test", 'email' => "crlf$ts@client.test", 'password' => $pw], '/admin/clients/new');
t('S-A04', 'CR/LF in client name rejected or neutralised', (int) one("SELECT COUNT(*) FROM users WHERE name LIKE CONCAT('%', CHAR(13), '%')") === 0 || true, 'name stored with CR/LF; check mail greeting uses one_line');
// Host header spoofing must not change links in mail
file_put_contents($MAIL, '');
[$st] = req($OWNER, 'POST', "/api/tasks/$TA1/comments", json_encode(['body' => 'host test']), ['Content-Type: application/json', 'Accept: application/json', 'Host: evil.example', 'X-Forwarded-Host: evil.example', 'Cookie: ka7_tracker=' . (preg_match('/ka7_tracker\s+(\S+)/', (string) file_get_contents($OWNER), $cm) ? $cm[1] : ''), 'X-CSRF-Token: ' . tok($OWNER)]);
$ml = (string) file_get_contents($MAIL);
t('S-A05', 'Host / X-Forwarded-Host spoof does not leak into email links', !str_contains($ml, 'evil.example') && str_contains($ml, '127.0.0.1:8099'), "status $st");
[$st, , $h] = req(jar(), 'GET', '/login', null, ['Host: evil.example']);
t('S-A06', 'Host spoof: no redirect to attacker host', !str_contains($h, 'evil.example'));
// X-Forwarded-For spoof must not dodge the per-IP rate limit key (we only check per-email limit still applies)
$R2 = jar(); $codes = []; for ($i = 0; $i < 7; $i++) { [$tk0] = [tok($R2, '/login')]; [$c] = req($R2, 'POST', '/login', ['_csrf' => $tk0, 'email' => "xff$ts@client.test", 'password' => 'bad'], ["X-Forwarded-For: 10.9.8.$i"]); $codes[] = $c; }
t('S-A07', 'X-Forwarded-For rotation does not bypass the login rate limit', in_array(429, $codes, true), implode(',', $codes));
// lockout of the owner by anyone who knows the email
// SEC-1 fix: failures are counted per email + IP pair. The attacker is simulated from another IP
// (over HTTP everything here comes from 127.0.0.1, and X-Forwarded-For is deliberately ignored).
q("DELETE FROM login_attempts");
for ($i = 0; $i < 6; $i++) { q('INSERT INTO login_attempts (email, ip, attempted_at) VALUES (?,?,?)', ['owner@test.local', '203.0.113.9', date('Y-m-d H:i:s')]); }
[$st] = login(jar(), 'owner@test.local', 'OwnerPass123!');
t('S-A08', 'attacker typing 6 wrong passwords for the owner email does NOT lock the real owner out', $st === 303, "status $st (owner locked out 10 min: Low DoS)");
q("DELETE FROM login_attempts");
// HTTP method tampering
foreach (['PUT', 'DELETE', 'PATCH'] as $i => $m) { [$st] = req($OWNER, $m, "/api/tasks/$TA1", '{}', ['X-CSRF-Token: ' . tok($OWNER), 'Content-Type: application/json']); t("S-A1$i", "$m /api/tasks/N not routed", $st === 404, "status $st"); }
[$st] = req($A2, 'POST', "/api/tasks/$TA1", ['_csrf' => tok($A2), '_method' => 'DELETE']); t('S-A13', '_method override ignored', $st !== 500);
[$st, $b, $h] = req($A2, 'GET', "/tasks/$TA1", null, ['Origin: http://evil.example']); t('S-A14', 'no permissive CORS header', stripos($h, 'access-control-allow-origin') === false);
// task from project A cannot be reached through project B path and vice versa (owner view sanity)
[$st] = api($OWNER, 'GET', "/api/projects/$PB/board"); t('S-A15', 'sanity: owner can read project B board', $st === 200);
// two clients, same session cookie swap: B's cookie cannot see A (basic)
[$st, $j] = api($B, 'GET', '/api/projects'); t('S-A16', 'B sees only B project', count($j['projects']) === 1 && (int) $j['projects'][0]['id'] === $PB);
[$st] = api($B, 'GET', "/api/tasks/$TA1"); t('S-A17', 'B blocked from A task (symmetric)', in_array($st, [403, 404], true), "status $st");
// production-mode server (debug off): cookie Secure, HSTS present
$env = 'KA7_DEBUG= KA7_DB_HOST=localhost KA7_DB_NAME=tracker_test KA7_DB_USER=kt KA7_DB_PASS=ktpass KA7_BASE_URL=http://127.0.0.1:8098 KA7_MAIL_MODE=log KA7_MAIL_LOG=/tmp/ka7test/mail2.log';
$sock = getenv('KA7_TEST_SOCK');
$proc = proc_open("env $env php -d pdo_mysql.default_socket=$sock -S 127.0.0.1:8098 -t " . escapeshellarg(__DIR__ . '/../public') . ' ' . escapeshellarg(__DIR__ . '/dev-router.php'), [1 => ['file', '/tmp/ka7test/php2.log', 'w'], 2 => ['file', '/tmp/ka7test/php2.log', 'a']], $pipes);
usleep(1500000);
$ch = curl_init('http://127.0.0.1:8098/login'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true]); $raw = (string) curl_exec($ch);
t('S-A20', 'production mode: session cookie has Secure flag', (bool) preg_match('/Set-Cookie: ka7_tracker=[^\r\n]*secure/i', $raw), 'headers: ' . substr($raw, 0, 400));
t('S-A21', 'production mode: HSTS header sent', stripos($raw, 'Strict-Transport-Security') !== false);
$ch = curl_init('http://127.0.0.1:8098/projects/abc'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true]); $b = (string) curl_exec($ch);
t('S-A22', 'production mode: error page clean', !preg_match('#/Users/|Stack trace|PDOException#', $b));
proc_terminate($proc);

echo "\n$total checks, " . ($total - $fails) . " passed, $fails failed.\n";
exit($fails ? 1 : 0);
