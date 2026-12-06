# Design spec - Client Project Tracker

Static prototype: open `design/login.html` in a browser (no build step). All pages share `public/assets/css/tokens.css` (tokens) and `public/assets/css/app.css` (components). The PHP views in the Frontend phase should reuse these two files and the same class names.

| Mock page | File | Who sees it |
|---|---|---|
| Login | `design/login.html` | everyone |
| Project list | `design/projects.html` | owner: all; client: own |
| Board (4 columns) | `design/board.html` | owner, client |
| List view | `design/list.html` | owner, client |
| Task detail | `design/task.html` | owner, client |
| Admin area | `design/admin.html` | owner only |

## 1. Look and feel

White background, grey neutrals, **one accent colour**. The accent is used only for: primary buttons, links, active nav item, selected/hover tint, focus ring, toggle "on", progress bars, the owner's avatar. Status badges use grey and soft tints so they never compete with the brand colour.

### Changing the accent (logo colour)
The logo is not available yet. The accent is a **placeholder** (`#2F5BEA`).
When the logo arrives, edit only these lines at the top of `public/assets/css/tokens.css`:

```
--accent:       <logo colour>;
--accent-hover: <about 12% darker>;
--accent-soft:  <about 8% tint, near white>;
--on-accent:    #FFFFFF;   /* switch to #111827 if the logo colour is light */
```
Check that `--on-accent` on `--accent` has at least 4.5:1 contrast. Also replace `public/assets/img/logo-placeholder.svg` with the real logo (the layout shows it top-left at 36px height, 44px on login; width is automatic). The placeholder SVG also contains the old colour; it is replaced wholesale.

## 2. Design tokens (`tokens.css`)

- **Colours:** `--accent*`, `--bg`, `--bg-subtle`, `--border`, `--border-strong`, `--text`, `--text-muted`, `--text-faint`; feedback `--danger`, `--success`, `--warning` (+ `-soft`); status pairs `--st-todo|prog|wait|done-fg/bg`.
- **Font:** system font stack (no web fonts, fast, no licensing). Sizes: 12 / 14 / 16 / 18 / 22 / 28 px (`--fs-xs` ... `--fs-2xl`). Inputs are 16px so iOS does not zoom. Body line-height 1.55.
- **Spacing:** 4px base: 4, 8, 12, 16, 24, 32, 48 (`--sp-1` ... `--sp-7`).
- **Radius:** 6 (inputs, buttons, cards), 10 (panels, columns), 14, pill.
- **Shadows:** `--shadow-sm` (cards at rest), `--shadow` (hover), `--shadow-lg` (card being dragged).
- **Layout:** max content width 1200px; board column 288px; minimum touch target 44px.

## 3. Page structure and navigation

- **Top bar** (sticky, white, bottom border): logo top-left, nav (Projects; Admin for owner only), user email and Log out on the right. On phones the nav drops to a second row and the email is hidden.
- **Content:** centred container, page title row (title left, actions right), then content. Breadcrumb on board, list and task pages: `Projects / Project / Task`.
- **Login** has no top bar: centred box with logo, heading, form. No sign-up link; text says accounts are created by KodeAura7.
- Clients never see the Admin link; the server also blocks it (design is not security).

## 4. Pages

**Project list** - responsive card grid (auto-fill, min 280px). Each card: project name, client name, progress bar, "x of y tasks done", and a "n waiting on client" badge when relevant. Owner also gets a "New project" button (links to the admin form).

**Board** - four columns in order: To Do, In Progress, Waiting on Client, Done. Column header shows name and task count. Cards show title, assignee (avatar initials + name) and due date; overdue dates turn red. Board/List switch and "+ New task" sit top right ("+ New task" hidden from clients without permission). Drag a card to another column to change status; the target column gets a dashed accent outline while dragging.
- Desktop/tablet: columns side by side, board scrolls sideways if needed.
- Phone (<= 640px): columns **stack** vertically; drag is not needed - status is changed on the task page.

**List view** - same tasks as a table: Task, Status badge, Assignee, Due. On phones every row becomes a labelled card (no sideways scrolling).

