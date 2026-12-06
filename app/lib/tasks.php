<?php
declare(strict_types=1);

/**
 * Project and task logic: lists, board, create, update, status/position, assign, detail, comments.
 * No HTTP in here, so it can be tested without a server. Every function takes the signed-in user row
 * and re-checks it against the database (still active, current can_create_tasks) and against
 * can_access_project() for the task's project, so a missing control in the UI never opens a hole.
 *
 * Failures: ['ok' => false, 'code' => 'not_found'|'forbidden'|'invalid'|'failed', 'errors' => [field => message]].
 * 'not_found' is used both for missing rows and for rows the user may not see, so nothing is revealed.
 *
 * Email hooks (implemented by the mail layer; skipped silently when absent, and a mail failure never
 * blocks the action):
 *   notify_task_assigned(array $task, array $actor, int $recipientId): void
 *   notify_comment_added(array $task, array $actor, array $comment): void
 */

const TASK_STATUSES = ['todo', 'in_progress', 'waiting_on_client', 'done'];
const TASK_STATUS_LABELS = [
    'todo' => 'To Do', 'in_progress' => 'In Progress', 'waiting_on_client' => 'Waiting on Client', 'done' => 'Done',
];
const TASK_TITLE_MAX = 150;
const TASK_DESCRIPTION_MAX = 5000;
const COMMENT_MAX = 5000;

const TASK_MSG_FORBIDDEN = "You can't make this change.";
const TASK_MSG_NO_CREATE = "You can't add tasks yourself right now. Please ask KodeAura7 to add it for you.";
const TASK_MSG_FAILED = "We couldn't save your changes. Please try again.";

function task_fail(string $code, array $errors = []): array
{
    if (!$errors && $code === 'forbidden') {
        $errors = ['_form' => TASK_MSG_FORBIDDEN];
    }
    return ['ok' => false, 'code' => $code, 'errors' => $errors];
}

/** int from an int or a digit string (form or JSON input); null for anything else. */
function task_int(mixed $v): ?int
{
    if (is_int($v)) {
        return $v;
    }
    return is_string($v) && ctype_digit($v) && strlen($v) < 10 ? (int) $v : null;
}

/** 'YYYY-MM-DD' when it is a real calendar date, otherwise null. */
function task_parse_date(string $s): ?string
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    return $d !== false && $d->format('Y-m-d') === $s ? $s : null;
}

/** Fresh copy of the acting user from the database; null if missing or deactivated. */
function task_fresh_user(?array $user): ?array
{
    if ($user === null || !isset($user['id'])) {
        return null;
    }
    $row = db_query('SELECT id, role, name, email, is_active, can_create_tasks FROM users WHERE id = ?',
        [(int) $user['id']])->fetch();
    if (!$row || (int) $row['is_active'] !== 1 || !in_array($row['role'], ['owner', 'client'], true)) {
        return null;
    }
    return $row;
}

