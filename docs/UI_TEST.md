# UI test - look and feel, devices, keyboard, wording

Run on 2026-12-06 against the local test server (not the live site). Chromium at **phone 375 px**, **tablet 768 px** and **desktop 1280 px** (also 320 px for sideways scroll). Pages were opened as the owner, a client who can create tasks (Alice), a client who cannot (Bob) and a client with no projects (Cara). Screenshots of every page and size are produced by the scripts below.

Scripts (rerun any time, see `TEST_PLAN.md` section 1 for the server set-up):
- `tests/ui_layout.cjs` - every page at the three widths: overflow, logo, background, tap sizes, JS errors, screenshots.
- `tests/ui_a11y_copy.cjs` - keyboard walk, focus ring, form errors, empty states, and the on-screen text.
- Seed data both use: owner; Alice (can create tasks, project with 6 tasks incl. a very long title and one unbroken 90-letter word, plus an empty project); Bob (cannot create, empty project); Cara (no projects).

## Result in one line

**Pass, with 2 small bugs found and fixed (below) and 3 notes for the owner.** No sideways scroll on any page at 320 or 375 px (board excluded, and the board stacks on phones anyway). Regression runs after the fixes: `e2e_http.php` 130/130, `browser_ui.cjs` 61/61, unit checks all pass.

## Bugs found and fixed

| # | Where | Problem | Fix |
|---|---|---|---|
| UI-1 | List view at tablet width (768 px) | A long unbroken word in a task title made the table about 1055 px wide inside a 768 px page. The Status, Assignee and Due columns were cut off with no hint that you can scroll. | `public/assets/css/app.css`: task links now wrap anywhere. All four columns fit at 768 px. |
| UI-2 | Phone and touch screens | Several controls were 36-40 px high, under the design's 44 px rule: Log out, Board / List switch, Edit, Show (password), Add client, small admin buttons. | `app.css`: on phones and touch screens, small buttons, the Board/List switch and the Show button are 44 px high. Re-measured: nothing under 44 px high remains on phone or tablet except the toggle switch width (40 x 44 px, fine to tap). |
| UI-3 | Admin: Reset password pop-up | Typing a too-short or empty password showed the browser's own English tooltip ("Please lengthen this text...") instead of the wording from `COPY.md`. | `app/views/admin/_dialogs.php`: form is now `novalidate`; the server answers with "The password needs at least 8 characters." in a red alert. |

## Checks by area

### Look and feel
| Check | 375 | 768 | 1280 |
|---|---|---|---|
| Logo at the top-left of every page (login: centred above the form) | Pass | Pass | Pass |
| White background everywhere | Pass | Pass | Pass |
| One accent colour (blue `#2F5BEA`); green, amber and red appear only as small status and error tints | Pass | Pass | Pass |
| Board: four columns in order, counts, cards with assignee, due date, overdue in red | Stacked | Side by side | Side by side |
| List view: all four columns readable | Cards with labels | Pass (after UI-1) | Pass |
| Long titles and unbroken words wrap on cards, list, and task page | Pass | Pass | Pass |
| Task page: fields, comments, side panel (below the text on phone and tablet, beside it on desktop) | Pass | Pass | Pass |
| Admin: clients and projects tables, toggles, buttons | Cards | Table | Table |
| Login page | Pass | Pass | Pass |
| No sideways scroll (320 and 375 px, all pages) | Pass | Pass | Pass |
| Tap targets at least 44 px on touch sizes | Pass (after UI-2) | Pass | n/a (mouse) |
| No JavaScript errors (only the expected 403 and 404 for pages a client may not open) | Pass | Pass | Pass |

### Keyboard and focus (desktop)
- Login: Tab goes Email, Password, Show, Sign in. A visible blue ring appears on every stop. First field is focused on load.
- "Skip to content" link is the first Tab stop on every page.
- Project list, board, task page and admin: every link, button, card and select is reachable with Tab, in reading order. **No stop without a visible focus ring.**
- Board: each card has a "Status of ..." drop-down reachable by keyboard, so a task can be moved without the mouse (drag is not needed).
- Dialogs (New task, Deactivate, Reset password): focus moves inside, Escape closes, focus returns to the button that opened it.

