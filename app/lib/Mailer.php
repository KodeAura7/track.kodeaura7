<?php
declare(strict_types=1);

/**
 * Email alerts: a small SMTP client plus the two notification hooks that app/lib/tasks.php calls.
 *
 * Why a built-in client and not PHPMailer: the alerts are two plain-text emails, so a ~100-line client
 * covers the need, there is nothing to vendor or update, and no Composer is needed on Hostinger.
 * If richer mail is ever needed, drop PHPMailer into app/lib/vendor/ and change mailer_smtp_send() only.
 *
 * Settings (app/config.php, each overridable with KA7_ env vars, see config()):
 *   mail_mode          'smtp' (really send) or 'log' (development: write to the log file, send nothing).
 *                      Anything other than 'smtp' is treated as 'log', so a missing setting never sends mail.
 *   mail_log           file for 'log' mode (default storage/mail.log next to app/).
 *   smtp.host/port/secure('ssl'|'tls'|'none')/user/pass, mail_from.address/name, base_url.
 *
 * Rules: never email the person who made the change; never email a deactivated user; every attempt is
 * written to email_log; a mail failure is caught and logged and never reaches the user's action.
 */

const MAILER_TIMEOUT = 10;

// ---------------------------------------------------------------- text helpers

/** Strip line breaks and control characters so a value can never inject a header or extra line. */
function mailer_one_line(string $s): string
{
    return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $s));
}

function mailer_encode_header(string $s): string
{
    $s = mailer_one_line($s);
    return preg_match('/^[\x20-\x7E]*$/', $s) ? $s : '=?UTF-8?B?' . base64_encode($s) . '?=';
}

function mailer_due_text(?string $due): string
{
    $ts = ($due === null || $due === '') ? false : strtotime($due);
    return $ts === false ? 'Not set' : date('j M Y', $ts);
}

function mailer_task_link(int $taskId): string
{
    return rtrim((string) config('base_url', ''), '/') . '/tasks/' . $taskId;
}

function mailer_excerpt(string $body): string
{
    $body = trim($body);
    return mb_strlen($body) > 200 ? mb_substr($body, 0, 200) . '...' : $body;
}

const MAILER_FOOTER = "--\nYou are getting this email because you are part of a project on KodeAura7 Tracker.\n"
    . "Please do not reply to this email. Use the link above instead.\n";

/** @return array{subject: string, body: string} wording from docs/COPY.md section 2.1 */
function mailer_compose_assigned(array $task, string $recipientName, string $assignedBy): array
{
    $title = mailer_one_line((string) $task['title']);
    $body = "Hi " . mailer_one_line($recipientName) . ",\n\n"
        . mailer_one_line($assignedBy) . ' has assigned a task to you in the project "'
        . mailer_one_line((string) $task['project_name']) . "\".\n\n"
        . "Task: $title\n"
        . 'Due: ' . mailer_due_text($task['due_date'] ?? null) . "\n\n"
        . "Open the task here:\n" . mailer_task_link((int) $task['id']) . "\n\n"
        . "Thanks,\nKodeAura7 Tracker\n\n" . MAILER_FOOTER;
    return ['subject' => mailer_one_line($assignedBy) . " gave you a task: $title", 'body' => $body];
}

/** @return array{subject: string, body: string} wording from docs/COPY.md section 2.2 */
function mailer_compose_comment(array $task, string $recipientName, string $commenter, string $commentBody): array
{
    $title = mailer_one_line((string) $task['title']);
    $body = "Hi " . mailer_one_line($recipientName) . ",\n\n"
        . mailer_one_line($commenter) . " wrote a comment on \"$title\" in the project \""
        . mailer_one_line((string) $task['project_name']) . "\":\n\n"
        . '"' . mailer_excerpt($commentBody) . "\"\n\n"
        . "Read it and reply here:\n" . mailer_task_link((int) $task['id']) . "\n\n"
        . "Thanks,\nKodeAura7 Tracker\n\n" . MAILER_FOOTER;
    return ['subject' => "New comment on \"$title\"", 'body' => $body];
}

// ---------------------------------------------------------------- sending

