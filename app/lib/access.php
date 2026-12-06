<?php
declare(strict_types=1);

/** Owner: every project. Client: only projects whose client_id is their own user id. */
function can_access_project(?array $user, int $projectId): bool
{
    if ($user === null || (int) ($user['is_active'] ?? 0) !== 1) {
        return false;
    }
    if ($user['role'] === 'owner') {
        return db_query('SELECT 1 FROM projects WHERE id = ?', [$projectId])->fetchColumn() !== false;
    }
    if ($user['role'] !== 'client') {
        return false;
    }
    return db_query('SELECT 1 FROM projects WHERE id = ? AND client_id = ?',
        [$projectId, (int) $user['id']])->fetchColumn() !== false;
}

/** Guard for controllers: a denied or missing project gives the same 404 page. */
function require_project_access(array $user, int $projectId): void
{
    if (!can_access_project($user, $projectId)) {
        render_error(404);
    }
}
