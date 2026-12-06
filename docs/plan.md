# Plan - Client Project Tracker

## Stack
PHP 8.1+ (PDO, no framework), MySQL/MariaDB, vanilla JS + one CSS file, SMTP mail. Nothing to install on the server beyond uploading files and importing `sql/schema.sql`. Node is not used.

## How the pieces fit
Browser -> `public/index.php` (front controller) -> route table -> controller -> access check (`app/lib/access.php`) -> PDO -> view template. Details in `ARCHITECTURE.md`.

## Data
`users` (owner + clients, one login per client) -> `projects` (belong to a client) -> `tasks` (belong to a project, assigned to owner or that client) -> `comments`. `email_log` records notification attempts. See `sql/schema.sql`.

## Setup steps (for launch)
1. Create subdomain `track.kodeaura7.in` with document root `tracker/public`; enable SSL.
2. Create MySQL database and user in hPanel; import `sql/schema.sql`.
3. Copy `app/config.sample.php` to `app/config.php`, fill DB, SMTP, base URL.
4. `php scripts/create_owner.php "Name" email 'password'` (via SSH), or run it locally against the remote DB.

## Visual style
White background, one accent colour taken from the owner's logo (to be supplied/confirmed), logo at top, Trello-style board columns, mobile-first responsive CSS using CSS variables in `public/assets/css/app.css`.

## Phases
- Setup and design (this): structure, schema, docs.
- Backend: lib, auth, CSRF, access, controllers, mail.
- Frontend: views, board with drag-and-drop, list view, responsive CSS.
- Launch preparation: hosting, DB, SSL, config, owner account.
- Testing: full flow with one test client, cross-client access attempts.

## Open items
- Logo file and accent colour needed from the owner.
- PHP is not installed on this Mac, so code has not been executed locally; test on Hostinger or install PHP (`brew install php`) and MySQL.