/** Build the raw message (headers + body, CRLF line ends, UTF-8, base64 body). */
function mailer_build_message(string $toEmail, string $toName, string $subject, string $body): string
{
    $from = (array) config('mail_from', []);
    $fromAddr = mailer_one_line((string) ($from['address'] ?? ''));
    $fromName = mailer_one_line((string) ($from['name'] ?? 'KodeAura7 Tracker'));
    $domain = substr(strrchr($fromAddr, '@') ?: '@localhost', 1);
    $q = fn(string $n) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], mailer_one_line($n)) . '"';
    $headers = [
        'Date: ' . date('r'),
        'From: ' . (preg_match('/^[\x20-\x7E]*$/', $fromName) ? $q($fromName) : mailer_encode_header($fromName)) . " <$fromAddr>",
        'To: ' . (preg_match('/^[\x20-\x7E]*$/', $toName) ? $q($toName) : mailer_encode_header($toName)) . ' <' . mailer_one_line($toEmail) . '>',
        'Subject: ' . mailer_encode_header($subject),
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
        'Auto-Submitted: auto-generated',
    ];
    return implode("\r\n", $headers) . "\r\n\r\n"
        . chunk_split(base64_encode(str_replace(["\r\n", "\r"], "\n", $body)), 76, "\r\n");
}

/** Read one (possibly multi-line) SMTP reply; returns [code, text]. */
function mailer_smtp_read($fp): array
{
    $text = '';
    while (($line = fgets($fp, 1024)) !== false) {
        $text .= $line;
        if (strlen($line) < 4 || $line[3] !== '-') {
            return [(int) substr($line, 0, 3), trim($text)];
        }
    }
    throw new RuntimeException('SMTP connection closed or timed out');
}

function mailer_smtp_cmd($fp, ?string $cmd, array $okCodes): string
{
    if ($cmd !== null) {
        fwrite($fp, $cmd . "\r\n");
    }
    [$code, $text] = mailer_smtp_read($fp);
    if (!in_array($code, $okCodes, true)) {
        // Never echo the command: it may be the base64 password.
        throw new RuntimeException('SMTP error ' . $code . ': ' . $text);
    }
    return $text;
}

/** Deliver one message over SMTP. Throws RuntimeException on any failure. */
function mailer_smtp_send(string $toEmail, string $message): void
{
    $host = (string) config('smtp.host');
    $port = (int) config('smtp.port', 465);
    $secure = (string) config('smtp.secure', 'ssl');
    $fromAddr = mailer_one_line((string) config('mail_from.address', ''));
    if ($host === '' || $fromAddr === '') {
        throw new RuntimeException('SMTP is not configured');
    }
    $fp = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port,
        $errno, $errstr, MAILER_TIMEOUT);
    if (!$fp) {
        throw new RuntimeException("Cannot connect to $host:$port ($errstr)");
    }
    stream_set_timeout($fp, MAILER_TIMEOUT);
    try {
        $helo = preg_replace('/[^A-Za-z0-9.-]/', '', (string) parse_url((string) config('base_url', ''), PHP_URL_HOST)) ?: 'localhost';
        mailer_smtp_cmd($fp, null, [220]);
        mailer_smtp_cmd($fp, "EHLO $helo", [250]);
        if ($secure === 'tls') {
            mailer_smtp_cmd($fp, 'STARTTLS', [220]);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('STARTTLS failed');
            }
            mailer_smtp_cmd($fp, "EHLO $helo", [250]);
        }
        $user = (string) config('smtp.user', '');
        if ($user !== '') {
            mailer_smtp_cmd($fp, 'AUTH LOGIN', [334]);
            mailer_smtp_cmd($fp, base64_encode($user), [334]);
            mailer_smtp_cmd($fp, base64_encode((string) config('smtp.pass', '')), [235]);
        }
        mailer_smtp_cmd($fp, "MAIL FROM:<$fromAddr>", [250]);
        mailer_smtp_cmd($fp, 'RCPT TO:<' . mailer_one_line($toEmail) . '>', [250, 251]);
        mailer_smtp_cmd($fp, 'DATA', [354]);
        // Dot-stuff lines that start with "." and end with the terminator.
        mailer_smtp_cmd($fp, preg_replace('/^\./m', '..', $message) . "\r\n.", [250]);
        @fwrite($fp, "QUIT\r\n");
    } finally {
        fclose($fp);
    }
}

