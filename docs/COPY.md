# Copy - Client Project Tracker

All the wording for emails and screens. Tone: friendly, short, no jargon. Words in `{curly braces}` are filled in by the app.

Rules for writers and developers:
- Say "task", "project", "client". Avoid "ticket", "assignee", "session", "credentials", "authentication".
- Sentences are short. Say what happened, then what to do next.
- Never reveal whether an email exists in the system (see login errors).
- Sender name for emails: **KodeAura7 Tracker**.

---

## 1. Status names

Use these exactly, everywhere (board columns, badges, filters, drop-downs). Same capital letters.

| Status | Meaning (for help text and tooltips) |
|---|---|
| To Do | Not started yet. |
| In Progress | Someone is working on it. |
| Waiting on Client | We need something from you. |
| Done | Finished. |

---

## 2. Emails

Plain text only. Each email has a subject, a body and a footer.

### 2.1 Task assigned

**Sent to:** the person the task was assigned to.

**Subject:** `{assigned_by} gave you a task: {task_title}`

**Body:**

```
Hi {recipient_name},

{assigned_by} has assigned a task to you in the project "{project_name}".

Task: {task_title}
Due: {due_date}

Open the task here:
{link}

Thanks,
KodeAura7 Tracker
```

If the task has no due date, show `Due: Not set`.

### 2.2 New comment

**Sent to:** the other person on the task (not the person who wrote the comment).

**Subject:** `New comment on "{task_title}"`

**Body:**

```
Hi {recipient_name},

{commenter} wrote a comment on "{task_title}" in the project "{project_name}":

"{comment_excerpt}"

Read it and reply here:
{link}

Thanks,
KodeAura7 Tracker
```

`{comment_excerpt}` is the first 200 characters of the comment. If it is cut, add "..." at the end.

### 2.3 Footer (both emails)

```
--
You are getting this email because you are part of a project on KodeAura7 Tracker.
Please do not reply to this email. Use the link above instead.
```

### 2.4 Placeholders

