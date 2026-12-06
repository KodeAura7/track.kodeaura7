# Deploying the tracker on Hostinger (Node.js)

Two copies: **production** (`track.kodeaura7.in`, branch `main`) and **staging** (`track-staging.kodeaura7.in`, branch `staging`).
Each copy has its **own subdomain, its own database and its own environment variables**. Repeat the steps for both.
(Subdomain names cannot contain `_`, so staging is `track-staging`.)

Hostinger's screens change from time to time; the names below are what the Node.js web-app flow calls things at the time of writing. If a label differs, use the closest one.

## 1. Database (hPanel -> Databases -> Management)
1. Create a MySQL database + user + strong password (Hostinger adds a prefix such as `u123456789_`). Link the user to the database with all privileges.
2. Nothing to import: when the app starts it creates any missing tables itself (from `sql/schema.sql`, which is safe to run again). The database user must have all privileges.

## 2. Create the app from GitHub
1. hPanel -> Websites -> Add website -> **Node.js Apps** (import Git repository). Connect GitHub and pick `KodeAura7/track.kodeaura7`.
   - Production: branch `main`, domain `track.kodeaura7.in`.
   - Staging: branch `staging`, domain `track-staging.kodeaura7.in`.
2. Settings it asks for:
   - Framework / preset: **Express** (or "Other / Node.js").
   - Node version: 18 or newer (20 or 22 is fine).
   - Build command: `npm install` (nothing to compile).
   - Start command / entry file: `npm start` (runs `node server.js`).
3. Turn on automatic deploys from GitHub if offered: a push to the branch then redeploys the site.

## 3. Environment variables
Set these in the app's **Environment variables** screen (names exactly as shown). See `.env.example`.

| Name | Value |
|---|---|
| `NODE_ENV` | `production` |
| `BASE_URL` | `https://track.kodeaura7.in` (staging: `https://track-staging.kodeaura7.in`) |
| `SESSION_SECRET` | 32+ random characters, different per site. Make one with `node -e "console.log(require('crypto').randomBytes(32).toString('hex'))"` |
| `DB_HOST` | `localhost` (or the host hPanel shows next to the database) |
| `DB_NAME`, `DB_USER`, `DB_PASS` | from step 1 |
| `MAIL_MODE` | `smtp` |
| `SMTP_HOST` / `SMTP_PORT` / `SMTP_SECURE` | `smtp.hostinger.com` / `465` / `ssl` |
| `SMTP_USER`, `SMTP_PASS` | the mailbox, e.g. `noreply@kodeaura7.in` |
| `MAIL_FROM`, `MAIL_FROM_NAME` | same mailbox, `KodeAura7 Tracker` |
| `TIMEZONE` | optional, shown time zone for the Activity log and comments (default `Asia/Kolkata`) |

`PORT` is set by Hostinger; do not set it yourself. For staging, use a different database and mailbox password if you can, and consider `MAIL_MODE=log` so test emails do not reach real people.

## 4. HTTPS
hPanel -> Security -> SSL: install the free SSL for the subdomain and switch on **Force HTTPS**. The app marks its cookies Secure, so sign-in only works over HTTPS.

## 5. Create the owner login
Add three more environment variables, then redeploy/restart. On start-up, if no owner exists yet, the app creates it:

| Name | Value |
|---|---|
| `OWNER_EMAIL` | your login email |
| `OWNER_PASSWORD` | a strong password, 10+ characters |
| `OWNER_NAME` | your name (optional) |

Once you can sign in, **delete `OWNER_PASSWORD`** from the settings (it is ignored from then on, and should not stay in plain text). Change it later by asking for a reset, or directly in the database.
(Alternative with a terminal: `node scripts/create-owner.js "Your Name" you@example.com 'password'`.)

## 6. Smoke test (use a throwaway client, not a real one)
- [ ] `http://<site>` redirects to `https://`, padlock shows.
- [ ] `/.env`, `/server.js`, `/src/lib/config.js`, `/sql/schema.sql` all give 404; `/assets/` shows no file list.
- [ ] Owner logs in; a wrong password is refused.
- [ ] Owner creates a test client (with a password) and a project linked to them, then a task: it shows in To Do on the board and in List view.
- [ ] Drag the card through all four columns; it stays after a refresh.
- [ ] Assign the task to the client: the client receives an email. Add a comment: the other side receives an email.
- [ ] Log in as the test client (private window): only their project shows; opening another client's project link shows "Page not found".
- [ ] Client cannot add tasks until the owner switches on "Can create tasks"; after that they can.
- [ ] Works on a phone.

## Updating
Push to the branch; Hostinger redeploys. **Before** a release that changes `sql/schema.sql`, export the database (phpMyAdmin -> Export -> Quick, SQL). Schema changes are applied by hand in phpMyAdmin.

## Backup and rollback
- Weekly (while active): phpMyAdmin -> Export. Keep the `.sql` file somewhere safe off the server. Hostinger's own backups (hPanel -> Files -> Backups) are a second copy.
- Roll back code: in hPanel redeploy the previous commit, or `git revert` and push. Restore the database only if a release changed it.

## If something is wrong
- **403 / blank page on the subdomain:** the subdomain is still pointing at an old folder instead of the Node.js app. Re-create or re-attach the domain in the Node.js app screen.
- **App will not start / error page:** check the app's logs. It prints exactly what is wrong (a missing `SESSION_SECRET`, or `Setup failed` with the database error).
- **Plain-text "Internal Server Error":** use Node 20 or newer (not 18) in the app's settings.
- **Cannot stay signed in:** HTTPS is not active, or `NODE_ENV` is not `production` on a real site (cookies are only marked Secure in production).
- **No emails:** the Owner can look in the `email_log` table (status `failed` + error text) in phpMyAdmin.