function task_notify(string $hook, mixed ...$args): void
{
    if (!function_exists($hook)) {
        return;
    }
    try {
        $hook(...$args);
    } catch (Throwable $e) {
        error_log('[tracker] ' . $hook . ': ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------- projects

/** Owner: every project. Client: only projects linked to them. Includes task counts for progress. */
function task_projects_for_user(array $user): array
{
    $me = task_fresh_user($user);
    if ($me === null) {
        return [];
    }
    $sql = "SELECT p.id, p.client_id, p.name, p.description, p.status, p.created_at,
                   u.name AS client_name, u.company AS client_company,
                   (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id) AS task_count,
                   (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.status = 'done') AS done_count,
                   (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.status = 'waiting_on_client') AS wait_count
              FROM projects p JOIN users u ON u.id = p.client_id";
    $params = [];
    if ($me['role'] === 'client') {
        $sql .= ' WHERE p.client_id = ?';
        $params[] = (int) $me['id'];
    }
    $sql .= ' ORDER BY p.created_at DESC, p.id DESC';
    $rows = db_query($sql, $params)->fetchAll();
    foreach ($rows as &$r) {
        $r['task_count'] = (int) $r['task_count'];
        $r['done_count'] = (int) $r['done_count'];
        $r['wait_count'] = (int) $r['wait_count'];
    }
    return $rows;
}

/** Whether this user may create tasks in this project (used for buttons AND enforced on create). */
function task_user_can_create(array $me, int $projectId): bool
{
    if (!can_access_project($me, $projectId)) {
        return false;
    }
    return $me['role'] === 'owner' || (int) $me['can_create_tasks'] === 1;
}

/** Board data: project plus tasks grouped by the four statuses, each in card order. Null if no access. */
function task_board(array $user, int $projectId): ?array
{
    $me = task_fresh_user($user);
    if ($me === null || !can_access_project($me, $projectId)) {
        return null;
    }
    $project = db_query(
        'SELECT p.id, p.client_id, p.name, p.description, p.status, u.name AS client_name
           FROM projects p JOIN users u ON u.id = p.client_id WHERE p.id = ?', [$projectId])->fetch();
    if (!$project) {
        return null;
    }
    $rows = db_query(
        'SELECT t.id, t.project_id, t.title, t.status, t.assignee_user_id, a.name AS assignee_name,
                t.due_date, t.position, t.created_by,
                (SELECT COUNT(*) FROM comments c WHERE c.task_id = t.id) AS comment_count
           FROM tasks t LEFT JOIN users a ON a.id = t.assignee_user_id
          WHERE t.project_id = ? ORDER BY t.position ASC, t.id ASC', [$projectId])->fetchAll();

    $columns = [];
    foreach (TASK_STATUSES as $s) {
        $columns[$s] = ['status' => $s, 'label' => TASK_STATUS_LABELS[$s], 'tasks' => []];
    }
    foreach ($rows as $r) {
        $r['id'] = (int) $r['id'];
        $r['comment_count'] = (int) $r['comment_count'];
        $r['can_move'] = task_user_can_modify($me, $r);
        $columns[$r['status']]['tasks'][] = $r;
    }
    return [
        'project' => $project,
        'columns' => $columns,
        'can_create_tasks' => task_user_can_create($me, $projectId),
    ];
}

// ---------------------------------------------------------------- task lookup and permissions

/**
 * One task with project/people names, only if the user can access the task's project.
 * Anything else (missing, other client's, deactivated user) returns null.
 */
function task_find(array $me, int $taskId): ?array
{
    $row = db_query(
        'SELECT t.id, t.project_id, t.title, t.description, t.status, t.assignee_user_id, t.created_by,
                t.due_date, t.position, t.created_at, t.updated_at,
                p.name AS project_name, p.client_id AS project_client_id, c.name AS client_name,
                a.name AS assignee_name, cr.name AS creator_name
           FROM tasks t
           JOIN projects p ON p.id = t.project_id
           JOIN users c ON c.id = p.client_id
           LEFT JOIN users a ON a.id = t.assignee_user_id
           LEFT JOIN users cr ON cr.id = t.created_by
          WHERE t.id = ?', [$taskId])->fetch();
    if (!$row || !can_access_project($me, (int) $row['project_id'])) {
        return null;
    }
    return $row;
}

/** Owner: any task. Client: only tasks assigned to them or created by them. */
function task_user_can_modify(array $me, array $task): bool
{
    if ($me['role'] === 'owner') {
        return true;
    }
    $mine = (int) $me['id'];
    return ($task['assignee_user_id'] !== null && (int) $task['assignee_user_id'] === $mine)
        || (int) $task['created_by'] === $mine;
}

/** People this user may assign this task to: the owner, plus the project's client (owner only). */
function task_assign_options(array $me, array $task): array
{
    $owners = db_query("SELECT id, name, role FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id")->fetchAll();
    if ($me['role'] === 'client') {
        return $owners;
    }
    $client = db_query("SELECT id, name, role FROM users WHERE id = ? AND role = 'client' AND is_active = 1",
        [(int) $task['project_client_id']])->fetch();
    return $client ? array_merge($owners, [$client]) : $owners;
}

/** People the "New task" form may offer as assignee: the owner, plus the project's client when the owner is creating. */
function task_new_assignees(array $me, array $project): array
{
    return task_assign_options($me, ['project_client_id' => $project['client_id']]);
}

/** [code, message] when $assigneeId is not allowed for this actor and project; null when fine. */
function task_assignee_error(array $me, int $projectClientId, int $assigneeId): ?array
{
    $target = db_query('SELECT id, role, is_active FROM users WHERE id = ?', [$assigneeId])->fetch();
    $isOwner = $target && $target['role'] === 'owner';
    $isProjectClient = $target && $target['role'] === 'client' && (int) $target['id'] === $projectClientId;
    if ($me['role'] === 'client' && !($target && $isOwner && (int) $target['is_active'] === 1)) {
        return ['forbidden', 'You can only hand a task back to KodeAura7.'];
    }
    if (!$target || !($isOwner || $isProjectClient) || (int) $target['is_active'] !== 1) {
        return ['invalid', 'Please choose the owner or this project\'s client.'];
    }
    return null;
}

// ---------------------------------------------------------------- create / update

/** Validate task fields. With $partial only the keys present are checked. Returns [clean, errors]. */
function task_validate_fields(array $in, bool $partial): array
{
    $clean = [];
    $errors = [];
    if (!$partial || array_key_exists('title', $in)) {
        $title = is_string($in['title'] ?? null) ? trim($in['title']) : '';
        if ($title === '') {
            $errors['title'] = 'Please give the task a title.';
        } elseif (admin_len($title) > TASK_TITLE_MAX) {
            $errors['title'] = 'Please keep the title under 150 characters.';
        }
        $clean['title'] = $title;
    }
    if (array_key_exists('description', $in)) {
        $desc = $in['description'];
        $desc = $desc === null ? '' : (is_string($desc) ? trim($desc) : null);
        if ($desc === null || admin_len($desc) > TASK_DESCRIPTION_MAX) {
            $errors['description'] = 'Please keep the description under 5000 characters.';
        } else {
            $clean['description'] = $desc === '' ? null : $desc;
        }
    }
    if (array_key_exists('due_date', $in)) {
        $due = $in['due_date'];
        if ($due === null || $due === '') {
            $clean['due_date'] = null;
        } elseif (is_string($due) && task_parse_date(trim($due)) !== null) {
            $clean['due_date'] = trim($due);
        } else {
            $errors['due_date'] = "That date doesn't look right.";
        }
    }
    return [$clean, $errors];
}

function task_next_position(int $projectId, string $status): int
{
    return (int) db_query('SELECT COALESCE(MAX(position), -1) + 1 FROM tasks WHERE project_id = ? AND status = ?',
        [$projectId, $status])->fetchColumn();
}

/**
 * Create a task. The owner may create in any project; a client only in their own project and only
 * while users.can_create_tasks = 1. Optional input: description, due_date, status, assignee_user_id.
 */
function task_create(array $user, int $projectId, array $in): array
{
    $me = task_fresh_user($user);
    if ($me === null || !can_access_project($me, $projectId)) {
        return task_fail('not_found');
    }
    if (!task_user_can_create($me, $projectId)) {
        return task_fail('forbidden', ['_form' => TASK_MSG_NO_CREATE]);
    }
    [$clean, $errors] = task_validate_fields($in, false);

    $status = $in['status'] ?? 'todo';
    if (!is_string($status) || !in_array($status, TASK_STATUSES, true)) {
        $errors['status'] = 'Please choose a valid status.';
    }
    $assignee = null;
    $rawAssignee = $in['assignee_user_id'] ?? null;
    if ($rawAssignee !== null && $rawAssignee !== '') {
        $assignee = task_int($rawAssignee);
        $clientId = (int) db_query('SELECT client_id FROM projects WHERE id = ?', [$projectId])->fetchColumn();
        $err = $assignee === null ? ['invalid', 'Please choose the owner or this project\'s client.']
            : task_assignee_error($me, $clientId, $assignee);
        if ($err !== null) {
            $errors['assignee_user_id'] = $err[1];
        }
    }
    if ($errors) {
        return task_fail('invalid', $errors);
    }
    try {
        db_query(
            'INSERT INTO tasks (project_id, title, description, status, assignee_user_id, created_by, due_date, position)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$projectId, $clean['title'], $clean['description'] ?? null, $status, $assignee, (int) $me['id'],
             $clean['due_date'] ?? null, task_next_position($projectId, $status)]);
        $id = (int) db()->lastInsertId();
    } catch (PDOException $e) {
        error_log('[tracker] create task: ' . $e->getMessage());
        return task_fail('failed', ['_form' => "We couldn't add the task. Please try again."]);
    }
    $task = task_find($me, $id);
    if ($assignee !== null && $assignee !== (int) $me['id']) {
        task_notify('notify_task_assigned', $task, $me, $assignee);
    }
    return ['ok' => true, 'errors' => [], 'id' => $id, 'task' => $task];
}

/** Edit title, description and due date (only the keys sent). Client: only tasks that are theirs to change. */
function task_update(array $user, int $taskId, array $in): array
{
    $me = task_fresh_user($user);
    $task = $me === null ? null : task_find($me, $taskId);
    if ($task === null) {
        return task_fail('not_found');
    }
    if (!task_user_can_modify($me, $task)) {
        return task_fail('forbidden');
    }
    [$clean, $errors] = task_validate_fields($in, true);
    if ($errors) {
        return task_fail('invalid', $errors);
    }
    if ($clean) {
        $sets = [];
        $params = [];
        foreach ($clean as $col => $val) { // $col comes from task_validate_fields, never from input
            $sets[] = $col . ' = ?';
            $params[] = $val;
        }
        $params[] = $taskId;
        try {
            db_query('UPDATE tasks SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
        } catch (PDOException $e) {
            error_log('[tracker] update task: ' . $e->getMessage());
            return task_fail('failed', ['_form' => TASK_MSG_FAILED]);
        }
    }
    return ['ok' => true, 'errors' => [], 'task' => task_find($me, $taskId)];
}

/**
 * Move a task to a status and (optionally) a position in that column, renumbering both columns.
 * $position null = end of the column. Used by the status drop-down and by drag-and-drop.
 */
function task_set_status(array $user, int $taskId, mixed $status, mixed $position = null): array
{
    $me = task_fresh_user($user);
    $task = $me === null ? null : task_find($me, $taskId);
    if ($task === null) {
        return task_fail('not_found');
    }
    if (!task_user_can_modify($me, $task)) {
        return task_fail('forbidden');
    }
    if (!is_string($status) || !in_array($status, TASK_STATUSES, true)) {
        return task_fail('invalid', ['status' => 'Please choose a valid status.']);
    }
    $pos = null;
    if ($position !== null && $position !== '') {
        $pos = task_int($position);
        if ($pos === null || $pos < 0) {
            return task_fail('invalid', ['position' => 'Please send a valid position.']);
        }
    }
    $projectId = (int) $task['project_id'];
    $old = $task['status'];
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $others = db_query(
            'SELECT id, position FROM tasks WHERE project_id = ? AND status = ? AND id <> ? ORDER BY position ASC, id ASC',
            [$projectId, $status, $taskId])->fetchAll();
        $at = $pos === null ? count($others) : min($pos, count($others));
        array_splice($others, $at, 0, [['id' => $taskId, 'position' => -1]]);
        foreach ($others as $i => $row) {
            if ((int) $row['id'] === $taskId) {
                db_query('UPDATE tasks SET status = ?, position = ? WHERE id = ?', [$status, $i, $taskId]);
            } elseif ((int) $row['position'] !== $i) {
                db_query('UPDATE tasks SET position = ? WHERE id = ?', [$i, (int) $row['id']]);
            }
        }
        if ($old !== $status) { // close the gap in the column it left
            $left = db_query('SELECT id, position FROM tasks WHERE project_id = ? AND status = ? ORDER BY position ASC, id ASC',
                [$projectId, $old])->fetchAll();
            foreach ($left as $i => $row) {
                if ((int) $row['position'] !== $i) {
                    db_query('UPDATE tasks SET position = ? WHERE id = ?', [$i, (int) $row['id']]);
                }
            }
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[tracker] move task: ' . $e->getMessage());
        return task_fail('failed', ['_form' => "We couldn't move that task. It has been put back. Please try again."]);
    }
    return ['ok' => true, 'errors' => [], 'task' => task_find($me, $taskId)];
}

/**
 * Assign a task. Owner: to the owner or the project's client (or null to unassign).
 * Client: only to the owner, and only on tasks that are theirs to change.
 */
function task_assign(array $user, int $taskId, mixed $assigneeId): array
{
    $me = task_fresh_user($user);
    $task = $me === null ? null : task_find($me, $taskId);
    if ($task === null) {
        return task_fail('not_found');
    }
    if (!task_user_can_modify($me, $task)) {
        return task_fail('forbidden');
    }
    $target = null;
    if ($assigneeId !== null && $assigneeId !== '') {
        $target = task_int($assigneeId);
        $err = $target === null ? ['invalid', 'Please choose the owner or this project\'s client.']
            : task_assignee_error($me, (int) $task['project_client_id'], $target);
        if ($err !== null) {
            return task_fail($err[0], ['assignee_user_id' => $err[1]]);
        }
    } elseif ($me['role'] === 'client') {
        return task_fail('forbidden', ['assignee_user_id' => 'You can only hand a task back to KodeAura7.']);
    }
    $changed = ($task['assignee_user_id'] === null ? null : (int) $task['assignee_user_id']) !== $target;
    if ($changed) {
        try {
            db_query('UPDATE tasks SET assignee_user_id = ? WHERE id = ?', [$target, $taskId]);
        } catch (PDOException $e) {
            error_log('[tracker] assign task: ' . $e->getMessage());
            return task_fail('failed', ['_form' => TASK_MSG_FAILED]);
        }
    }
    $fresh = task_find($me, $taskId);
    if ($changed && $target !== null && $target !== (int) $me['id']) {
        task_notify('notify_task_assigned', $fresh, $me, $target);
    }
    return ['ok' => true, 'errors' => [], 'changed' => $changed, 'task' => $fresh];
}

// ---------------------------------------------------------------- detail and comments

/** Task page data: task, comments (oldest first) and what this user may do. Null if no access. */
function task_detail(array $user, int $taskId): ?array
{
    $me = task_fresh_user($user);
    $task = $me === null ? null : task_find($me, $taskId);
    if ($task === null) {
        return null;
    }
    $canModify = task_user_can_modify($me, $task);
    return [
        'task' => $task,
        'status_label' => TASK_STATUS_LABELS[$task['status']] ?? $task['status'],
        'comments' => comment_rows($taskId),
        'can_edit' => $canModify,
        'can_change_status' => $canModify,
        'can_assign' => $canModify,
        'assign_options' => $canModify ? task_assign_options($me, $task) : [],
        'can_comment' => true,
    ];
}

function comment_present(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'task_id' => (int) $row['task_id'],
        'user_id' => (int) $row['user_id'],
        'author_name' => $row['author_name'],
        'author_role' => $row['author_role'],
        'body' => $row['body'],                                   // raw text: insert with textContent
        'body_html' => nl2br(e($row['body']), false),             // already escaped: safe for innerHTML
        'created_at' => $row['created_at'],
    ];
}

function comment_rows(int $taskId): array
{
    $rows = db_query(
        'SELECT c.id, c.task_id, c.user_id, c.body, c.created_at, u.name AS author_name, u.role AS author_role
           FROM comments c JOIN users u ON u.id = c.user_id
          WHERE c.task_id = ? ORDER BY c.created_at ASC, c.id ASC', [$taskId])->fetchAll();
    return array_map('comment_present', $rows);
}

/** Comments on a task, oldest first. Null if the user cannot see the task. */
function comment_list(array $user, int $taskId): ?array
{
    $me = task_fresh_user($user);
    if ($me === null || task_find($me, $taskId) === null) {
        return null;
    }
    return comment_rows($taskId);
}

/** Add a comment (anyone who can see the task, including a client without create rights). */
function comment_add(array $user, int $taskId, mixed $body): array
{
    $me = task_fresh_user($user);
    $task = $me === null ? null : task_find($me, $taskId);
    if ($task === null) {
        return task_fail('not_found');
    }
    $text = is_string($body) ? trim($body) : '';
    if ($text === '') {
        return task_fail('invalid', ['body' => 'Please write something before posting.']);
    }
    if (admin_len($text) > COMMENT_MAX) {
        return task_fail('invalid', ['body' => 'Please keep the comment under 5000 characters.']);
    }
    try {
        db_query('INSERT INTO comments (task_id, user_id, body) VALUES (?, ?, ?)', [$taskId, (int) $me['id'], $text]);
        $id = (int) db()->lastInsertId();
    } catch (PDOException $e) {
        error_log('[tracker] add comment: ' . $e->getMessage());
        return task_fail('failed', ['_form' => TASK_MSG_FAILED]);
    }
    $comment = comment_present([
        'id' => $id, 'task_id' => $taskId, 'user_id' => (int) $me['id'], 'body' => $text,
        'author_name' => $me['name'], 'author_role' => $me['role'],
        'created_at' => db_query('SELECT created_at FROM comments WHERE id = ?', [$id])->fetchColumn(),
    ]);
    task_notify('notify_comment_added', $task, $me, $comment);
    return ['ok' => true, 'errors' => [], 'comment' => $comment];
}
