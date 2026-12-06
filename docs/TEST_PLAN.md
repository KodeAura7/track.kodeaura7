# Test plan - KodeAura7 Client Project Tracker

Scope: every item in the brief's **Done means** list, plus the extra checks the owner asked for (server-side permission
refusal, emails to the right person only, deactivated clients, wrong password and rate limit, hashed passwords).

## 1. Test environment (all local, nothing touches the live site or the normal MySQL)

| Part | How it is set up |
|---|---|
| Web server | PHP built-in server on `127.0.0.1:8099`, web root `public/`, with `tests/dev-router.php` (acts like the `.htaccess` rewrite) |
| Database | A private MySQL server on its own data folder and socket (`/tmp/ka7test`), database `tracker_test`, loaded from `sql/schema.sql`. Any MySQL 8 / MariaDB 10.4+ works |
| Email | `mail_mode = log`: every email is written to `/tmp/ka7test/mail.log` instead of being sent. Each attempt is also in the `email_log` table |
| Settings | Environment variables (`tests/local-env.sh`), so no `app/config.php` is needed and no secrets are written to disk |
| Browser | Playwright with Chrome for Testing: desktop 1280x800, iPhone SE 375x667 (touch), Android 360x740 (touch) |

Start-up (once per session):

```sh
# 1. private MySQL (adjust paths if you like)
mysqld --no-defaults --initialize-insecure --datadir=/tmp/ka7test/data
mysqld --no-defaults --datadir=/tmp/ka7test/data --port=33907 --socket=/tmp/ka7test/my.sock --mysqlx=OFF --bind-address=127.0.0.1 &
mysql --no-defaults -uroot -S /tmp/ka7test/my.sock -e "CREATE USER 'kt'@'localhost' IDENTIFIED BY 'ktpass'; CREATE USER 'kt'@'127.0.0.1' IDENTIFIED BY 'ktpass'; CREATE DATABASE tracker_test CHARACTER SET utf8mb4; GRANT ALL ON tracker_test.* TO 'kt'@'localhost'; GRANT ALL ON tracker_test.* TO 'kt'@'127.0.0.1';"
# 2. database + test owner (owner@test.local / OwnerPass123!)
tests/reset-test-db.sh
# 3. web server
. tests/local-env.sh
php -d pdo_mysql.default_socket=$KA7_TEST_SOCK -S 127.0.0.1:8099 -t public tests/dev-router.php &
```

Run the unit checks in a clean shell (before sourcing `tests/local-env.sh`, whose `KA7_*` variables would break `mailer_test.php`). Run the tests (reset the database before each of the two big runs so they start clean):

```sh
php tests/run.php; php tests/tasks_test.php; php tests/admin_test.php; php tests/mailer_test.php   # unit checks, no server needed
tests/reset-test-db.sh && php -d pdo_mysql.default_socket=$KA7_TEST_SOCK tests/e2e_http.php        # HTTP flows
tests/reset-test-db.sh && NODE_PATH=<folder with playwright-core>/node_modules node tests/browser_ui.cjs   # browser, desktop + phone
```

Test data: owner `owner@test.local`; clients are created by the tests themselves (Alice and Bob over HTTP, Uma through the
browser). Test IDs below match the IDs printed by the scripts.

## 2. Test cases by "Done means" item

### 2.1 The site is live at track.kodeaura7.in over HTTPS - *cannot be tested locally*
| ID | Case | Expected | How |
|---|---|---|---|
| LIVE-1 | `https://track.kodeaura7.in/login` opens | 200, valid certificate | Manual after deploy |
| LIVE-2 | `http://track.kodeaura7.in/login` | 301 to https | Manual after deploy |
| LIVE-3 | Response has `Strict-Transport-Security` | present | Manual after deploy |
| LIVE-4 | `/sql/schema.sql`, `/app/config.php`, `/scripts/create_owner.php` | 403/404 on the live host | Manual after deploy |
| LIVE-5 | Real email arrives (Hostinger SMTP) for an assignment and a comment | email in inbox, From is noreply@ | Manual after deploy |
| H-01..H-04 | Same blocking rules checked on the local server | pass | `e2e_http.php` |

