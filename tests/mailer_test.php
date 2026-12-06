<?php
declare(strict_types=1);
// Run: php tests/mailer_test.php   (email alerts; SQLite stands in for MySQL, a tiny fake SMTP server for the mail host)
define('APP_ROOT', dirname(__DIR__) . '/app');
$logFile = sys_get_temp_dir() . '/ka7_mail_test_' . getmypid() . '.log';
@unlink($logFile);
$GLOBALS['config'] = ['debug' => true, 'base_url' => 'https://track.example.test', 'mail_mode' => 'log', 'mail_log' => $logFile,
    'mail_from' => ['address' => 'noreply@example.test', 'name' => 'KodeAura7 Tracker']];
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
        $p->exec("CREATE TABLE email_log (id INTEGER PRIMARY KEY AUTOINCREMENT, to_email TEXT NOT NULL, subject TEXT NOT NULL, status TEXT NOT NULL, error TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
    }
    return $p;
}
function db_query(string $sql, array $params = []): PDOStatement { $s = db()->prepare($sql); $s->execute($params); return $s; }
foreach (['admin', 'access', 'tasks', 'Mailer'] as $l) require_once APP_ROOT . "/lib/$l.php";

db_query("INSERT INTO users (id, role, name, email, can_create_tasks) VALUES (1,'owner','Olivia Owner','owner@x.in',1)");
db_query("INSERT INTO users (id, role, name, email, can_create_tasks) VALUES (2,'client','Acme Ltd','acme@x.in',1)");
db_query("INSERT INTO users (id, role, name, email, can_create_tasks) VALUES (3,'client','Beta','beta@x.in',1)");
db_query("INSERT INTO projects (id, client_id, name) VALUES (10,2,'Acme site')");
$u = fn(int $id) => db_query('SELECT * FROM users WHERE id=?', [$id])->fetch();
$log = fn() => is_file($logFile) ? (string) file_get_contents($logFile) : '';
$rows = fn() => db_query('SELECT * FROM email_log ORDER BY id')->fetchAll();
$reset = function () use ($logFile) { @unlink($logFile); db_query('DELETE FROM email_log'); };

// --- wording (docs/COPY.md section 2)
$task = ['id' => 7, 'title' => 'Send us your logo', 'project_name' => 'Acme site', 'due_date' => '2026-12-12'];
$m = mailer_compose_assigned($task, 'Acme Ltd', 'Olivia Owner');
check('assigned subject', $m['subject'] === 'Olivia Owner gave you a task: Send us your logo');
check('assigned body', str_contains($m['body'], "Hi Acme Ltd,\n\nOlivia Owner has assigned a task to you in the project \"Acme site\".\n\nTask: Send us your logo\nDue: 12 Dec 2026\n\nOpen the task here:\nhttps://track.example.test/tasks/7\n\nThanks,\nKodeAura7 Tracker\n"));
check('footer present', str_contains($m['body'], "--\nYou are getting this email because you are part of a project on KodeAura7 Tracker.\nPlease do not reply to this email. Use the link above instead."));
check('no due date -> Not set', str_contains(mailer_compose_assigned(array_merge($task, ['due_date' => null]), 'A', 'B')['body'], 'Due: Not set'));
$c = mailer_compose_comment($task, 'Olivia Owner', 'Acme Ltd', 'Here it is');
check('comment subject', $c['subject'] === 'New comment on "Send us your logo"');
check('comment body', str_contains($c['body'], "Acme Ltd wrote a comment on \"Send us your logo\" in the project \"Acme site\":\n\n\"Here it is\"\n\nRead it and reply here:\nhttps://track.example.test/tasks/7\n"));
check('short excerpt has no dots', !str_contains($c['body'], '...'));
$long = mailer_compose_comment($task, 'A', 'B', str_repeat('x', 250))['body'];
check('long excerpt cut at 200 + ...', str_contains($long, '"' . str_repeat('x', 200) . '..."') && !str_contains($long, str_repeat('x', 201)));
check('exactly 200 chars not cut', !str_contains(mailer_compose_comment($task, 'A', 'B', str_repeat('y', 200))['body'], '...'));
check('line breaks in title cannot add lines', !str_contains(mailer_compose_assigned(['title' => "Hi\r\nBcc: evil@x.in"] + $task, 'A', 'B')['subject'], "\n"));

