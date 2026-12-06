# Security and access-control test - Tracker

Date: 2026-12-06. Tester: QA. Scope: the local app (PHP dev server + private local MySQL, `tracker_test`). Nothing live was touched.
Method: real HTTP requests with curl (JSON and form posts, valid and bad CSRF), database checks after every attack, plus a real Chromium for XSS.
Repeat any time: `sh tests/reset-test-db.sh && . tests/local-env.sh`, start the dev server (see top of `tests/security_test.php`), then
`php -d pdo_mysql.default_socket=$KA7_TEST_SOCK tests/security_test.php`.
I fixed no product code. The only file I added is `tests/security_test.php`.

## Result

**347 checks. 345 pass. 2 fail (both real, both Low to Medium). No High or Critical finding.**
The main promise holds: client A could not read, change, comment on, create in, or assign anything of client B, and nothing of the owner's admin area.

## FAILURES - for the developers

| ID | Severity | What is wrong | How to reproduce | Suggested fix |
|---|---|---|---|---|
| **SEC-1** (check S-A08) | **Medium** | **Anyone can lock the owner (or any client) out.** Sign-in is blocked after 5 wrong passwords for an email, and the block also stops the *correct* password. A stranger who knows the owner's email can type 5 wrong passwords and the owner gets "Too many tries" for 10 minutes. Repeating it keeps the owner out. There is only one owner and no recovery by email. | Send 6 `POST /login` with `email=owner@test.local` and wrong passwords, then try the right password: HTTP 429. | Count failures per email **and** IP together (block only that pair), or keep the per-email limit but let a correct password from an IP that has not failed through. Keep the per-IP limit of 20. Document the SQL line to clear `login_attempts` for the owner. |
| **SEC-2** (check S-A00) | **Low-Medium** | **A password reset does not end the client's open sessions.** Owner resets a client's password (for example because the password leaked), but a browser already signed in with the old password stays signed in for up to 8 hours. Deactivation does end sessions at once, so only the reset path is missing. | Client signs in. Owner resets that client's password. Client's old cookie still gets `200` on `/projects`. | Store a session marker at login (e.g. a hash of the user's `password_hash`) in the session and compare it in `current_user()`. A mismatch destroys the session. |

## Informational (not failures)

- **INFO-1** A client name can contain a line break (stored as `Evil\nBcc: ...`). The email layer cleans names with `mailer_one_line()` and `tests/mailer_test.php` passes, so there is no header injection. Still, the admin form could strip control characters from names.
- **INFO-2** The login limiter uses the connection's IP. `X-Forwarded-For` is correctly ignored (spoofing it did not dodge the limit). Behind Hostinger's proxy, check on the live site that `REMOTE_ADDR` is the visitor's IP and not the proxy's (otherwise one IP limit of 20 is shared by everybody).
- **INFO-3** Passwords above 72 characters are refused (bcrypt limit). Good.

## What passed (all expected-blocked cases were blocked, and the database was byte-for-byte unchanged afterwards)

| Area | Checks | Result |
|---|---|---|
| Client A reading B's project, board, tasks, comments (pages and `/api`), with odd URLs: trailing slash, `%00`, `.json`, `+id`, `0id`, double slash, encoded `..`, upper-case path | 18 | All 404, no B text in the reply |
| Foreign vs non-existent task give the same answer (no way to probe which IDs exist) | 1 | Same status |
| Odd IDs (`abc`, `-1`, huge number, quote, `OR 1=1`, `;DROP TABLE`) | 7 | 4xx, never 500 |
| A writing to B's task by JSON: edit, move, assign (to A, to owner), comment, create task (with and without assignee) | 10 | All 403/404 |
| Same by HTML form posts | 5 | All blocked |
| Whole-database snapshot (tasks, comments, projects, users) before vs after all attacks | 2 | Identical, no "HACKED" text anywhere |
| Mass assignment: `project_id`, `created_by`, `id`, `assignee_user_id=B`, `can_create_tasks` in bodies | 6 | Extra keys ignored or refused |
| Client assigns to B or to self; moves an owner-held task; takes an owner-held task | 4 | Refused |
| Owner assigning an A-project task to client B, or creating one in A's project for B | 2 | Refused |
| "Client may create tasks" switched off: JSON, form, and self-granting | 3 | Server refuses (403), nothing created |
| Bad status / array status / negative position / SQL in assignee id | 4 | 4xx, never 500 |
| Client opening every admin URL (10 GET) and posting to every admin action (10 POST, form and JSON, with a valid CSRF token) | 30 | All 403/404, DB unchanged, A could not change own permission or reset anyone's password |
| Logged-out visitor on every page, API and POST (even with a valid anonymous CSRF token) | 20 | Redirect to `/login` (pages), 401 (API), nothing changed |
| CSRF on 11 POST routes: missing, wrong, empty, token of another session | 44 | All 419 |
| CSRF extras: empty field, array token, wrong case, `GET /logout`, `/login` without token, token from before login reused after login | 7 | All blocked |
| SQL injection strings in titles, descriptions, comments, login email/password, query strings | ~40 | Stored as plain text or rejected, tables intact, nobody signed in |
| HTML/script in task title, description, comment, client name, company, project name, flash message (6 XSS payloads x board, task page, project list, owner pages, API `body_html`) | ~60 | Always escaped. Real Chromium (desktop and 375 px phone, owner and client, plus a live-added comment): **0 script/alert dialogs** |
| Session fixation: planted session id; id is renewed at login; old id useless after login; unissued id refused; copied cookie dead after logout | 4 | Pass |
| Session cookie HttpOnly + SameSite=Lax; with debug off: `Secure` and HSTS present; deactivated user cut off at once (page and API) | 4 | Pass |
| User-name enumeration (unknown email vs wrong password same reply), brute-force limit (429 after 5), passwords stored as bcrypt | 3 | Pass |
| Security headers (frame deny, nosniff, CSP with no inline script, referrer policy, no-store), no CORS header, clean 404 and error pages (no paths or SQL) | 8 | Pass |
| Host / X-Forwarded-Host spoofing: email links still use the configured base URL, no redirect to attacker host | 2 | Pass |
| Email header injection (CR/LF in task title) | 2 | No extra header |
| PUT / DELETE / PATCH / `_method` override | 4 | Not routed |
| Web-root exposure: `/app/*`, `/sql/schema.sql`, `/scripts/*`, `/tests/*`, `/docs/*`, `/design/*`, `/.git/*`, `/.env`, `config.php`, `..` and `%2e%2e` traversals (19 paths) | 19 | None served. `public/` holds only `index.php` and `assets/` |

## Not covered here (cannot be tested locally)

- **The Apache/LiteSpeed rules** (`public/.htaccess` HTTPS redirect, dotfile and `.sql` blocking, `X-Powered-By` removal) and the deny-all `.htaccess` files are not read by the PHP dev server. They were reviewed by reading only. Re-test on the live site: `https://track.kodeaura7.in/../app/config.php`, `/sql/schema.sql`, `/.git/config`, and `http://` redirecting to `https://`.
- Protection of `app/`, `sql/`, `config` relies mainly on the document root being `public/` (as `docs/DEPLOY.md` step 1 says). If hPanel refuses that and the fallback is used, re-run the exposure checks.
- Real SMTP, real HTTPS, and the live proxy's IP handling (INFO-2).
