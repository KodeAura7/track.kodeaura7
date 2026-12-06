# Owner Guide: KodeAura7 Tracker

This guide is for you, the owner. You do not need to be a developer. Every step is short.

The tracker lives at **https://track.kodeaura7.in**.

## What the tracker does

- You add clients and give each one a login.
- You create projects and link each project to one client.
- You add tasks to a project. You can give a task to the client, or keep it.
- Each client sees only their own projects.

## 1. Log in

1. Open https://track.kodeaura7.in.
2. Type your email and password.
3. Click **Sign in**.

Tip: click **Show** next to the password box to check what you typed.

To leave, click **Log out** at the top right.

You will see **Projects** and **Admin** at the top. Clients do not see **Admin**.

## 2. Add a client and give them a password

1. Click **Admin** at the top. You land on the **Clients** tab.
2. Click **Add client**.
3. Fill in the form:
   - **Name**: the client's name.
   - **Company**: optional.
   - **Email**: this is what they use to log in.
   - **Password**: at least 8 characters. You choose it.
4. Click **Add client**.

Now send the client:
- the link https://track.kodeaura7.in
- their email
- their password
- the **Client Guide** (`docs/CLIENT_GUIDE.md`)

Send the password in a safe way. A phone call or a private message is better than a public chat. Each client has one login.

## 3. Reset a password

Clients cannot reset their own password. They ask you.

1. Click **Admin**, then the **Clients** tab.
2. Find the client. Click **Reset password**.
3. Type a new password. Use at least 8 characters.
4. Click **Reset password** again to confirm.

The old password stops working straight away. Send the new one to the client.

## 4. Deactivate a client

Use this when a client no longer needs access.

1. Click **Admin**, then the **Clients** tab.
2. Click **Deactivate** next to the client.
3. Click **Deactivate** in the pop-up to confirm.

What happens:
- They can no longer log in.
- Their projects and tasks are kept.
- The status shows **Deactivated**.

To turn them back on, click **Reactivate**.

## 5. Create a project and link it to a client

Add the client first. Then:

1. Click **Admin**, then the **Projects** tab.
2. Click **New project**.
3. Fill in the form:
   - **Project name**
   - **Client**: pick from the list. This decides who can see the project.
   - **Status**: Active, On hold, Completed or Archived.
   - **Description**: optional.
4. Click **Create project**.

To change a project later, click **Edit** next to it.

Click a project name to open its board.

## 6. Switch on "Can create tasks" for a client

By default, a client cannot add tasks. They can still comment and move their own tasks.

1. Click **Admin**, then the **Clients** tab.
2. Find the client's row.
3. Click the switch under **Can create tasks**.

It saves by itself. Switch it off the same way. The setting is per client.

## 7. Create and assign tasks

### Create a task

1. Open a project from **Projects**.
2. Click **+ New task**.
3. Fill in the form:
   - **Title**
   - **Description**: optional.
   - **Due date**: optional.
   - **Assign to**: **Nobody yet**, **KodeAura7** (you), or the client.
   - **Status**: where the card should start.
4. Click **Add task**.

### Move a task

- **Board:** drag a card to another column.
- **On a phone:** use the **Status** drop-down on the card.
- **List view:** click **List** at the top to see tasks as a table. Click **Board** to go back.

### Open a task

Click the card title. On the task page you can:
- read and edit the title, description and due date (click **Edit**)
- change the status
- read and write comments
- see who it is assigned to

### Assign a task

1. Open the task.
2. On the right side, click **Assign to [client name]** or **Assign to me**.

The new assignee gets an email. The client can hand a task back to you with one click.

## 8. The four statuses

| Status | What it means |
|---|---|
| **To Do** | Not started yet. |
| **In Progress** | Someone is working on it now. |
| **Waiting on Client** | You need something from the client. The ball is in their court. |
| **Done** | Finished. |

A due date turns red and shows **(overdue)** when it has passed and the task is not Done.

## 9. How emails work

The tracker sends two kinds of email. Both come from the tracker's mailbox. Replies are not read.

| When | Who gets it |
|---|---|
| A task is **assigned** to someone | The person it was assigned to |
| A **comment** is added | The other side: if you comment, the client gets it. If the client comments, you get it. |

Good to know:
- You do not get an email for something you did yourself.
- Deactivated clients get no emails.
- Each email has a link that opens the task.
- If an email does not arrive, ask the client to check their spam folder.

## 10. Full test with one test client

Do this once before you invite real clients. It takes about 20 minutes. You need two things:
- your owner login
- a second email address you can open (for the test client)

Use two browsers, or one normal window and one private window. Then you can be both people at once.

Tick each box as you go.

**Part A: Set up (as owner)**