| Placeholder | What it is |
|---|---|
| `{recipient_name}` | Name of the person getting the email |
| `{task_title}` | Task title |
| `{project_name}` | Project name |
| `{assigned_by}` | Name of the person who assigned the task |
| `{due_date}` | Due date, like "12 Dec 2026", or "Not set" |
| `{commenter}` | Name of the person who wrote the comment |
| `{comment_excerpt}` | Start of the comment (max 200 characters) |
| `{link}` | Full link to the task page (https://track.kodeaura7.in/...) |

---

## 3. Login page

| Item | Text |
|---|---|
| Page title | Sign in |
| Subtitle | Welcome back. Sign in to see your projects. |
| Email label | Email |
| Email placeholder | you@example.com |
| Password label | Password |
| Show / hide password | Show / Hide |
| Button | Sign in |
| Button while working | Signing in... |
| Help line under the form | No account yet, or forgot your password? Please contact KodeAura7 and we will set it up for you. |
| Sign out (menu) | Sign out |

### Login messages

| When | Message |
|---|---|
| Email empty | Please enter your email. |
| Email not valid | That email doesn't look right. Please check it. |
| Password empty | Please enter your password. |
| Wrong email or password | The email or password is not correct. Please try again. |
| Account deactivated | This account has been switched off. Please contact KodeAura7 to get access again. |
| Too many tries | Too many tries. Please wait a few minutes and try again. |
| Signed out | You have been signed out. |
| Session ended | Please sign in again to continue. |
| Something broke | Something went wrong on our side. Please try again in a moment. |

---

## 4. Navigation and general buttons

| Item | Text |
|---|---|
| Nav: projects | Projects |
| Nav: admin (owner only) | Admin |
| View switch | Board / List |
| Primary create | New task |
| Save | Save |
| Cancel | Cancel |
| Edit | Edit |
| Back | Back to projects |
| Close | Close |
| Loading | Loading... |

---

## 5. Empty states

| Where | Title | Text | Button |
|---|---|---|---|
| Projects, client | No projects yet | Your projects will show up here once we set them up. | (none) |
| Projects, owner | No projects yet | Create your first project to get started. | New project |
| Board or list, no tasks, owner | No tasks yet | Add the first task for this project. | New task |
| Board or list, no tasks, client who can create | No tasks yet | Nothing here yet. You can add a task if you need something done. | New task |
| Board or list, no tasks, client who cannot create | No tasks yet | Nothing here yet. We will add tasks as the work starts. | (none) |
| One empty board column | Nothing here | (shown in light grey; "Drop a task here" while dragging) | (none) |
| Comments | No comments yet | Write the first comment below. | (none) |
| Admin: clients | No clients yet | Add your first client to give them a login. | Add client |
| Search or filter with no match | No matches | Try a different word or clear the filter. | Clear filter |

---

## 6. Permission and access messages

| When | Title | Message |
|---|---|---|
| Client opens a project that is not theirs (also use when the project does not exist, so nothing is revealed) | Page not found | We can't find that page, or you don't have access to it. | 
| Client opens an admin page | No access | This area is only for the KodeAura7 team. |
| Client tries to create a task without permission | Not allowed | You can't add tasks yourself right now. Please ask KodeAura7 to add it for you. |
| Client tries to change a task that is not theirs to change | Not allowed | You can't make this change. |
| Form expired (security token) | Please try again | This page was open for too long. Please reload it and try again. |
| Page not found (404) | Page not found | We can't find that page. Go back to your projects. |
| Server error (500) | Something went wrong | It's on our side, not yours. Please try again in a moment. |

The "Page not found" button on all of these: **Back to projects**.

---

## 7. Tasks

### Fields and labels

| Field | Label | Help or placeholder |
|---|---|---|
| Title | Title | e.g. Send us your logo |
| Description | Description | Add any details that will help. |
| Status | Status | |
| Assigned to | Assigned to | Shows the person's name, with "(you)" if it is the viewer |
| Due date | Due date | Optional |
| Comments | Comments | |
| Comment box | Add a comment | Write a comment... |
| Comment button | Post comment | |
| Assign to client (owner) | Assign to {client_name} | |
| Assign to owner (client) | Hand back to KodeAura7 | |

### Task messages

| When | Message |
|---|---|
| Task created | Task added. |
| Task saved | Changes saved. |
| Status changed (drag or drop-down) | Moved to {status}. |
| Assigned to someone | Assigned to {recipient_name}. We've let them know by email. |
| Handed back | Handed back to KodeAura7. We've let them know by email. |
| Comment posted | Comment posted. |
| Title empty | Please give the task a title. |
| Title too long | Please keep the title under 150 characters. |
| Comment empty | Please write something before posting. |
| Due date not valid | That date doesn't look right. |
| Move failed (drag) | We couldn't move that task. It has been put back. Please try again. |
| Save failed | We couldn't save your changes. Please try again. |
| Email could not be sent | Saved, but we couldn't send the email. {recipient_name} won't get an alert. |

---

## 8. Admin area (owner only)

### Clients

| Item | Text |
|---|---|
| Section title | Clients |
| Add button | Add client |
| Fields | Name / Company (optional) / Email / Password |
| Password help | At least 8 characters. Share it with your client safely. |
| Toggle | Can create tasks |
| Toggle help | When on, this client can add their own tasks. |
| Status labels | Active / Deactivated |
| Row actions | Edit / Reset password / Deactivate / Reactivate |

### Confirmations (pop-up before the action)

| Action | Title | Text | Buttons |
|---|---|---|---|
| Deactivate client | Deactivate {client_name}? | They won't be able to sign in. Their projects and tasks are kept. You can switch them back on any time. | Deactivate / Cancel |
| Reactivate client | Reactivate {client_name}? | They will be able to sign in again. | Reactivate / Cancel |
| Reset password | Reset password for {client_name}? | Choose a new password. Their old one will stop working straight away. | Reset password / Cancel |

### Success messages

| Action | Message |
|---|---|
| Client created | Client added. {client_name} can now sign in with the email and password you set. |
| Client edited | Client details saved. |
| Password reset | Password changed. Please share the new password with {client_name}. |
| Client deactivated | {client_name} has been deactivated. |
| Client reactivated | {client_name} can sign in again. |
| Permission turned on | {client_name} can now create tasks. |
| Permission turned off | {client_name} can no longer create tasks. |
| Project created | Project created and linked to {client_name}. |
| Project edited | Project saved. |
| Task created (by owner) | Task added. |

### Error messages

| When | Message |
|---|---|
| Email already used | That email is already in use. Please use a different one. |
| Name empty | Please enter a name. |
| Email empty or not valid | Please enter a valid email. |
| Password too short | The password needs at least 8 characters. |
| No client chosen for project | Please choose a client for this project. |
| Project name empty | Please enter a project name. |
| Client could not be created | We couldn't add the client. Please try again. |
| Password could not be reset | We couldn't change the password. Please try again. |
| Client could not be deactivated | We couldn't deactivate this client. Please try again. |
| Task could not be created | We couldn't add the task. Please try again. |
| Owner tries to deactivate their own account | You can't deactivate your own account. |
