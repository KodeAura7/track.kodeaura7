# Test report (short) - Testing phase

## Go-live re-check (2026-12-06, after the owner asked to make it live)

**The tracker is not live yet, and I did not deploy it.** Deploying needs your hPanel login, database password and mailbox password, which only you hold, so the steps in `DEPLOY.md` are still yours to do. The local build is ready for it.

**Domain spelling:** your message said `track.kodeuara7.in`. The brief, the code and `DEPLOY.md` all use **`track.kodeaura7.in`** (the "au" in "aura"), and I assumed the message had a typo. If you really want the other spelling, tell me. It would need a different domain registered and pointed at Hostinger, and `base_url` in `config.php` changed. As of today neither name resolves in DNS, so the `track` subdomain still has to be created.

Re-run today on a fresh local database:

| Suite | Result |
|---|---|
| `run.php`, `tasks_test.php`, `admin_test.php` | 29, 123, 85 pass |
| `mailer_test.php` (clean environment) | 45 of 45 pass |
| `e2e_http.php` (full flows, owner/client, access control) | 131 of 131 pass |
| `security_test.php` | 347 of 347 pass |
| `browser_ui.cjs` (Chromium, desktop, iPhone SE 375 px, Android 360 px) | 61 of 61 pass |
| `scripts/package.sh` | Zip builds. It has no `config.php`, `.git`, `tests/` or `design/`. It does include `sql/` and `scripts/`, which are blocked by their own `.htaccess` and sit outside the web root |

Not re-run: `ui_layout.cjs` and `ui_a11y_copy.cjs` need the special seed data described in `UI_TEST.md` (they time out on the data `browser_ui.cjs` leaves behind). That is a test-setup matter, not a product bug. They passed on the earlier run.

No new bugs found and no code changed in this pass. (To run the browser tests I had to restart the private test MySQL in `/tmp/ka7test`. It is local only.)

**Still open before you can call it done**
1. Deploy on Hostinger (`DEPLOY.md`): subdomain, SSL, database, `config.php`, owner login.
2. After deploy, run the live smoke test at the end of `DEPLOY.md`: HTTP redirects to HTTPS, `/app/config.php`, `/sql/schema.sql` and `/.git/config` are blocked, and no file listing on `/assets/`. These rules are only verified by reading, not on Hostinger.
3. Send a real test email (assign a task, add a comment) to confirm SMTP works. Only the log mode has been tested.
4. Supply the real logo and accent colour (still placeholders).
5. Run through the full flow once with a test client (checklist in `TEST_REPORT.md`).

---

Updated 2026-12-06 after the security and access-control pass.

**Result: everything in the brief that can be tested locally works. The 2 security findings (SEC-1, SEC-2) are now fixed and re-tested. No open product bugs.**

Re-run today on a fresh local database:

| Suite | Result |
|---|---|
| `tests/run.php`, `tasks_test.php`, `admin_test.php` | 29 + 123 + 85 pass |
| `tests/mailer_test.php` (run with a clean environment, without `KA7_*` variables) | 45 of 45 pass |
| `tests/e2e_http.php` (full flows over HTTP) | 131 of 131 pass |
| `tests/browser_ui.cjs` (Chromium, desktop and phone) | 61 of 61 pass |
| `tests/security_test.php` | 347 of 347 pass |
| **New:** browser XSS run (owner, client, 375 px phone, live-added comment) | 0 script dialogs |

Note for whoever re-runs the suites: `mailer_test.php` fails 14 checks if the `KA7_MAIL_*` variables from `tests/local-env.sh` are set. That is the test picking up the environment, not a product bug. Run it without them.

## Security findings - FIXED (details in `SECURITY_TEST.md`)