// --- dev mode: written to the log file, nothing sent, attempt recorded
$reset();
check('log mode returns true', mailer_send('acme@x.in', 'Acme', 'Hello', "Body text\n"));
check('log file has the email', str_contains($log(), 'To: acme@x.in') && str_contains($log(), 'Subject: Hello') && str_contains($log(), 'Body text'));
check('email_log row (sent)', count($rows()) === 1 && $rows()[0]['status'] === 'sent' && $rows()[0]['to_email'] === 'acme@x.in');
check('missing mail_mode never sends', (function () use ($logFile) {
    $keep = $GLOBALS['config']; unset($GLOBALS['config']['mail_mode']); $GLOBALS['config']['smtp'] = ['host' => '127.0.0.1', 'port' => 1];
    $ok = mailer_send('acme@x.in', 'A', 'S', 'B'); $GLOBALS['config'] = $keep; return $ok; })());

$reset();
check('invalid recipient fails safely', mailer_send("bad\r\nBcc: x@y.in", 'A', 'S', 'B') === false);
check('invalid recipient logged as failed', ($rows()[0]['status'] ?? '') === 'failed' && $log() === '');
$reset();
$GLOBALS['config']['mail_log'] = '/proc/nope/cannot/write.log';
check('unwritable log file does not throw', mailer_send('acme@x.in', 'A', 'S', 'B') === false && ($rows()[0]['status'] ?? '') === 'failed');
$GLOBALS['config']['mail_log'] = $logFile;

// --- assignment rules
$reset();
$t = task_create($u(1), 10, ['title' => 'Logo', 'due_date' => '2026-12-12'])['task'];
check('create unassigned sends nothing', count($rows()) === 0);
$r = task_assign($u(1), (int) $t['id'], 2);
check('owner assigns to client: ok', $r['ok'] && $r['changed']);
check('one email to client', count($rows()) === 1 && $rows()[0]['to_email'] === 'acme@x.in');
check('assignment email subject + link', $rows()[0]['subject'] === 'Olivia Owner gave you a task: Logo' && str_contains($log(), "https://track.example.test/tasks/{$t['id']}"));
task_assign($u(1), (int) $t['id'], 2);
check('assigning to same person again sends nothing', count($rows()) === 1);
$r = task_assign($u(2), (int) $t['id'], 1);
check('client hands back: email to owner', $r['ok'] && count($rows()) === 2 && $rows()[1]['to_email'] === 'owner@x.in' && str_contains($rows()[1]['subject'], 'Acme Ltd gave you a task'));
$before = count($rows());
task_assign($u(1), (int) $t['id'], 1);
check('assigning to yourself sends nothing', count($rows()) === $before);
task_assign($u(1), (int) $t['id'], null);
check('unassigning sends nothing', count($rows()) === $before);
$r = task_create($u(1), 10, ['title' => 'Made assigned', 'assignee_user_id' => 2]);
check('create with assignee emails them', $r['ok'] && count($rows()) === $before + 1 && $rows()[$before]['to_email'] === 'acme@x.in');
$before = count($rows());
db_query('UPDATE users SET is_active = 0 WHERE id = 2');
$r = task_assign($u(1), (int) $t['id'], 2);
check('deactivated assignee is refused, no email', !$r['ok'] && count($rows()) === $before);
check('notify hook skips deactivated user directly', (function () use ($t, $u, $rows, $before) {
    notify_task_assigned(task_find($u(1), (int) $t['id']), $u(1), 2); return count($rows()) === $before; })());

// --- comment rules
db_query('UPDATE users SET is_active = 1 WHERE id = 2');
$reset();
$r = comment_add($u(1), (int) $t['id'], 'Please send the logo');
check('owner comment: email to project client only', $r['ok'] && count($rows()) === 1 && $rows()[0]['to_email'] === 'acme@x.in' && $rows()[0]['subject'] === "New comment on \"Logo\"");
check('comment email has excerpt and link', str_contains($log(), '"Please send the logo"') && str_contains($log(), "/tasks/{$t['id']}"));
$r = comment_add($u(2), (int) $t['id'], 'Done, see link');
check('client comment: email to owner only', $r['ok'] && count($rows()) === 2 && $rows()[1]['to_email'] === 'owner@x.in');
db_query('UPDATE users SET is_active = 0 WHERE id = 2');
$before = count($rows());
comment_add($u(1), (int) $t['id'], 'Anyone there?');
check('no comment email to a deactivated client', count($rows()) === $before);
db_query('UPDATE users SET is_active = 1 WHERE id = 2');
db_query('UPDATE users SET is_active = 0 WHERE id = 1');
check('no comment email to a deactivated owner', (function () use ($t, $rows, $before) {
    db_query("INSERT INTO comments (task_id, user_id, body) VALUES (?,2,'x')", [(int) $t['id']]);
    notify_comment_added(task_find(['id' => 2, 'role' => 'client', 'is_active' => 1], (int) $t['id']), ['id' => 2, 'role' => 'client', 'name' => 'Acme Ltd'], ['body' => 'x']);
    return count($rows()) === $before; })());
