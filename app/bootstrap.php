<?php
declare(strict_types=1);

// Loads libraries and handles one request. Kept out of public/ so it can be tested.
foreach (['config', 'db', 'session', 'view', 'csrf', 'router', 'ratelimit', 'auth', 'access', 'flash', 'admin', 'tasks', 'Mailer'] as $lib) {
    require_once APP_ROOT . '/lib/' . $lib . '.php';
}
require_once APP_ROOT . '/controllers/AuthController.php';
require_once APP_ROOT . '/controllers/AdminController.php';
require_once APP_ROOT . '/controllers/TaskController.php';

function app_routes(): array
{
    return [
        'GET /'        => 'home_redirect',
        'GET /login'   => 'auth_login_form',
        'POST /login'  => 'auth_login_submit',
        'POST /logout' => 'auth_logout',

        // Owner admin area (every handler starts with require_owner(); CSRF is checked for all POSTs).
        'GET /admin/clients'                       => 'admin_clients_index',
        'GET /admin/clients/new'                   => 'admin_clients_new',
        'POST /admin/clients'                      => 'admin_clients_create',
        'GET /admin/clients/(\d+)/edit'            => 'admin_clients_edit',
        'POST /admin/clients/(\d+)'                => 'admin_clients_update',
        'POST /admin/clients/(\d+)/password'       => 'admin_clients_password',
        'POST /admin/clients/(\d+)/deactivate'     => 'admin_clients_deactivate',
        'POST /admin/clients/(\d+)/reactivate'     => 'admin_clients_reactivate',
        'POST /admin/clients/(\d+)/can-create'     => 'admin_clients_can_create',
        'GET /admin/projects'                      => 'admin_projects_index',
        'GET /admin/projects/new'                  => 'admin_projects_new',
        'POST /admin/projects'                     => 'admin_projects_create',
        'GET /admin/projects/(\d+)/edit'           => 'admin_projects_edit',
        'POST /admin/projects/(\d+)'               => 'admin_projects_update',

        // Projects, board, tasks, comments. Each handler serves both pages and JSON (/api/... = JSON).
        'GET /projects'                            => 'projects_index',
        'GET /api/projects'                        => 'projects_index',
        'GET /projects/(\d+)'                      => 'projects_board',
        'GET /api/projects/(\d+)/board'            => 'projects_board',
        'POST /projects/(\d+)/tasks'               => 'tasks_create',
        'POST /api/projects/(\d+)/tasks'           => 'tasks_create',
        'GET /tasks/(\d+)'                         => 'tasks_show',
        'GET /api/tasks/(\d+)'                     => 'tasks_show',
        'POST /tasks/(\d+)'                        => 'tasks_update',
        'POST /api/tasks/(\d+)'                    => 'tasks_update',
        'POST /tasks/(\d+)/status'                 => 'tasks_status',
        'POST /api/tasks/(\d+)/status'             => 'tasks_status',
        'POST /tasks/(\d+)/assign'                 => 'tasks_assign',
        'POST /api/tasks/(\d+)/assign'             => 'tasks_assign',
        'GET /api/tasks/(\d+)/comments'            => 'comments_index',
        'POST /tasks/(\d+)/comments'               => 'comments_create',
        'POST /api/tasks/(\d+)/comments'           => 'comments_create',
    ];
}

function send_security_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; form-action 'self'");
    header('Cache-Control: no-store');
    if (!config('debug', false)) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

function handle_request(): void
{
    send_security_headers();
    start_secure_session();

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'HEAD'], true) && !csrf_valid(csrf_submitted())) {
        render_error(419);
    }
    $route = match_route(app_routes(), $method === 'HEAD' ? 'GET' : $method, $_SERVER['REQUEST_URI'] ?? '/');
    if ($route === null) {
        render_error(404);
    }
    [$handler, $params] = $route;
    $handler(...$params);
}
