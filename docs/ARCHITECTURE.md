# Client Project Tracker - Architecture

Node.js (Express) + MySQL. Server-rendered pages (EJS) with a little vanilla JS for the board. No build step.
Runs on Hostinger Cloud as a Node.js web app at `track.kodeaura7.in` (staging: `track-staging.kodeaura7.in`).
(Version 1 was PHP; it is kept in the git history before the `node-rewrite` merge.)

## Layout
```
server.js            starts the app: checks settings, MySQL session store, listens on PORT
src/app.js           Express app: security headers, sessions, CSRF, all routes
src/lib/
  config.js          settings from environment variables / .env
  db.js              mysql2 pool, prepared statements, transactions
  auth.js            bcrypt, login attempts + rate limit, session user loading
  access.js          can this user see this project?
  tasks.js           projects, board, tasks, status moves, assigning, comments (no HTTP)
  admin.js           clients and projects (owner area, no HTTP)
  mailer.js          email via SMTP (nodemailer), or a log file in development
  util.js            small helpers (dates, validation, initials)
views/               EJS templates (layout, login, projects, tasks, admin/*)
public/assets/       css, js, img (served at /assets)
sql/schema.sql       tables; run once in phpMyAdmin
scripts/create-owner.js   creates the single owner login
tests/e2e.test.js    end-to-end tests against a private MySQL
design/              static design mock-ups (reference only)
```

## Requests
- `/assets/*` static files. Every other request goes through: security headers -> body parsing -> session -> CSRF check -> route.
- Each page route has a JSON twin under `/api/...` (the board's fetch calls use it). JSON replies are `{ok:true,...}` or `{ok:false,error,errors:{field:msg}}`.

## Login and sessions
- Owner creates users; no sign-up and no email reset (owner resets passwords).
- Passwords: bcrypt (cost 11), 8-72 bytes. Login always does one bcrypt compare so timing does not reveal unknown emails.
- Failed sign-ins are stored in `login_attempts`: blocked after 5 per email+IP, or 20 per IP, in 10 minutes.
- Sessions are stored in MySQL (`sessions` table, created automatically) so they survive restarts. Cookie: HttpOnly, Secure, SameSite=Lax, 8 hours. A new session id is issued at login and logout.
- The user row is reloaded on every request: deactivating a client, or resetting their password, ends their session immediately.

## CSRF
Token in the session; every POST must send it as the `_csrf` form field or the `X-CSRF-Token` header (constant-time compare), otherwise 419. EJS escapes all output by default (XSS).

## Access checks
One rule set, enforced in `src/lib/tasks.js` and `access.js` on every call (the UI hiding a button is never the only protection):
- Owner: everything. Client: only projects with `projects.client_id = their id`; tasks/comments are reached via their project. Someone else's id returns "not found", never data.
- Client may create tasks only while `users.can_create_tasks = 1` (checked on every create).
- A client may change a task only if it is assigned to them or they created it, and may only assign to the owner. The owner may assign to the owner or the project's client.
- Admin routes require `role = owner`.

## Email
On task assignment and on new comments, sent to the other person only (never the actor, never a deactivated user). Every attempt is logged in `email_log`; a mail failure never blocks the action. `MAIL_MODE=log` writes emails to `storage/mail.log` instead of sending (local testing).