### 2.2 Owner can create a client, a project and tasks
| ID | Case | Expected |
|---|---|---|
| O-01, O-02, U-04 | Owner adds a client (HTTP + admin form) | Client saved, appears in list |
| O-03 | Same email again, other letter case | Refused (422) |
| O-04 | Password under 8 characters | Refused |
| O-05, O-06, U-05 | Owner creates a project linked to a client | Saved |
| O-07 | Project for a client that does not exist | Refused |
| T-01, T-02, U-07 | Owner creates tasks (all fields / title only / dialog) | Saved, status To Do |
| T-03..T-07 | Empty title, 151-char title, 31 Feb, bad status, assignee from another client | Each refused with a clear message |
| T-08 | Owner edits title, description, due date | Saved |
| U-08 | Empty title in the New task dialog | Inline error, nothing saved |
| X-14, X-15 | Project moved to another client | Old client unassigned from its tasks and loses access |

### 2.3 Client logs in and sees only their own projects; another client's link is blocked
| ID | Case | Expected |
|---|---|---|
| C-01..C-03, U-26 | Client A signs in; project list (page and API) | Only A's project; no Admin link |
| C-04, C-05, U-31 | A opens B's project page / board API / bad id | 404 (same page as "missing") |
| C-06, C-07 | A opens B's task (API and page) | 404, no title leaked |
| C-08, C-09 | A moves / reassigns B's task | 404, task unchanged |
| C-10, C-11 | A comments on / reads comments of B's task | 404, nothing saved |
| C-12, C-13 | A creates / edits a task in B's project | 404 |
| C-14a-d | A opens `/admin/...` pages | 403 |
| C-15..C-17 | A tries admin actions (reset B's password, switch own permission on, create project) | 403, database unchanged |
| C-18, C-19 | Signed-out API and page requests | 401 / redirect to login |
| C-20 | POST without CSRF token | 419 |
| L-03 | Signed-out `/projects` | Redirect to login |

### 2.4 Tasks have all fields and move through the four statuses
| ID | Case | Expected |
|---|---|---|
| P-01..P-04, U-21 | Board, list view and task page render with title, description, status, assignee, due date, comments | All present |
| M-01..M-04 | Status change To Do > In Progress > Waiting on Client > Done > To Do (drop-down call) | Saved each time |
| M-05 | Invalid status | 422 |
| M-06, M-07 | Reorder inside a column; move between columns | Position kept; both columns numbered 0..n-1 |
| M-08, U-09 | Board has exactly four columns in the right order | Yes |
| U-12..U-16 | **Drag and drop** To Do > Waiting > Done > In Progress > To Do, then reload | Saved and survives reload |
| U-17, U-18 | **Drop-down** on a card to Done, Waiting, In Progress, To Do | Saved |
| U-19 | List view | Table shows all tasks |
| U-20 | Server refuses a move | Card goes back, error shown |
| U-22 | Task page edit form (title, due date, status) | Saved |

### 2.5 Owner assigns to a client; the client assigns back
| ID | Case | Expected |
|---|---|---|
| A-01, A-06, U-23 | Owner assigns to client (API and button) | Saved |
| A-02, U-29 | Client hands task back to the owner | Saved |
| A-03 | Client tries to take it again | 403 |
| A-04 | Client moves a task that is not theirs | 403 |
| A-07, A-08 | Client assigns to another client / unassigns | 403 |
| A-05 | Client comments on a task that is not theirs | Allowed |
| A-09, A-10, U-28 | Client moves tasks assigned to them or created by them; only those cards are draggable | Yes |

### 2.6 Client can create tasks only when the owner allows it
| ID | Case | Expected |
|---|---|---|
| K-01, K-02 | Permission OFF: client posts a new task (JSON and plain form) | **Server refuses (403)**, nothing saved |
| K-03, U-27 | Permission OFF: page | No New task button/form |
| K-04, U-32 | Owner switches the permission on (HTTP and admin toggle) | Saved |
| K-05, K-06, U-33, U-34 | Permission ON: form shown; client creates a task | Saved, `created_by` = client |
| K-07 | Permission ON: create in another client's project | 404 |
| K-08, U-35 | Client assigns the new task to another client; assignee choices | Refused; only "Nobody yet" and owner offered |
| K-09 | Owner switches it off again | Client refused at once, same session |
| C-16 | Client switches own permission on | 403 |

### 2.7 Emails on assignment and on new comments, to the right person only
Mail runs in log mode; each case reads the log and counts messages and recipients.

| ID | Case | Expected |
|---|---|---|
| E-01, E-02 | Owner assigns to client | One email, to that client only, with task, project, link |
| E-03, U-30 | Client hands back | One email, to owner only |
| E-04, E-05 | Owner assigns to self; assigns to same person twice | No email |
| E-06 | New task created already assigned to client | One email to client |
| E-07, U-25 | Owner comments | One email to the project's client, with excerpt |
| E-08 | Client comments | One email to owner only |
| E-09 | Comment in Bob's project | Goes to Bob, never to Alice |
| E-10 | `email_log` table | Records the sends |
| E-11 | Blank comment | Refused, no email |
| E-12 | `<script>` in a comment | Shown as text (escaped) |
| (unit) | `tests/mailer_test.php`: SMTP conversation, auth failure, header injection, mail failure does not block the action | pass |

### 2.8 Look and feel; works on a phone and a desktop
| ID | Case | Expected |
|---|---|---|
| U-01 | Login: logo on top, white background | Yes |
| U-36 | One accent colour defined | Yes |
| U-10, U-11 | Desktop: four columns side by side, no sideways scroll | Yes |
| PH-*-01..08 | iPhone SE and Android widths: login, projects, board, list, task, admin pages | No sideways scroll |
| PH-*-09 | Columns stack on a phone | Yes |
| PH-*-10, 11 | Drop-down visible on cards and at least 40px high | Yes |
| PH-*-12 | Move a card with the drop-down on a phone | Saved |
| U-37 | No JavaScript errors during the run | None |
| Screenshots | Looked at by a person (desktop board, phone board) | Clean, readable |

### 2.9 Other checks the owner asked for
| ID | Case | Expected |
|---|---|---|
| D-01..D-03 | Owner deactivates a client; that client signs in with the right password | Refused (403) with the "switched off" message, no session |
| D-04 | Deactivated + wrong password | Generic message (does not reveal the account) |
| D-05 | Reactivate | Can sign in again |
| D-06 | Deactivate while the client is signed in | Next request is 401 |
| D-07, D-08 | Assign to a deactivated client; owner deactivates self | Refused |
| R-01 | Owner resets a client's password | Old fails, new works |
| W-01..W-03, U-02 | Empty email, malformed email, empty password, wrong password | Clear plain-language messages |
| W-04 | Unknown email vs wrong password | Same message and status (no account guessing) |
| W-05 | 5 wrong tries for one email | 6th and later: 429 |
| W-06 | Correct password while locked out | Still 429 |
| W-07 | After the 10 minute window | Works again |
| W-08 | 20 failures from one IP across different emails | 21st: 429 |
| W-09..W-11 | Logout; cookie flags (HttpOnly, SameSite); new session id on login | Yes |
| S-01, S-02 | Passwords in `users.password_hash` | bcrypt hashes (`$2y$`), verify with `password_verify`, no plain text |
| (manual) | `scripts/create_owner.php`: short password, bad email, first owner, second owner | Refused / created / refused; hash stored |
| H-05, H-06 | SQL-style and HTML in titles | Stored literally, escaped on screen |
| X-01..X-16 | Odd input: arrays, negative/huge position, emoji, bad JSON, wrong methods, HEAD, 2000-char password | Clean 4xx, never a 500 or PHP warning |

## 3. Not covered (and why)
- Real Hostinger SMTP delivery and the live HTTPS/redirect behaviour - needs the deployed site and mail credentials.
- Internet Explorer / very old browsers; Safari and Firefox were not run (only Chrome engine).
- Touch drag-and-drop: browsers do not support HTML5 drag on touch screens, so phones use the drop-down by design.
- Load / many-user testing: out of scope for one owner and a handful of clients.