| ID | Severity | Summary | Status |
|---|---|---|---|
| SEC-1 | Medium | 5 wrong passwords for an email lock out that user, including the real owner, for 10 minutes, and a stranger can repeat it. Limit per email+IP pair instead. | **Fixed** (`app/lib/ratelimit.php`): failures counted per email + IP pair; the per-IP cap of 20 stays |
| SEC-2 | Low-Medium | When the owner resets a client's password, that client's already-open sessions stay valid (up to 8 hours). Bind the session to the password. | **Fixed** (`app/lib/auth.php`): session stores a fingerprint of the password hash; a reset ends old sessions |

## Brief checklist ("Done means")

| Brief item | Result |
|---|---|
| Live at track.kodeaura7.in over HTTPS | Not tested - not deployed yet. Re-test after deploy (HTTPS redirect, `.htaccess` rules, real email) |
| Owner creates client, project, tasks | Pass |
| Client sees only own projects; another client's link is blocked | **Pass, hardened test**: 100+ attack requests (pages, JSON, forms, odd URLs) all 403/404, database unchanged |
| Admin area closed to clients and to logged-out visitors | Pass |
| All task fields; four statuses by drag-and-drop and drop-down | Pass |
| Owner assigns to client, client hands back (and cannot assign to another client) | Pass |
| Client creates tasks only if allowed - server refuses when off | Pass |
| Emails on assignment and comments, to the right person only, no header injection | Pass in log mode; real SMTP untested |
| HTML/script and SQL text in titles, descriptions, comments, names | Pass - stored as plain text, shown escaped |
| CSRF on every POST, session fixation, logout, deactivation | Pass |
| `app/`, `sql/`, config and `.git` not reachable from the web root | Pass locally (web root = `public/`). Apache rules reviewed by reading only; check live |
| Look: white, one accent, logo, board layout | Pass, but logo and accent colour are still placeholders |
| Phone and desktop (375 px and 360 px: no sideways scroll) | Pass |
| Owner's own run-through with a test client | Owner step - checklist in `TEST_REPORT.md` |

## Needs the owner or a developer

- Owner: supply the logo and its colour. After deploy, run the live checks (HTTPS, real email, `https://track.kodeaura7.in/sql/schema.sql` must not open).

Files I added: `tests/security_test.php`, `docs/SECURITY_TEST.md`. I changed no product code.

## Update: look-and-feel and device pass (2026-12-06)

Full details in `UI_TEST.md`. Three small bugs found and fixed (no larger ones):
tablet list view cut off its columns (long titles), several buttons under 44 px on phones,
and the reset-password pop-up showed the browser's English tooltip instead of our wording.
After the fixes: `e2e_http.php` 130/130, `browser_ui.cjs` 61/61, unit checks pass.
New scripts: `tests/ui_layout.cjs`, `tests/ui_a11y_copy.cjs`. Changed: `public/assets/css/app.css`, `app/views/admin/_dialogs.php`.
Still open: SEC-1 and SEC-2 (above), the placeholder logo/colour, and the live checks after deploy (`DEPLOY.md`).

## Update: SEC-1 and SEC-2 fixed (2026-12-06)

Fixed by QA (small changes, no larger bugs found):
- SEC-1: login lockout is now per email + IP pair. A stranger typing wrong passwords for the owner's email from another IP no longer locks the real owner out. Trade-off: an attacker can still try 5 guesses per IP per 10 minutes (and 20 per IP overall), which is the intended limit.
- SEC-2: resetting a client's password now ends that client's open sessions. Rehash-on-login keeps the session valid.
- Tests changed to match: `run.php` (per-IP lockout), `e2e_http.php` (new R-02 checks SEC-2; Alice signs in again after the reset), `security_test.php` S-A08 (attacker simulated from another IP, because the test client and attacker share 127.0.0.1 and X-Forwarded-For is deliberately ignored).
- Re-run after the fixes: all suites above pass, including `browser_ui.cjs` 61 of 61.

Still open: placeholder logo and accent colour (owner), live checks after deploy (HTTPS, real SMTP email, `/sql/schema.sql` not reachable), and the owner's own test-client run-through.
Note: an owner's open session also ends when the owner's own password hash changes; that is expected.