function mailer_log_path(): string
{
    return (string) config('mail_log', dirname(APP_ROOT) . '/storage/mail.log');
}

/** Development mode: append the whole message to the log file instead of sending. */
function mailer_write_log_file(string $toEmail, string $subject, string $body): void
{
    $path = mailer_log_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create mail log folder');
    }
    $entry = '=== ' . date('c') . " | To: $toEmail | Subject: $subject\n$body\n";
    if (@file_put_contents($path, $entry, FILE_APPEND | LOCK_EX) === false) {
        throw new RuntimeException('Cannot write mail log file');
    }
}

function mailer_record(string $toEmail, string $subject, string $status, ?string $error): void
{
    try {
        db_query('INSERT INTO email_log (to_email, subject, status, error) VALUES (?, ?, ?, ?)',
            [mb_substr($toEmail, 0, 190), mb_substr($subject, 0, 255), $status, $error]);
    } catch (Throwable $e) {
        error_log('[tracker] email_log: ' . $e->getMessage());
    }
}

/**
 * Send (or, in development mode, log) one email and record the attempt. Never throws.
 * @return bool true when handed to the mail server (or written to the dev log)
 */
function mailer_send(string $toEmail, string $toName, string $subject, string $body): bool
{
    $toEmail = mailer_one_line($toEmail);
    $subject = mailer_one_line($subject);
    try {
        if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Invalid recipient address');
        }
        if ((string) config('mail_mode', 'log') === 'smtp') {
            mailer_smtp_send($toEmail, mailer_build_message($toEmail, $toName, $subject, $body));
            $note = null;
        } else {
            mailer_write_log_file($toEmail, $subject, $body);
            $note = 'Development mode: written to the mail log, not sent.';
        }
        mailer_record($toEmail, $subject, 'sent', $note);
        return true;
    } catch (Throwable $e) {
        error_log('[tracker] mail to ' . $toEmail . ' failed: ' . $e->getMessage());
        mailer_record($toEmail, $subject, 'failed', mb_substr($e->getMessage(), 0, 1000));
        return false;
    }
}

// ---------------------------------------------------------------- notification hooks

/** An active user by id, or null. */
function mailer_active_user(int $id): ?array
{
    $row = db_query('SELECT id, role, name, email FROM users WHERE id = ? AND is_active = 1', [$id])->fetch();
    return $row ?: null;
}

/** Hook: a task was assigned or reassigned to $recipientId by $actor. */
function notify_task_assigned(array $task, array $actor, int $recipientId): void
{
    try {
        if ($recipientId === (int) $actor['id']) {
            return;
        }
        $to = mailer_active_user($recipientId);
        if ($to === null) {
            return;
        }
        $m = mailer_compose_assigned($task, (string) $to['name'], (string) $actor['name']);
        mailer_send((string) $to['email'], (string) $to['name'], $m['subject'], $m['body']);
    } catch (Throwable $e) {
        error_log('[tracker] notify_task_assigned: ' . $e->getMessage());
    }
}

/** Hook: $actor wrote $comment on $task. Owner comments go to the project's client, client comments to the owner. */
function notify_comment_added(array $task, array $actor, array $comment): void
{
    try {
        if ($actor['role'] === 'owner') {
            $to = mailer_active_user((int) $task['project_client_id']);
        } else {
            $row = db_query("SELECT id FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1")->fetch();
            $to = $row ? mailer_active_user((int) $row['id']) : null;
        }
        if ($to === null || (int) $to['id'] === (int) $actor['id']) {
            return;
        }
        $m = mailer_compose_comment($task, (string) $to['name'], (string) $actor['name'], (string) $comment['body']);
        mailer_send((string) $to['email'], (string) $to['name'], $m['subject'], $m['body']);
    } catch (Throwable $e) {
        error_log('[tracker] notify_comment_added: ' . $e->getMessage());
    }
}