**Task detail** - two columns on desktop: left = title, status badge, description, comments thread and "add comment" form; right = side panel with Status, Assignee, Due date, Save, and a one-click "Assign back to ..." button. Single column on phones/tablets (side panel below the content). Assignee choices: owner can pick owner or the project's client; a client can only hand back to the owner (the dropdown for a client shows just the two valid options, with the hint text). A short hint says the assignee receives an email.

**Admin (owner)** - Clients table: name, email, **Active** switch, **Can create tasks** switch, **Reset password** button; deactivated clients get a grey "Deactivated" badge. Below: Add client form, and Create project form (name, client select, optional description). Toggles save immediately (JS) with a no-JS fallback of a Save button per row. Reset password opens a small dialog with a new temporary password field; the owner shares it with the client.

## 5. Components

Buttons (`.btn`, `.btn-primary`, `.btn-danger`, `.btn-sm`), form fields (`.field`, `.input`, hint and error text), panel, alert (`.alert-error|success`), badge (status + off), avatar, due label, segmented Board/List switch (`.seg`), project card, board column + card, data table (`.table`, becomes cards on phones), toggle switch (`.switch`, a real checkbox with `role="switch"`), comment, empty state, skeleton.

## 6. Responsive rules

| Width | Behaviour |
|---|---|
| > 860px | Task page two columns; board columns side by side |
| <= 860px | Task page single column |
| <= 640px | Nav on its own row; board columns stack; tables turn into cards; touch targets >= 44px |

Test widths: 360, 768, 1280.

## 7. States

**Empty**
- Project list, none: "No projects yet - Projects appear here once KodeAura7 sets one up for you." (owner version: "Create your first project" button to admin).
- Empty board column: dashed box "Drop a task here" (phone: "No tasks").
- Whole project with no tasks: centred panel "No tasks yet" with "+ New task" if the user may create one; otherwise "KodeAura7 will add tasks here."
- No comments: "No comments yet. Start the conversation."
- Admin, no clients: "No clients yet" with "Add client".
- List view empty: same as board's no-tasks panel.

**Error**
- Login failure: red alert above the form, one message for every failure ("Email or password is incorrect...") so accounts cannot be guessed; deactivated accounts get the same message. Too many attempts: "Too many attempts. Try again in a few minutes."
- Field validation: red border, message under the field (`.field.has-error` + `.field-error`), first invalid field focused. Keep what the user typed.
- Action failed (save, drag, post comment): red alert at the top of the page or panel with a plain message and the action still available; a failed drag snaps the card back to its column.
- No access / not found: a client opening another client's project or task sees the same plain **404 page** ("We can't find that page" with a link to Projects), never "forbidden", so existence is not revealed.
- Session expired: redirect to login with "Please log in again."
- Server error: "Something went wrong. Please try again." with no technical detail.
- Email failure never shows an error to the user (it is logged only).

**Loading**
- Page loads are server-rendered, so no spinner is needed.
- Buttons that submit show `.is-loading` (spinner, disabled) to stop double clicks.
- Drag-and-drop: the card shows the new column immediately (optimistic) with reduced opacity until the server confirms; on failure it snaps back with an error alert.
- Toggles on the admin page are disabled while saving.
- If a fetched area ever loads slowly, use `.skeleton` blocks (grey shimmer) in the shape of cards/rows. Animations stop for users with reduced-motion on.

**Success**: green `.alert-success` after create/save/reset ("Client created", "Password reset - share it with the client").

## 8. Accessibility

Text contrast >= 4.5:1; visible focus ring on every control; all controls reachable by keyboard; toggles are real checkboxes with labels; board columns are labelled sections; status is shown by text, not colour alone; form labels always visible; reduced-motion respected.

## 9. Notes for the Frontend phase

- Use the class names from `app.css`; add page-specific CSS sparingly.
- Escape all output; the prototype's sample data is fake.
- Keep the drag-and-drop JS small (HTML5 drag events adding `.dragging` / `.drop-target`); the list view and task page status dropdown are the keyboard and phone alternative.
- Mock "hidden" markers: `<!-- owner only -->` comments in the HTML show which elements depend on role/permission.
