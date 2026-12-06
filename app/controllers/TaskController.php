<?php
declare(strict_types=1);

// Projects, board, tasks and comments. Every handler starts with require_login(); CSRF for every POST is
// checked once in handle_request(); all data rules live in app/lib/tasks.php.
//
// Each handler serves both the HTML page flow and the JSON endpoints (/api/... paths, or Accept:
// application/json). JSON replies are {ok: true, ...} or {ok: false, error: "message", errors: {field: msg}}
// with status 401/403/404/422/500. The board's fetch() calls send the CSRF token in X-CSRF-Token.
// Views (app/views/projects/*, app/views/tasks/*) are built in the Frontend phase and receive:
// user, plus the data named in each handler, plus notice / flash_error.

const TASK_HTTP_STATUS = ['not_found' => 404, 'forbidden' => 403, 'invalid' => 422, 'failed' => 500];

/** First error message of a failed result. */
function task_error_message(array $result): string
{
    if ($result['code'] === 'not_found') {
        return "We can't find that page, or you don't have access to it.";
    }
    return (string) (reset($result['errors']) ?: TASK_MSG_FORBIDDEN);
}

/**
 * Answer a failed result. JSON: status + messages. HTML: 404 page for not_found, otherwise a flash
 * message and a redirect back to $backUrl.
 */
function task_respond_failure(array $result, string $backUrl): never
{
    $status = TASK_HTTP_STATUS[$result['code']] ?? 500;
    if (wants_json()) {
        json_out(['ok' => false, 'error' => task_error_message($result), 'errors' => (object) $result['errors']], $status);
    }
    if ($result['code'] === 'not_found') {
        render_error(404);
    }
    flash_set('error', task_error_message($result));
    redirect($backUrl);
}

/** Answer a successful result: JSON data, or flash + redirect. */
function task_respond_success(array $json, string $notice, string $redirectTo, int $status = 200): never
{
    if (wants_json()) {
        json_out(['ok' => true] + $json, $status);
    }
    flash_set('notice', $notice);
    redirect($redirectTo);
}

function projects_index(): void
{
    $user = require_login();
    $projects = task_projects_for_user($user);
    if (wants_json()) {
        json_out(['ok' => true, 'projects' => $projects]);
    }
    render('projects/index', ['user' => $user, 'projects' => $projects] + flash_pull());
}

function projects_board(int $id): void
{
    $user = require_login();
    $board = task_board($user, $id);
    if ($board === null) {
        task_respond_failure(task_fail('not_found'), '/projects');
    }
    if (wants_json()) {
        json_out(['ok' => true] + $board);
    }
    $assignees = $board['can_create_tasks'] ? task_new_assignees(task_fresh_user($user), $board['project']) : [];
    render('projects/board', [
        'user' => $user, 'board' => $board, 'statuses' => TASK_STATUS_LABELS, 'assignees' => $assignees,
        'view' => ($_GET['view'] ?? '') === 'list' ? 'list' : 'board',
    ] + flash_pull());
}

function tasks_create(int $projectId): void
{
    $user = require_login();
    $r = task_create($user, $projectId, request_input());
    if (!$r['ok']) {
        task_respond_failure($r, '/projects/' . $projectId);
    }
    task_respond_success(['task' => $r['task']], 'Task added.', '/tasks/' . $r['id'], 201);
}

function tasks_show(int $id): void
{
    $user = require_login();
    $detail = task_detail($user, $id);
    if ($detail === null) {
        task_respond_failure(task_fail('not_found'), '/projects');
    }
    if (wants_json()) {
        json_out(['ok' => true] + $detail);
    }
    render('tasks/show', ['user' => $user, 'statuses' => TASK_STATUS_LABELS] + $detail + flash_pull());
}

function tasks_update(int $id): void
{
    $user = require_login();
    $r = task_update($user, $id, request_input());
    if (!$r['ok']) {
        task_respond_failure($r, '/tasks/' . $id);
    }
    task_respond_success(['task' => $r['task']], 'Changes saved.', '/tasks/' . $id);
}

function tasks_status(int $id): void
{
    $user = require_login();
    $in = request_input();
    $r = task_set_status($user, $id, $in['status'] ?? null, $in['position'] ?? null);
    if (!$r['ok']) {
        task_respond_failure($r, '/tasks/' . $id);
    }
    $label = TASK_STATUS_LABELS[$r['task']['status']];
    task_respond_success(['task' => $r['task']], 'Moved to ' . $label . '.', '/tasks/' . $id);
}

function tasks_assign(int $id): void
{
    $user = require_login();
    $r = task_assign($user, $id, request_input()['assignee_user_id'] ?? null);
    if (!$r['ok']) {
        task_respond_failure($r, '/tasks/' . $id);
    }
    $name = $r['task']['assignee_name'];
    if ($user['role'] === 'client') {
        $notice = "Handed back to KodeAura7. We've let them know by email.";
    } else {
        $notice = $name === null ? 'Changes saved.' : 'Assigned to ' . $name . ". We've let them know by email.";
    }
    task_respond_success(['task' => $r['task'], 'changed' => $r['changed']], $notice, '/tasks/' . $id);
}

function comments_index(int $taskId): void
{
    $user = require_login();
    $comments = comment_list($user, $taskId);
    if ($comments === null) {
        task_respond_failure(task_fail('not_found'), '/projects');
    }
    json_out(['ok' => true, 'comments' => $comments]);
}

function comments_create(int $taskId): void
{
    $user = require_login();
    $r = comment_add($user, $taskId, request_input()['body'] ?? null);
    if (!$r['ok']) {
        task_respond_failure($r, '/tasks/' . $taskId);
    }
    task_respond_success(['comment' => $r['comment']], 'Comment posted.', '/tasks/' . $taskId, 201);
}
