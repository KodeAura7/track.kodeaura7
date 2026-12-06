<?php
declare(strict_types=1);

// Owner-only admin area. Each handler calls require_owner() first; CSRF for every POST is
// checked once in handle_request(). Views (app/views/admin/*) are built in the Frontend phase and
// receive: errors (field => message), old (submitted values), notice, flash_error.

function admin_client_name_msg(string $template, array $client): string
{
    return str_replace('{client_name}', (string) $client['name'], $template);
}

function admin_clients_index(): void
{
    require_owner();
    render('admin/clients', ['clients' => admin_list_clients()] + flash_pull());
}

function admin_clients_new(): void
{
    require_owner();
    render('admin/client_form', ['client' => null, 'errors' => [], 'old' => []] + flash_pull());
}

function admin_clients_create(): void
{
    require_owner();
    $result = admin_create_client($_POST);
    if (!$result['ok']) {
        $old = $_POST;
        unset($old['password']); // never echo a password back
        render('admin/client_form', ['client' => null, 'errors' => $result['errors'], 'old' => $old] + flash_pull(), 422);
        return;
    }
    flash_set('notice', admin_client_name_msg(
        'Client added. {client_name} can now sign in with the email and password you set.', $result['client']));
    redirect('/admin/clients');
}

function admin_clients_edit(int $id): void
{
    require_owner();
    $client = admin_find_client($id) ?? render_error(404);
    render('admin/client_form', ['client' => $client, 'errors' => [], 'old' => $client] + flash_pull());
}

function admin_clients_update(int $id): void
{
    require_owner();
    $result = admin_update_client($id, $_POST);
    if ($result === null) {
        render_error(404);
    }
    if (!$result['ok']) {
        render('admin/client_form', [
            'client' => admin_find_client($id), 'errors' => $result['errors'], 'old' => $_POST,
        ] + flash_pull(), 422);
        return;
    }
    flash_set('notice', 'Client details saved.');
    redirect('/admin/clients');
}

function admin_clients_password(int $id): void
{
    require_owner();
    $result = admin_reset_client_password($id, admin_str($_POST['password'] ?? ''));
    if ($result === null) {
        render_error(404);
    }
    if (!$result['ok']) {
        flash_set('error', reset($result['errors']));
        redirect('/admin/clients/' . $id . '/edit');
    }
    flash_set('notice', admin_client_name_msg(
        'Password changed. Please share the new password with {client_name}.', $result['client']));
    redirect('/admin/clients');
}

function admin_clients_deactivate(int $id): void
{
    admin_clients_set_active($id, false);
}

function admin_clients_reactivate(int $id): void
{
    admin_clients_set_active($id, true);
}

function admin_clients_set_active(int $id, bool $active): void
{
    $owner = require_owner();
    $result = admin_set_client_active($id, $active, (int) $owner['id']);
    if ($result === null) {
        render_error(404);
    }
    if (!$result['ok']) {
        flash_set('error', reset($result['errors']));
        redirect('/admin/clients');
    }
    flash_set('notice', admin_client_name_msg(
        $active ? '{client_name} can sign in again.' : '{client_name} has been deactivated.', $result['client']));
    redirect('/admin/clients');
}

function admin_clients_can_create(int $id): void
{
    require_owner();
    $allowed = ($_POST['can_create_tasks'] ?? '') === '1';
    $result = admin_set_can_create_tasks($id, $allowed);
    if ($result === null) {
        render_error(404);
    }
    if (!$result['ok']) {
        flash_set('error', reset($result['errors']));
        redirect('/admin/clients');
    }
    flash_set('notice', admin_client_name_msg(
        $allowed ? '{client_name} can now create tasks.' : '{client_name} can no longer create tasks.',
        $result['client']));
    redirect('/admin/clients');
}

function admin_projects_index(): void
{
    require_owner();
    render('admin/projects', ['projects' => admin_list_projects()] + flash_pull());
}

function admin_projects_new(): void
{
    require_owner();
    render('admin/project_form', [
        'project' => null, 'clients' => admin_list_clients(), 'errors' => [],
        'old' => ['client_id' => $_GET['client_id'] ?? '', 'status' => 'active'],
    ] + flash_pull());
}

function admin_projects_create(): void
{
    require_owner();
    $result = admin_create_project($_POST);
    if (!$result['ok']) {
        render('admin/project_form', [
            'project' => null, 'clients' => admin_list_clients(), 'errors' => $result['errors'], 'old' => $_POST,
        ] + flash_pull(), 422);
        return;
    }
    flash_set('notice', admin_client_name_msg('Project created and linked to {client_name}.', $result['client']));
    redirect('/admin/projects');
}

function admin_projects_edit(int $id): void
{
    require_owner();
    $project = admin_find_project($id) ?? render_error(404);
    render('admin/project_form', [
        'project' => $project, 'clients' => admin_list_clients(), 'errors' => [], 'old' => $project,
    ] + flash_pull());
}

function admin_projects_update(int $id): void
{
    require_owner();
    $result = admin_update_project($id, $_POST);
    if ($result === null) {
        render_error(404);
    }
    if (!$result['ok']) {
        render('admin/project_form', [
            'project' => admin_find_project($id), 'clients' => admin_list_clients(),
            'errors' => $result['errors'], 'old' => $_POST,
        ] + flash_pull(), 422);
        return;
    }
    flash_set('notice', 'Project saved.');
    redirect('/admin/projects');
}