db_query('UPDATE users SET is_active = 1 WHERE id = 1');

// --- a mail failure never breaks the action
$reset();
$GLOBALS['config']['mail_mode'] = 'smtp';
$GLOBALS['config']['smtp'] = ['host' => '127.0.0.1', 'port' => 1, 'secure' => 'none', 'user' => '', 'pass' => ''];
$r = task_assign($u(1), (int) $t['id'], 2);
check('assign succeeds although SMTP is down', $r['ok'] && (int) db_query('SELECT assignee_user_id FROM tasks WHERE id=?', [(int) $t['id']])->fetchColumn() === 2);
$r = comment_add($u(1), (int) $t['id'], 'Still saved');
check('comment saved although SMTP is down', $r['ok'] && (int) db_query('SELECT COUNT(*) FROM comments WHERE body = ?', ['Still saved'])->fetchColumn() === 1);
check('failures recorded in email_log', count($rows()) === 2 && $rows()[0]['status'] === 'failed' && $rows()[0]['error'] !== null);

// --- real SMTP conversation against the fake server
function smtp_run(string $mode, callable $send): array {
    $port = random_int(20000, 60000);
    $out = sys_get_temp_dir() . '/ka7_smtp_' . getmypid() . '_' . $port . '.txt';
    @unlink($out);
    $p = proc_open([PHP_BINARY, __DIR__ . '/fake_smtp.php', (string) $port, $out, $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) return [false, ''];
    fgets($pipes[1]); // "ready"
    $GLOBALS['config']['smtp'] = ['host' => '127.0.0.1', 'port' => $port, 'secure' => 'none', 'user' => 'noreply@example.test', 'pass' => 'secret-pass'];
    $res = $send();
    proc_close($p);
    $got = is_file($out) ? (string) file_get_contents($out) : '';
    @unlink($out);
    return [$res, $got];
}
$reset();
[$ok, $got] = smtp_run('', fn() => mailer_send('acme@x.in', 'Acme Ltd', 'Hi there', "Line one\n.dot line\n"));
check('SMTP send succeeds', $ok === true);
check('SMTP: envelope', str_contains($got, "MAIL FROM:<noreply@example.test>") && str_contains($got, "RCPT TO:<acme@x.in>"));
check('SMTP: headers', str_contains($got, "Subject: Hi there\r\n") && str_contains($got, 'From: "KodeAura7 Tracker" <noreply@example.test>') && str_contains($got, 'To: "Acme Ltd" <acme@x.in>'));
check('SMTP: body is base64 UTF-8', str_contains($got, 'Content-Transfer-Encoding: base64') && str_contains($got, chunk_split(base64_encode("Line one\n.dot line\n"), 76, "\r\n")));
check('SMTP: logged sent', ($rows()[0]['status'] ?? '') === 'sent' && $rows()[0]['error'] === null);
check('SMTP: password never in email_log', !str_contains(json_encode($rows()), 'secret-pass'));
$reset();
[$ok, $got] = smtp_run('reject-auth', fn() => mailer_send('acme@x.in', 'Acme', 'S', 'B'));
check('rejected login -> false, no throw', $ok === false);
check('rejected login logged without password', ($rows()[0]['status'] ?? '') === 'failed' && str_contains((string) $rows()[0]['error'], '535') && !str_contains((string) $rows()[0]['error'], 'secret-pass') && !str_contains((string) $rows()[0]['error'], base64_encode('secret-pass')));
$reset();
[$ok, $got] = smtp_run('', fn() => mailer_send('acme@x.in', 'Zoë "Z" Ünï', "Zoë: ünï\r\nBcc: evil@x.in", 'B'));
check('non-ASCII/header injection: no Bcc header', $ok === true && !preg_match('/^Bcc:/mi', $got) && str_contains($got, '=?UTF-8?B?'));

@unlink($logFile);
echo $fail ? "$fail of $n checks FAILED\n" : "All $n checks passed\n";
exit($fail ? 1 : 0);
