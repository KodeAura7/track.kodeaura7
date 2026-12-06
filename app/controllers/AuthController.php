<?php
declare(strict_types=1);

function auth_login_form(): void
{
    if (current_user() !== null) {
        redirect('/projects');
    }
    $notice = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    render('login', ['error' => null, 'email' => '', 'notice' => $notice]);
}

function auth_login_submit(): void
{
    $email = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if ($email === '') {
        render('login', ['error' => 'Please enter your email.', 'email' => '', 'notice' => null], 422);
        return;
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
        render('login', ['error' => "That email doesn't look right. Please check it.", 'email' => $email, 'notice' => null], 422);
        return;
    }
    if ($password === '' || strlen($password) > 1024) {
        render('login', ['error' => 'Please enter your password.', 'email' => $email, 'notice' => null], 422);
        return;
    }

    $result = attempt_login($email, $password, client_ip());
    if ($result['ok']) {
        login_user($result['user']);
        redirect('/projects');
    }
    $messages = [
        'blocked'     => ['Too many tries. Please wait a few minutes and try again.', 429],
        'deactivated' => ['This account has been switched off. Please contact KodeAura7 to get access again.', 403],
        'invalid'     => ['The email or password is not correct. Please try again.', 401],
    ];
    [$msg, $status] = $messages[$result['reason']];
    render('login', ['error' => $msg, 'email' => $email, 'notice' => null], $status);
}

function auth_logout(): void
{
    destroy_session();
    // Fresh session only to carry the "signed out" notice.
    start_secure_session();
    session_regenerate_id(true);
    $_SESSION['flash'] = 'You have been signed out.';
    redirect('/login');
}

function home_redirect(): void
{
    redirect(current_user() !== null ? '/projects' : '/login');
}
