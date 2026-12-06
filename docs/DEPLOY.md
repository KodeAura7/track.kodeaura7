# Deploying the Client Project Tracker (track.kodeaura7.in)

For the owner. Hostinger Cloud Startup, PHP + MySQL. Nothing here has been done for you. Follow the steps in order and tick them off.

**Do I need Node.js?** No. The tracker is plain PHP and MySQL. Leave Node.js off. (The `node_modules` folder in the wider website project is not part of this app and is never uploaded.)

## Before you start
- [ ] You can log in to hPanel (hpanel.hostinger.com).
- [ ] The domain kodeaura7.in is on this Hostinger account.
- [ ] On your computer, build the upload file: open a terminal in the `tracker` folder and run `scripts/package.sh`. It creates `dist/tracker-<date>.zip` without `config.php`, `.git` or `design/`.

## Launch checklist

1. **Create the subdomain.** hPanel → Websites → your site → Domains → Subdomains → create `track` for kodeaura7.in.
   - Set the **custom folder / document root** to a folder that will hold the app's `public` folder, for example `domains/kodeaura7.in/track_app/public`. The app is uploaded to `track_app/`, and only `public/` is visible on the web.
   - If hPanel will not let you pick a folder, upload to the default subdomain folder and see "If the document root cannot be changed" at the end.

2. **Turn on the free SSL certificate and force HTTPS.** hPanel → Security → SSL → pick `track.kodeaura7.in` → install the free SSL. Then turn on **Force HTTPS** in the same screen. Wait until the status says Active (can take a few minutes). `public/.htaccess` also redirects to HTTPS.

3. **Set the PHP version.** hPanel → Advanced → PHP Configuration → choose **PHP 8.1 or higher** (8.2 or 8.3 is fine). Make sure these extensions are ticked: `pdo_mysql`, `mbstring`, `openssl`.

4. **Create the MySQL database and user.** hPanel → Databases → Management → create a database, a user and a strong password. Write down the three values (Hostinger adds a prefix such as `u123456789_`). Make sure the user is linked to the database with all privileges.

5. **Import the schema.** hPanel → Databases → phpMyAdmin → open the new database → Import → choose `sql/schema.sql` from your computer → Go. Check that tables such as `users`, `projects` and tasks now exist. Import it only once on a fresh database.

6. **Create the mailbox for emails.** hPanel → Emails → create `noreply@kodeaura7.in` with a strong password. SMTP details on Hostinger: host `smtp.hostinger.com`, port `465` with SSL (or `587` with TLS).

7. **Upload the files.** Choose one:
   - **File Manager:** upload `tracker-<date>.zip` into `domains/kodeaura7.in/track_app/`, then right-click → Extract. Confirm `public/index.php` is at `track_app/public/index.php`. Delete the zip afterwards.
   - **Git:** hPanel → Advanced → Git → add your repository and deploy into `track_app/`. Do not commit `config.php` (it is git-ignored).

8. **Create `config.php`.** In File Manager, go to `track_app/app/`, copy `config.sample.php` to `config.php`, and edit it:
   - `db.host` = `localhost`; `db.name`, `db.user`, `db.pass` = the values from step 4.
   - `base_url` = `https://track.kodeaura7.in` (no trailing slash).
   - `mail_mode` = `smtp` (not `log`).
   - `smtp.host` = `smtp.hostinger.com`, `port` = `465`, `secure` = `ssl`, `user` = the mailbox, `pass` = its password.
   - `mail_from.address` = the same mailbox.
   - `debug` = `false`.
   - Set the file permission to `640` (or `600`).

9. **Create the owner login.** Hostinger Cloud has SSH (hPanel → Advanced → SSH Access; enable it and note the connection details). Then:
   ```
   cd ~/domains/kodeaura7.in/track_app
   php scripts/create_owner.php "Your Name" you@example.com 'a-long-password-10+chars'
   ```
   It says `Owner created: ...`. It refuses to run a second time. If the default `php` is old, use `php8.2` (or the version you picked). After this, consider deleting `scripts/` from the server; it is not needed to run the site.

10. **Check it is live.** Open https://track.kodeaura7.in and log in as the owner. Then run the smoke test below.

## If the document root cannot be changed
Only do this if step 1 could not point to `public/`. Upload the app one level above the web folder (so `app/`, `sql/`, `scripts/` are not inside it) and put only the contents of `public/` in the web folder, editing the `require` path in `index.php` to match. The deny-all `.htaccess` files in `app/`, `sql/` and `scripts/` are a safety net, not the main protection. Ask your developer before attempting this.

## Database backup
- **Before every update:** hPanel → Databases → phpMyAdmin → select the database → Export → Quick, SQL → Go. Save the `.sql` file somewhere safe outside the server, named with the date.
- **Automatic:** hPanel → Files → Backups shows Hostinger's own backups (daily/weekly depending on plan). Treat them as a second copy, not your only one.
- **Weekly habit:** export manually once a week while the project is active.
- **Restore:** phpMyAdmin → select the database → Import → choose the `.sql` file. (This replaces data; export the current state first.)

## Rollback
If an update goes wrong:
1. **Code:** keep the previous `tracker-<date>.zip` (or the git commit hash). Rename the current `track_app` to `track_app_bad`, extract the previous zip into a new `track_app`, copy your existing `app/config.php` back in. Or with Git: deploy the previous commit.
2. **Database:** only if the update changed the database, restore the export taken before the update (see above).
3. Reload the site and rerun the smoke test. Delete `track_app_bad` once things are stable.
4. If the site is completely broken and you need it offline quickly: in hPanel, temporarily switch the subdomain's document root to an empty folder.

## Post-launch smoke test
Do this with a throwaway test client, not a real one.
- [ ] `http://track.kodeaura7.in` redirects to `https://` and the padlock shows.
- [ ] `https://track.kodeaura7.in/app/config.php`, `/sql/schema.sql`, `/scripts/create_owner.php` and `/.git/config` do not show anything (403/404).
- [ ] A folder URL such as `/assets/` shows no file listing.
- [ ] Owner can log in; a wrong password is refused.
- [ ] Owner creates a test client (with a password) and a project linked to it.
- [ ] Owner creates a task; it appears in To Do on the board and in the list view.
- [ ] Drag a card between all four columns; it stays after a refresh.
- [ ] Owner assigns the task to the client; the client receives an email.
- [ ] Log in as the test client (private window). Only their own project shows.
- [ ] The client opens another client's project link: blocked.
- [ ] Client adds a comment; the owner gets an email. Client reassigns the task to the owner; the owner gets an email.
- [ ] "Can create tasks" off: client has no create button. Turn it on: client can create a task.
- [ ] Deactivate the test client: login is refused.
- [ ] Open the site on a phone: login, board and task page are usable.
- [ ] Emails do not land in spam (check spam folder; if they do, ask Hostinger support about SPF/DKIM for kodeaura7.in).

## Keeping it safe
- Never upload `config.php` in a zip or commit it. `scripts/package.sh` leaves it out.
- Passwords for clients are reset by the owner in the admin area (no email reset).
- Update PHP to the newest supported version every few months and test again.
