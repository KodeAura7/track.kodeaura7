<?php
declare(strict_types=1);

/**
 * Owner admin logic: clients and projects. No HTTP in here, so it can be tested without a server.
 * Every function returns ['ok' => bool, 'errors' => [field => message], ...]; messages are from docs/COPY.md
 * section 8. The '_form' key holds an error that belongs to the whole form.
 * Callers must already have passed require_owner().
 */

const ADMIN_PASSWORD_MIN = 8;
const ADMIN_PASSWORD_MAX = 72; // bcrypt ignores everything after 72 bytes, so refuse longer ones
const PROJECT_STATUSES = ['active', 'on_hold', 'completed', 'archived'];

function admin_len(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

/** Form value as a string; arrays and other odd types (name[]=x) count as empty. */
function admin_str(mixed $v): string
{
    return is_string($v) ? $v : '';
}

function admin_fail(array $errors, array $extra = []): array
{
    return ['ok' => false, 'errors' => $errors] + $extra;
}

function admin_password_errors(string $password): array
{
    if (strlen($password) < ADMIN_PASSWORD_MIN) {
        return ['password' => 'The password needs at least 8 characters.'];
    }
    if (strlen($password) > ADMIN_PASSWORD_MAX) {
        return ['password' => 'Please keep the password under 72 characters.'];
    }
    return [];
}

/** Trim and check name / company / email. Returns [cleanValues, errors]. */
function admin_validate_client(array $in, ?int $ignoreId): array
{
    $name = trim(admin_str($in['name'] ?? ''));
    $company = trim(admin_str($in['company'] ?? ''));
    $email = strtolower(trim(admin_str($in['email'] ?? '')));
    $errors = [];

    if ($name === '') {
        $errors['name'] = 'Please enter a name.';
    } elseif (admin_len($name) > 150) {
        $errors['name'] = 'Please keep the name under 150 characters.';
    }
    if (admin_len($company) > 150) {
        $errors['company'] = 'Please keep the company under 150 characters.';
    }
    if ($email === '' || strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Please enter a valid email.';
    } else {
        $taken = db_query('SELECT 1 FROM users WHERE email = ? AND id <> ?', [$email, $ignoreId ?? 0])->fetchColumn();
        if ($taken !== false) {
            $errors['email'] = 'That email is already in use. Please use a different one.';
        }
    }
    return [['name' => $name, 'company' => $company === '' ? null : $company, 'email' => $email], $errors];
}

function admin_is_duplicate_key(PDOException $e): bool
{
    return (string) $e->getCode() === '23000';
}

function admin_find_client(int $id): ?array
{
    $row = db_query(
        "SELECT id, name, company, email, is_active, can_create_tasks, created_at
           FROM users WHERE id = ? AND role = 'client'", [$id])->fetch();
    return $row ?: null;
}

function admin_list_clients(): array
{
    return db_query(
        "SELECT u.id, u.name, u.company, u.email, u.is_active, u.can_create_tasks, u.created_at,
                (SELECT COUNT(*) FROM projects p WHERE p.client_id = u.id) AS project_count
           FROM users u WHERE u.role = 'client' ORDER BY u.is_active DESC, u.name ASC, u.id ASC")->fetchAll();
}

function admin_create_client(array $in): array
{
    [$clean, $errors] = admin_validate_client($in, null);
    $password = admin_str($in['password'] ?? '');
    $errors += admin_password_errors($password);
    if ($errors) {
        return admin_fail($errors);
    }
    try {
        db_query(
            "INSERT INTO users (role, name, company, email, password_hash, is_active, can_create_tasks)
             VALUES ('client', ?, ?, ?, ?, 1, 0)",
            [$clean['name'], $clean['company'], $clean['email'], password_hash($password, PASSWORD_DEFAULT)]);
    } catch (PDOException $e) {
        if (admin_is_duplicate_key($e)) { // two submits racing past the check above
            return admin_fail(['email' => 'That email is already in use. Please use a different one.']);
        }
        error_log('[tracker] create client: ' . $e->getMessage());
        return admin_fail(['_form' => "We couldn't add the client. Please try again."]);
    }
    return ['ok' => true, 'errors' => [], 'id' => (int) db()->lastInsertId(), 'client' => $clean];
}

/** Edit name, company and email. Returns null when the client does not exist. */
function admin_update_client(int $id, array $in): ?array
{
    if (admin_find_client($id) === null) {
        return null;
    }
    [$clean, $errors] = admin_validate_client($in, $id);
    if ($errors) {
        return admin_fail($errors);
    }
    try {
        db_query("UPDATE users SET name = ?, company = ?, email = ? WHERE id = ? AND role = 'client'",
            [$clean['name'], $clean['company'], $clean['email'], $id]);
    } catch (PDOException $e) {
        if (admin_is_duplicate_key($e)) {
            return admin_fail(['email' => 'That email is already in use. Please use a different one.']);
        }
        error_log('[tracker] update client: ' . $e->getMessage());
        return admin_fail(['_form' => 'We couldn\'t save your changes. Please try again.']);
    }
    return ['ok' => true, 'errors' => [], 'client' => admin_find_client($id)];
}

/** Owner types a new password. The old hash is overwritten, so the old password stops working at once. */
function admin_reset_client_password(int $id, string $password): ?array
{
    $client = admin_find_client($id);
    if ($client === null) {
        return null;
    }
    $errors = admin_password_errors($password);
    if ($errors) {
        return admin_fail($errors, ['client' => $client]);
    }
    try {
        db_query("UPDATE users SET password_hash = ? WHERE id = ? AND role = 'client'",
            [password_hash($password, PASSWORD_DEFAULT), $id]);
        // A reset also lifts any sign-in lock the client has hit.
        db_query('DELETE FROM login_attempts WHERE email = ?', [$client['email']]);
    } catch (PDOException $e) {
        error_log('[tracker] reset password: ' . $e->getMessage());
        return admin_fail(['_form' => "We couldn't change the password. Please try again."], ['client' => $client]);
    }
    return ['ok' => true, 'errors' => [], 'client' => $client];
}

/**
 * Deactivate or reactivate. $actingOwnerId stops the owner switching off their own login
 * (the owner row is never a "client", so it is matched separately).
 */
function admin_set_client_active(int $id, bool $active, int $actingOwnerId): ?array
{
    if ($id === $actingOwnerId) {
        return admin_fail(['_form' => "You can't deactivate your own account."]);
    }
    $client = admin_find_client($id);
    if ($client === null) {
        return null;
    }
    try {
        db_query("UPDATE users SET is_active = ? WHERE id = ? AND role = 'client'", [$active ? 1 : 0, $id]);
    } catch (PDOException $e) {
        error_log('[tracker] set active: ' . $e->getMessage());
        return admin_fail(['_form' => "We couldn't deactivate this client. Please try again."], ['client' => $client]);
    }
    return ['ok' => true, 'errors' => [], 'client' => $client];
}

function admin_set_can_create_tasks(int $id, bool $allowed): ?array
{
    $client = admin_find_client($id);
    if ($client === null) {
        return null;
    }
    try {
        db_query("UPDATE users SET can_create_tasks = ? WHERE id = ? AND role = 'client'", [$allowed ? 1 : 0, $id]);
    } catch (PDOException $e) {
        error_log('[tracker] set can_create_tasks: ' . $e->getMessage());
        return admin_fail(['_form' => "We couldn't save your changes. Please try again."], ['client' => $client]);
    }
    return ['ok' => true, 'errors' => [], 'client' => $client];
}

// ---------------------------------------------------------------- projects

/** Returns [cleanValues, errors]. A missing status counts as 'active'. */
function admin_validate_project(array $in): array
{
    $name = trim(admin_str($in['name'] ?? ''));
    $description = trim(admin_str($in['description'] ?? ''));
    $clientId = $in['client_id'] ?? '';
    $status = admin_str($in['status'] ?? 'active');
    $errors = [];

    if ($name === '') {
        $errors['name'] = 'Please enter a project name.';
    } elseif (admin_len($name) > 190) {
        $errors['name'] = 'Please keep the project name under 190 characters.';
    }
    if (admin_len($description) > 5000) {
        $errors['description'] = 'Please keep the description under 5000 characters.';
    }
    $clientId = (is_string($clientId) && ctype_digit($clientId)) || is_int($clientId) ? (int) $clientId : 0;
    if ($clientId <= 0 || admin_find_client($clientId) === null) {
        $errors['client_id'] = 'Please choose a client for this project.';
    }
    if (!in_array($status, PROJECT_STATUSES, true)) {
        $errors['status'] = 'Please choose a valid status.';
    }
    return [[
        'name' => $name,
        'description' => $description === '' ? null : $description,
        'client_id' => $clientId,
        'status' => $status,
    ], $errors];
}

function admin_find_project(int $id): ?array
{
    $row = db_query(
        'SELECT p.id, p.client_id, p.name, p.description, p.status, p.created_at, u.name AS client_name
           FROM projects p JOIN users u ON u.id = p.client_id WHERE p.id = ?', [$id])->fetch();
    return $row ?: null;
}

/** Every project with its client and task count. Owner only; clients get their own list elsewhere. */
function admin_list_projects(): array
{
    return db_query(
        'SELECT p.id, p.client_id, p.name, p.description, p.status, p.created_at,
                u.name AS client_name, u.company AS client_company,
                (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id) AS task_count
           FROM projects p JOIN users u ON u.id = p.client_id
          ORDER BY p.created_at DESC, p.id DESC')->fetchAll();
}

function admin_create_project(array $in): array
{
    [$clean, $errors] = admin_validate_project($in);
    if ($errors) {
        return admin_fail($errors);
    }
    try {
        db_query('INSERT INTO projects (client_id, name, description, status) VALUES (?, ?, ?, ?)',
            [$clean['client_id'], $clean['name'], $clean['description'], $clean['status']]);
    } catch (PDOException $e) {
        error_log('[tracker] create project: ' . $e->getMessage());
        return admin_fail(['_form' => "We couldn't save your changes. Please try again."]);
    }
    $client = admin_find_client($clean['client_id']);
    return ['ok' => true, 'errors' => [], 'id' => (int) db()->lastInsertId(), 'client' => $client];
}

/**
 * Edit a project. If it is moved to a different client, tasks still assigned to the old client are
 * unassigned so no task points at someone outside the project. Returns null when not found.
 */
function admin_update_project(int $id, array $in): ?array
{
    $existing = admin_find_project($id);
    if ($existing === null) {
        return null;
    }
    $in['status'] ??= $existing['status']; // an edit that omits status keeps it
    [$clean, $errors] = admin_validate_project($in);
    if ($errors) {
        return admin_fail($errors);
    }
    $pdo = db();
    try {
        $pdo->beginTransaction();
        db_query('UPDATE projects SET client_id = ?, name = ?, description = ?, status = ? WHERE id = ?',
            [$clean['client_id'], $clean['name'], $clean['description'], $clean['status'], $id]);
        if ((int) $existing['client_id'] !== $clean['client_id']) {
            db_query('UPDATE tasks SET assignee_user_id = NULL WHERE project_id = ? AND assignee_user_id = ?',
                [$id, (int) $existing['client_id']]);
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[tracker] update project: ' . $e->getMessage());
        return admin_fail(['_form' => "We couldn't save your changes. Please try again."]);
    }
    return ['ok' => true, 'errors' => [], 'client' => admin_find_client($clean['client_id'])];
}
