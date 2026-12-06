# Projects, tasks and comments - routes

Every route needs a signed-in user. Every POST needs the CSRF token (`_csrf` field, or `X-CSRF-Token` header for fetch).
A route under `/api/` (or any request with `Accept: application/json`) answers JSON; the same handler without `/api/`
renders a page (GET) or flashes a message and redirects (POST). JSON bodies may be sent as `application/json` or as a form.

Replies: `{ok:true, ...}` or `{ok:false, error:"message", errors:{field:"message"}}` with status
401 (signed out), 403 (not allowed), 404 (missing or not yours), 419 (bad CSRF token), 422 (invalid input), 500.

| Route | What it does |
|---|---|
| `GET /api/projects` | `projects[]` - owner: all, client: only their own. Each has `task_count`, `done_count`. |
| `GET /api/projects/{id}/board` | `project`, `columns{todo,in_progress,waiting_on_client,done}` each `{label,tasks[]}` in card order, `can_create_tasks`. Cards have `can_move`. |
| `POST /api/projects/{id}/tasks` | Create: `title` (req, max 150), `description`, `due_date` (YYYY-MM-DD), `status`, `assignee_user_id`. Client needs `can_create_tasks=1`. |
| `GET /api/tasks/{id}` | `task`, `comments[]` (oldest first), `can_edit`, `can_assign`, `can_change_status`, `assign_options[]`. |
| `POST /api/tasks/{id}` | Edit `title`, `description`, `due_date` (only keys sent change). |
| `POST /api/tasks/{id}/status` | Drag-and-drop and drop-down: `status`, optional `position` (0-based in the target column; default end). Both columns are renumbered. |
| `POST /api/tasks/{id}/assign` | `assignee_user_id`. Owner: owner or the project's client (empty = unassign). Client: only the owner. |
| `GET /api/tasks/{id}/comments` | `comments[]`, oldest first. |
| `POST /api/tasks/{id}/comments` | `body` (required, max 5000). Returns `comment` with `body` (raw: use textContent) and `body_html` (escaped, newlines as `<br>`). |

Rules worth knowing: a client may edit, move or hand back only tasks that are assigned to them or that they created; any
client of the project may comment. Deactivated users get 401 on their next request.

Email hooks: after a successful assign / comment the code calls `notify_task_assigned($task, $actor, $recipientId)` and
`notify_comment_added($task, $actor, $comment)` if those functions exist (the mail layer defines them). A mail failure never blocks the action.

Tests: `php tests/tasks_test.php` (also `tests/run.php`, `tests/admin_test.php`).
