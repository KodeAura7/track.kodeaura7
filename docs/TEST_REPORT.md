# Test report - KodeAura7 Client Project Tracker

Tested: 6 Dec 2026, on a local copy (PHP 8.6 built-in server, MySQL 8-family database loaded from `sql/schema.sql`,
mail in log-file mode). Chrome for Testing for the browser runs. The plan is in `docs/TEST_PLAN.md`; a short summary is in
`docs/test-report.md`.

## Result at a glance

| Suite | Checks | Pass | Fail |
|---|---|---|---|
| Existing unit checks (`tests/run.php`, `tasks_test`, `admin_test`, `mailer_test`) | 281 | 281 | 0 |
| HTTP flows against the running server (`tests/e2e_http.php`) | 130 | 130 | 0 |
| Browser, desktop + iPhone SE + Android sizes (`tests/browser_ui.cjs`) | 61 | 61 | 0 |

**No bugs were found in the built code.** Two of my own test scripts had mistakes (wrong selector, a timing assumption) and
were fixed; those were test problems, not product problems. The one thing that cannot be signed off yet is everything that
needs the live site (see "Open items").

## "Done means" checklist

| # | Done-means item | Result | Evidence (test IDs) |
|---|---|---|---|
| 1 | Site live at track.kodeaura7.in over HTTPS | **Not tested - not reachable yet** | `https://` and `http://track.kodeaura7.in/login` did not connect when tried (no response). Re-test after deploy: LIVE-1..5 in the plan |
| 2 | Owner can create a client, a project and tasks | PASS | O-01..O-07, T-01..T-08, U-04..U-08 |
| 3 | Client sees only their own projects; another client's link is blocked | PASS | C-01..C-20 (every attempt by Alice to read or change Bob's data, or to use admin pages, was refused with 404 or 403 and nothing changed in the database) |
| 4 | Tasks have all fields and move through the four statuses | PASS | P-01..P-04, M-01..M-08, U-09..U-22 (drag and drop **and** drop-down, survives reload) |
| 5 | Owner assigns to a client; client assigns back | PASS | A-01..A-10, U-23, U-29 |
| 6 | Client creates tasks only when allowed | PASS | K-01..K-09, U-27, U-32..U-35. With the permission off the **server refuses (403)** a direct request, JSON or plain form, and saves nothing; the change takes effect on the client's open session at once |
| 7 | Emails on assignment and on new comments | PASS (log mode) | E-01..E-12, `mailer_test`. Each event produced exactly one email, to the right person only; none when assigning to yourself or to the same person again |
| 8 | Look matches the brief (white, one accent, logo on top, board layout) | PASS, with one open item | U-01, U-09, U-36, screenshots. The logo and accent colour are still **placeholders** (see open items) |
| 9 | Works on a phone and a desktop | PASS | U-10, U-11, PH-iphone-se-*, PH-android-*: no sideways scrolling on 8 pages at 375 px and 360 px wide, columns stack, drop-down moves cards with a large tap target |
| 10 | Owner has tested the full flow with one test client | **Not done - owner step** | Checklist below |

## The extra checks you asked for

| Check | Result | Detail |
|---|---|---|
| Deactivated client cannot sign in | PASS | D-01..D-08. Right password gets "This account has been switched off" (403) and no session. Wrong password gets the normal message, so the account is not revealed. A client already signed in is cut off on their next request (401). Reactivating works |
| Wrong password handling | PASS | W-01..W-04, U-02. Plain messages; unknown email and wrong password look identical |
| Login rate limit | PASS | W-05..W-08. 5 wrong tries per email in 10 minutes, then 429 (even for the correct password); lifts after 10 minutes; 20 failures from one address also blocks |
| Passwords hashed | PASS | S-01/S-02. `users.password_hash` holds bcrypt (`$2y$12$...`) for the owner and every client; no plain text anywhere; reset overwrites the hash; `create_owner.php` also stores a hash |
| Emails go to the right person only | PASS | E-01..E-09 |
| Odd or hostile input | PASS | X-01..X-16, H-05, H-06. Arrays, negative/huge positions, bad JSON, emoji, 2000-char password, SQL text, HTML in titles and comments: clean errors or escaped text, no 500s, no PHP warnings in the server log |

## Note for whoever re-runs the tests

Run the four unit files (`tests/run.php` etc.) in a shell where `tests/local-env.sh` has **not** been sourced. That file sets `KA7_*`
environment variables, which override the settings `mailer_test.php` uses, and 14 of its 45 checks then fail. In a clean shell all 45 pass.

## Bugs

None found in the product code.

## Things worth knowing (not bugs)

1. **Anyone can temporarily lock the owner out.** The limit counts failed tries per email, so someone typing the owner's
   address wrongly 5 times blocks the owner's login for 10 minutes. This is the usual trade-off and fine for a small
   private tool; mention it to the owner. (Fix later if wanted: count by email *and* address together.)
2. **Phones and tablets use the drop-down, not dragging.** Browsers do not support HTML5 drag-and-drop on touch screens.
   The drop-down is shown on every card on phones, so nothing is lost. On desktop the drop-down is visually hidden but
   appears for keyboard users.
3. **Only the Chrome engine was run.** Safari and Firefox were not tested. The page uses ordinary HTML/CSS and the native
   `<dialog>` element, supported by current versions of both.
4. **Database tested on MySQL, not MariaDB.** The schema uses nothing specific to one of them (the file header says MySQL 8 /
   MariaDB 10.4+). Hostinger's phpMyAdmin import of `sql/schema.sql` will confirm.
5. The overdue marker uses the server's date; if Hostinger's PHP time zone is UTC, "overdue" flips at 5:30 am India time
   rather than midnight. Set `date.timezone` or `date_default_timezone_set('Asia/Kolkata')` if that matters.

## Open items before launch sign-off

- **Logo and accent colour are placeholders** (`public/assets/img/logo-placeholder.svg`, `--accent: #2F5BEA` in
  `public/assets/css/tokens.css`). The brief wants the owner's logo and its colour.
- **After deploying**: run LIVE-1..5 from the test plan (HTTPS and redirect, hidden files blocked, a real email arriving
  for an assignment and a comment, with real SMTP settings). The SMTP code was only tested against a fake mail server.
- **Owner's own run-through with one test client** (Done-means item 10), suggested order:
  1. Sign in as owner. 2. Add a client and a project. 3. Add two tasks, assign one to the client. 4. Sign in as the client
  (another browser or private window): only that project is visible. 5. Client hands the task back and comments;
  owner gets two emails. 6. Switch "can create tasks" on, client adds a task; switch off, the button disappears.
  7. Drag a card between all four columns on desktop; do the same with the drop-down on your phone.
  8. Deactivate the test client and check they can no longer sign in.

## Tests added to the project

`tests/e2e_http.php`, `tests/browser_ui.cjs`, `tests/dev-router.php`, `tests/local-env.sh`, `tests/reset-test-db.sh`,
`docs/TEST_PLAN.md`, this report. They only talk to `127.0.0.1` and the private test database; `e2e_http.php` refuses to run
against any other address. Screenshots from the run are in `/tmp/ka7test/shots` (not kept in the project).
