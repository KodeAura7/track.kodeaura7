# Client Project Tracker - Architecture

Plain PHP 8 + MySQL, no framework, no build step. Runs on Hostinger shared/Cloud hosting at `track.kodeaura7.in`.

## Folder layout

```
tracker/
  public/            web root (the subdomain points here)
    index.php        front controller
    .htaccess        HTTPS redirect + route everything to index.php
    assets/{css,js,img}
  app/
    config.sample.php  copy to config.php (git-ignored, holds secrets)
    lib/             helpers: db, auth, csrf, access, mail, view
    controllers/     one file per area: auth, projects, tasks, comments, admin
    views/           PHP templates (layout + pages)
  sql/schema.sql     tables; run once in phpMyAdmin
  scripts/create_owner.php   CLI: creates the single owner account
  docs/
```
Only `public/` is web-accessible; `app/`, `sql/` and `scripts/` sit above the web root so config and code are never served.

## Front controller and routing

`.htaccess` sends any URL that is not a real file to `public/index.php`. It loads config, starts the session, then matches `METHOD + path` against a small route table (array of regex => `[Controller, method]`), e.g. `GET /projects/(\d+)` -> `ProjectController::show`. Unmatched routes return 404. Controllers read input, call access checks, run PDO queries (prepared statements only) and render a view, or return JSON for board drag-and-drop.

## Session-based login

- Owner creates users; there is no sign-up or email reset (owner resets passwords).
- Login looks up the email, requires `is_active = 1`, checks `password_verify`, then `session_regenerate_id(true)` and stores `user_id`, `role`.
- Passwords are hashed with `password_hash(PASSWORD_DEFAULT)`; rehash on login if needed.
- Session cookie: `HttpOnly`, `Secure`, `SameSite=Lax`; logout destroys the session. Every request reloads the user row, so deactivating a client takes effect immediately.
- Basic login throttling (failed-attempt delay per session/IP) added in the Backend phase.

## CSRF protection

A random token is stored in the session and embedded in every form (hidden field) and sent as an `X-CSRF-Token` header by the board's fetch calls. Every non-GET request is rejected with 403 unless the token matches (`hash_equals`). Output is escaped with `htmlspecialchars` to prevent XSS.

## Access checks

One place decides everything (`app/lib/access.php`), called by every controller before touching data:

- **Owner:** may see and change everything.
- **Client:** may only touch rows linked to their own `users.id`:
  - project: `projects.client_id = :me`
  - task: via its project, `JOIN projects ... WHERE projects.client_id = :me`
  - comment: via its task, then its project
- Lookups for clients always include the client id in the SQL `WHERE`, so another client's project/task id simply returns "not found" (404/403), never data.
- Clients may create tasks only if `users.can_create_tasks = 1` (checked server-side on every create).
- Assignment rules: a task can only be assigned to the owner or to the project's own client. A client may reassign only to the owner.
- Admin pages (clients, projects, permissions) require `role = owner`.

## Email

Sent by SMTP (Hostinger mailbox, settings in config) on task assignment and new comment, to the person concerned (not the actor). Every attempt is logged in `email_log`; a mail failure never blocks the user's action.

`app/lib/Mailer.php` is a small built-in SMTP client (plain text, SSL/STARTTLS, AUTH LOGIN) rather than vendored PHPMailer: only two plain-text emails are needed, so there is nothing to vendor or update and no Composer on the host. Setting `mail_mode` to `log` (or leaving it out) writes each email to `storage/mail.log` instead of sending; use it in development. Emails go to the other party only, never to the person who made the change or to a deactivated user. Test: `php tests/mailer_test.php`.

## Node.js

**Not needed.** Everything runs on PHP and MySQL, which Hostinger supports natively. The board's drag-and-drop uses a small vanilla JS file served as a static asset; no Node runtime or build tooling on the server. (The Node/React code elsewhere in this repo is the separate marketing website.)