### Form errors (message wording matches `COPY.md`)
| Form | Case | Message shown | Result |
|---|---|---|---|
| Login | Empty email / bad email / empty password | "Please enter your email." / "That email doesn't look right. Please check it." / "Please enter your password." | Pass |
| Login | Wrong email or password (same text whether or not the email exists) | "The email or password is not correct. Please try again." | Pass |
| New task | Empty or only spaces | "Please give the task a title." under the field | Pass |
| Comment | Empty | "Please write something before posting." | Pass |
| Add client | Empty / bad email / 5-letter password / email already used (any letter case) | "Please enter a name." / "Please enter a valid email." / "The password needs at least 8 characters." / "That email is already in use. Please use a different one." | Pass |
| New project | Empty name, no client | "Please enter a project name." / "Please choose a client for this project." | Pass |
| Reset password | Short or empty | "The password needs at least 8 characters." | Pass (after UI-3) |

### Empty states (match `COPY.md` section 5)
Client with no projects ("No projects yet - Your projects will show up here once we set them up."), empty board for owner, for a client who can create tasks, and for a client who cannot ("Nothing here yet. We will add tasks as the work starts."), task with no comments ("No comments yet - Write the first comment below."). All pass. The two empty states that need a blank database ("No projects yet" for the owner and "No clients yet") were not rendered here; I checked the wording in the templates only.

### Wording against `COPY.md`
Checked on screen: status names, login page, error pages (404 "We can't find that page, or you don't have access to it.", 403 "No access - This area is only for the KodeAura7 team."), Back to projects button, task labels, success messages ("Comment posted."), admin dialogs (Deactivate / Reset password titles and text), password hint. **All match.** Email wording is covered by `mailer_test.php` (45/45).

Small differences, not fixed because they are harmless:
- On the task page the owner's hand-over button reads "Assign to me" when the task is with the client. `COPY.md` has no line for that case.
- Under the admin client table the toggle help reads `"Can create tasks": when on, this client can add their own tasks.` (`COPY.md`: "When on, this client can add their own tasks."). Same meaning.
- The task page shows the project name three times at the top (breadcrumb, "Back to ...", "Project: ..."). It is cluttered on a phone but not wrong.

## Notes for the owner
1. **Logo and colour are still placeholders.** The app shows a placeholder "K" logo and a placeholder blue. Your real logos are in `backend/assets/logos/` (the main website). Pick one for the tracker (a light-background one, ideally SVG), copy it to `tracker/public/assets/img/` and follow `DESIGN.md` section 1 to set the accent from it. Then check the white text on the accent still reads well.
2. Drag and drop was not retested with a real finger on a phone. On phones the board is a single stack with a drop-down on each card by design, and that works (automated at 375 and 360 px).
3. Everything here ran locally. HTTPS, the real subdomain and real email delivery can only be checked after launch.

## Final go / no-go checklist for the owner ("Done means")

**Local verdict: GO for launch.** Nothing found blocks it. Two security items from `SECURITY_TEST.md` (SEC-1 login lock-out, SEC-2 old sessions after a password reset) are listed there; decide with your developer whether to fix them before or soon after launch.

| # | "Done means" item | Status |
|---|---|---|
| 1 | Site live at track.kodeaura7.in over HTTPS | **Not yet - do on launch day.** Follow `docs/DEPLOY.md` step by step, then open the site and check the padlock and that `http://` redirects to `https://`. |
| 2 | Owner can create a client, a project and tasks | Tested - works |
| 3 | Client sees only their own projects; another client's link is blocked | Tested hard - works. Repeat once live with two test clients. |
| 4 | Tasks have all fields and move through the four statuses | Tested - works (drag, drop-down, list) |
| 5 | Owner assigns to client; client hands back | Tested - works |
| 6 | Client creates tasks only when you allow it | Tested - works, also refused by the server |
| 7 | Emails on assignment and on new comments | Works in test mode. **Check with real email after launch** (send yourself one of each). |
| 8 | Look matches the brief: white, one accent, logo on top, board layout | Works. **Put in your real logo and colour first (note 1).** |
| 9 | Works on phone and desktop | Tested at 375, 768, 1280 px - works |
| 10 | You have tested the full flow with one test client | **Your step.** After launch, run the whole flow yourself with one test client: create the client, a project and tasks; sign in as the client on your phone; assign a task to the client and back; add a comment; check both emails arrive; try the client's login on a project that is not theirs. Then deactivate the test client. |

Reminder: the live launch steps are in **`docs/DEPLOY.md`**. Do not announce the tracker to real clients until step 10 is done.