- [ ] 1. Log in as owner. You see **Projects** and **Admin**.
- [ ] 2. Go to **Admin** > **Add client**. Name it "Test Client". Use your second email. Choose a password.
- [ ] 3. Check that the client appears in the list as **Active**.
- [ ] 4. Go to the **Projects** tab > **New project**. Name it "Test Project" and link it to Test Client.
- [ ] 5. Create a second client called "Other Client" with another email. Create "Other Project" for them. (This is to prove clients cannot see each other's work.)
- [ ] 6. Open **Test Project**. Click **+ New task**. Title it "Task 1". Assign it to Test Client. Click **Add task**.

**Part B: Test the client (private window)**

- [ ] 7. Check your second inbox. You should have an email: "KodeAura7 gave you a task: Task 1". Click the link.
- [ ] 8. Log in as Test Client.
- [ ] 9. You see **Test Project** only. You do not see Other Project. You do not see **Admin**.
- [ ] 10. Copy the address of Other Project from the owner window (it looks like `/projects/3`). Paste it into the client window. You should be blocked and see an error page.
- [ ] 11. Open Test Project. Check that you see "Task 1" on the board.
- [ ] 12. Look for **+ New task**. It should **not** be there yet. (The switch is off.)
- [ ] 13. Open Task 1. Write a comment: "Hello from the client." Click **Post comment**.
- [ ] 14. Change the status of Task 1 to **In Progress**. Then drag it to **Done** on the board.
- [ ] 15. On the task page, click **Hand back to KodeAura7**.

**Part C: Check the owner side**

- [ ] 16. Check your owner inbox. You should have two emails: a new comment, and the task handed back.
- [ ] 17. In the owner window, open Task 1. You should see the client's comment and the status.
- [ ] 18. Reply with a comment. Check the test inbox. The client should get an email.
- [ ] 19. Assign Task 1 to the client again. Check that the client gets an email.

**Part D: Permission to create tasks**

- [ ] 20. In **Admin** > **Clients**, switch **Can create tasks** on for Test Client.
- [ ] 21. In the client window, reload Test Project. **+ New task** should now show.
- [ ] 22. Create "Task 2" as the client. Check that it appears on the board.
- [ ] 23. Switch **Can create tasks** off again. Reload as the client. The button should be gone.

**Part E: Passwords and deactivation**

- [ ] 24. Reset Test Client's password. Try the old one: it should fail. Try the new one: it should work.
- [ ] 25. Click **Deactivate** on Test Client. Try to log in as them: it should fail.
- [ ] 26. Click **Reactivate**. Log in again: it should work.

**Part F: Phone**

- [ ] 27. Open the site on your phone. Log in. Check that the board, the task page and the comments are easy to use.
- [ ] 28. Check that the address starts with `https://` and shows a padlock.

**Finish**

If every box is ticked, you are ready. Deactivate or edit the test clients, and tell the clients you want to invite.

If something fails, write down the step number and what you saw. Send it to your developer.

## Quick help

| Problem | What to do |
|---|---|
| Client forgot their password | Reset it (section 3). |
| Client cannot log in | Check that they are **Active** and that the email is right. |
| Client cannot see a project | Check that the project is linked to the right client. |
| Client wants to add tasks | Switch on **Can create tasks** (section 6). |
| Emails are missing | Ask them to check spam. Then tell your developer. |

## Importing tasks from a file
On a project's board, click **Import from file** (next to "+ New task"). Choose a CSV file (save one from Excel or Google Sheets, or export from Jira/Azure/Trello) or a JSON list. Columns read, in any order: **Title** (required; also "Summary" or "Name"), Description, Status (To Do, In Progress, Waiting on Client, Done; words like Open, Closed, Backlog also work), Due date (`2026-12-31` or `31/12/2026`) and Assignee (`owner`, `client`, or their name or email). Download the template from the same pop-up. Up to 500 tasks at a time. Rows that cannot be read are skipped and listed, the rest are added; nothing existing is changed and no emails are sent.

## Several clients on one project
When you create or edit a **project**, tick every client who should see it: they all share the same board and can be assigned tasks. When you **add or edit a client**, the **Projects** list lets you tick the projects that client is on. Taking a client off a project removes their access and un-assigns their tasks in it. A comment you write is emailed to every client on the project; a client's comment is emailed to you.

## Activity log
**Admin -> Activity** shows who did what and when: sign-ins (including wrong passwords), page views (a project or task being opened) and every change (tasks created, edited, moved, assigned, commented on, imported; clients and projects added or changed; passwords reset). Filter by person or by type. Times are shown in the `TIMEZONE` setting (default Asia/Kolkata); the log is kept for about 13 months. Passwords are never recorded.
