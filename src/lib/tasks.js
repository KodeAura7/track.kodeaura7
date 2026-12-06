'use strict';
/**
 * Project and task logic: lists, board, create, update, status/position, assign, detail, comments.
 * No HTTP in here. Every function takes the signed-in user row and re-checks it against the database
 * (still active, current can_create_tasks) and against canAccessProject() for the task's project, so a
 * missing control in the UI never opens a hole.
 *
 * Failures: {ok:false, code:'not_found'|'forbidden'|'invalid'|'failed', errors:{field:message}}.
 * 'not_found' is used both for missing rows and for rows the user may not see, so nothing is revealed.
 */
const db = require('./db');
const { canAccessProject } = require('./access');
const mailer = require('./mailer');
const { len, toInt, parseDate, escapeHtml } = require('./util');
const importer = require('./importer');
const { fmtTime } = require('./util');

const TASK_STATUSES = ['todo', 'in_progress', 'waiting_on_client', 'done'];
const TASK_STATUS_LABELS = { todo: 'To Do', in_progress: 'In Progress', waiting_on_client: 'Waiting on Client', done: 'Done' };
const TASK_TITLE_MAX = 150;
const TASK_DESCRIPTION_MAX = 5000;
const COMMENT_MAX = 5000;

const MSG_FORBIDDEN = "You can't make this change.";
const MSG_NO_CREATE = "You can't add tasks yourself right now. Please ask KodeAura7 to add it for you.";
const MSG_FAILED = "We couldn't save your changes. Please try again.";
const MSG_BAD_ASSIGNEE = "Please choose the owner or one of this project's clients.";

function fail(code, errors = {}) {
  if (code === 'forbidden' && !Object.keys(errors).length) errors = { _form: MSG_FORBIDDEN };
  return { ok: false, code, errors };
}

/** Fresh copy of the acting user from the database; null if missing or deactivated. */
async function freshUser(user) {
  if (!user || user.id == null) return null;
  const row = await db.one('SELECT id, role, name, email, is_active, can_create_tasks FROM users WHERE id = ?', [Number(user.id)]);
  if (!row || Number(row.is_active) !== 1 || !['owner', 'client'].includes(row.role)) return null;
  return row;
}

// ---------------------------------------------------------------- projects

/** Comma-separated names of a project's clients (for display). Uses the outer alias p. */
const CLIENT_NAMES_SQL = `(SELECT GROUP_CONCAT(cu.name ORDER BY cu.name SEPARATOR ', ') FROM project_clients cpc JOIN users cu ON cu.id = cpc.client_id WHERE cpc.project_id = p.id)`;

/** Owner: every project. Client: only projects linked to them. Includes task counts for progress. */
async function projectsForUser(user) {
  const me = await freshUser(user);
  if (!me) return [];
  let sql = `SELECT p.id, p.name, p.description, p.status, p.created_at,
                    ${CLIENT_NAMES_SQL} AS client_name,
                    (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id) AS task_count,
                    (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.status = 'done') AS done_count,
                    (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.status = 'waiting_on_client') AS wait_count
               FROM projects p`;
  const params = [];
  if (me.role === 'client') { sql += ' WHERE EXISTS (SELECT 1 FROM project_clients pc WHERE pc.project_id = p.id AND pc.client_id = ?)'; params.push(Number(me.id)); }
  sql += ' ORDER BY p.created_at DESC, p.id DESC';
  const rows = await db.query(sql, params);
  return rows.map((r) => ({ ...r, task_count: Number(r.task_count), done_count: Number(r.done_count), wait_count: Number(r.wait_count) }));
}

/** Whether this user may create tasks in this project (used for buttons AND enforced on create). */
async function userCanCreate(me, projectId) {
  if (!(await canAccessProject(me, projectId))) return false;
  return me.role === 'owner' || Number(me.can_create_tasks) === 1;
}

/** Owner: any task. Client: only tasks assigned to them or created by them. */
function userCanModify(me, task) {
  if (me.role === 'owner') return true;
  const mine = Number(me.id);
  return (task.assignee_user_id !== null && Number(task.assignee_user_id) === mine) || Number(task.created_by) === mine;
}

/** Board data: project plus tasks grouped by the four statuses, each in card order. Null if no access. */
async function board(user, projectId) {
  const me = await freshUser(user);
  if (!me || !(await canAccessProject(me, projectId))) return null;
  const project = await db.one(
    `SELECT p.id, p.name, p.description, p.status, ${CLIENT_NAMES_SQL} AS client_name FROM projects p WHERE p.id = ?`, [projectId]);
  if (!project) return null;
  const rows = await db.query(
    `SELECT t.id, t.project_id, t.title, t.status, t.assignee_user_id, a.name AS assignee_name, a.role AS assignee_role,
            t.due_date, t.position, t.created_by,
            (SELECT COUNT(*) FROM comments c WHERE c.task_id = t.id) AS comment_count
       FROM tasks t LEFT JOIN users a ON a.id = t.assignee_user_id
      WHERE t.project_id = ? ORDER BY t.position ASC, t.id ASC`, [projectId]);
  const columns = {};
  for (const s of TASK_STATUSES) columns[s] = { status: s, label: TASK_STATUS_LABELS[s], tasks: [] };
  for (const r of rows) {
    r.comment_count = Number(r.comment_count);
    r.can_move = userCanModify(me, r);
    columns[r.status].tasks.push(r);
  }
  return { project, columns, can_create_tasks: await userCanCreate(me, projectId) };
}

// ---------------------------------------------------------------- lookup and permissions

/** One task with project/people names, only if the user can access the task's project. */
async function find(me, taskId) {
  const row = await db.one(
    `SELECT t.id, t.project_id, t.title, t.description, t.status, t.assignee_user_id, t.created_by,
            t.due_date, t.position, t.created_at, t.updated_at,
            p.name AS project_name, ${CLIENT_NAMES_SQL} AS client_name,
            a.name AS assignee_name, cr.name AS creator_name
       FROM tasks t
       JOIN projects p ON p.id = t.project_id
       LEFT JOIN users a ON a.id = t.assignee_user_id
       LEFT JOIN users cr ON cr.id = t.created_by
      WHERE t.id = ?`, [taskId]);
  if (!row || !(await canAccessProject(me, Number(row.project_id)))) return null;
  return row;
}

/** The project's active clients. */
const projectClients = (projectId) => db.query(
  `SELECT u.id, u.name, u.email, u.role FROM project_clients pc JOIN users u ON u.id = pc.client_id
    WHERE pc.project_id = ? AND u.is_active = 1 ORDER BY u.name, u.id`, [Number(projectId)]);

/** People this user may assign a task in this project to: the owner, plus the project's clients (owner only). */
async function assignOptions(me, projectId) {
  const owners = await db.query("SELECT id, name, role FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id");
  if (me.role === 'client') return owners;
  return [...owners, ...(await projectClients(projectId))];
}

/** [code, message] when assigneeId is not allowed for this actor and project; null when fine. */
async function assigneeError(me, projectId, assigneeId) {
  const target = await db.one('SELECT id, role, is_active FROM users WHERE id = ?', [assigneeId]);
  const isOwner = !!target && target.role === 'owner';
  const isProjectClient = !!target && target.role === 'client'
    && !!(await db.one('SELECT 1 FROM project_clients WHERE project_id = ? AND client_id = ?', [Number(projectId), Number(target.id)]));
  if (me.role === 'client' && !(target && isOwner && Number(target.is_active) === 1)) {
    return ['forbidden', 'You can only hand a task back to KodeAura7.'];
  }
  if (!target || !(isOwner || isProjectClient) || Number(target.is_active) !== 1) return ['invalid', MSG_BAD_ASSIGNEE];
  return null;
}

// ---------------------------------------------------------------- create / update

/** Validate task fields. With partial, only the keys present are checked. Returns [clean, errors]. */
function validateFields(input, partial) {
  const clean = {}; const errors = {};
  const has = (k) => Object.prototype.hasOwnProperty.call(input, k);
  if (!partial || has('title')) {
    const title = typeof input.title === 'string' ? input.title.trim() : '';
    if (title === '') errors.title = 'Please give the task a title.';
    else if (len(title) > TASK_TITLE_MAX) errors.title = 'Please keep the title under 150 characters.';
    clean.title = title;
  }
  if (has('description')) {
    let d = input.description;
    d = d === null || d === undefined ? '' : (typeof d === 'string' ? d.trim() : null);
    if (d === null || len(d) > TASK_DESCRIPTION_MAX) errors.description = 'Please keep the description under 5000 characters.';
    else clean.description = d === '' ? null : d;
  }
  if (has('due_date')) {
    const due = input.due_date;
    if (due === null || due === undefined || due === '') clean.due_date = null;
    else if (typeof due === 'string' && parseDate(due.trim()) !== null) clean.due_date = due.trim();
    else errors.due_date = "That date doesn't look right.";
  }
  return [clean, errors];
}

const nextPosition = async (projectId, status, conn) =>
  Number(await db.scalar('SELECT COALESCE(MAX(position), -1) + 1 FROM tasks WHERE project_id = ? AND status = ?', [projectId, status], conn));

/**
 * Create a task. The owner may create in any project; a client only in their own project and only
 * while users.can_create_tasks = 1. Optional input: description, due_date, status, assignee_user_id.
 */
async function create(user, projectId, input) {
  const me = await freshUser(user);
  if (!me || !(await canAccessProject(me, projectId))) return fail('not_found');
  if (!(await userCanCreate(me, projectId))) return fail('forbidden', { _form: MSG_NO_CREATE });
  const [clean, errors] = validateFields(input, false);

  const status = input.status === undefined || input.status === null || input.status === '' ? 'todo' : input.status;
  if (typeof status !== 'string' || !TASK_STATUSES.includes(status)) errors.status = 'Please choose a valid status.';
  let assignee = null;
  const raw = input.assignee_user_id;
  if (raw !== undefined && raw !== null && raw !== '') {
    assignee = toInt(raw);
    const err = assignee === null ? ['invalid', MSG_BAD_ASSIGNEE] : await assigneeError(me, projectId, assignee);
    if (err) errors.assignee_user_id = err[1];
  }
  if (Object.keys(errors).length) return fail('invalid', errors);

  let id;
  try {
    const res = await db.query(
      `INSERT INTO tasks (project_id, title, description, status, assignee_user_id, created_by, due_date, position)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?)`,
      [projectId, clean.title, clean.description ?? null, status, assignee, Number(me.id), clean.due_date ?? null,
        await nextPosition(projectId, status)]);
    id = res.insertId;
  } catch (e) {
    console.error('[tracker] create task:', e.message);
    return fail('failed', { _form: "We couldn't add the task. Please try again." });
  }
  const task = await find(me, id);
  if (assignee !== null && assignee !== Number(me.id)) await mailer.notifyTaskAssigned(task, me, assignee);
  return { ok: true, errors: {}, id, task };
}

/** Edit title, description and due date (only the keys sent). Client: only tasks that are theirs to change. */
async function update(user, taskId, input) {
  const me = await freshUser(user);
  const task = me ? await find(me, taskId) : null;
  if (!task) return fail('not_found');
  if (!userCanModify(me, task)) return fail('forbidden');
  const [clean, errors] = validateFields(input, true);
  if (Object.keys(errors).length) return fail('invalid', errors);
  const cols = Object.keys(clean); // column names come from validateFields, never from input
  if (cols.length) {
    try {
      await db.query(`UPDATE tasks SET ${cols.map((c) => `${c} = ?`).join(', ')} WHERE id = ?`, [...cols.map((c) => clean[c]), taskId]);
    } catch (e) {
      console.error('[tracker] update task:', e.message);
      return fail('failed', { _form: MSG_FAILED });
    }
  }
  return { ok: true, errors: {}, task: await find(me, taskId) };
}

/**
 * Move a task to a status and (optionally) a position in that column, renumbering both columns.
 * position null = end of the column. Used by the status drop-down and by drag-and-drop.
 */
async function setStatus(user, taskId, status, position = null) {
  const me = await freshUser(user);
  const task = me ? await find(me, taskId) : null;
  if (!task) return fail('not_found');
  if (!userCanModify(me, task)) return fail('forbidden');
  if (typeof status !== 'string' || !TASK_STATUSES.includes(status)) return fail('invalid', { status: 'Please choose a valid status.' });
  let pos = null;
  if (position !== null && position !== undefined && position !== '') {
    pos = toInt(position);
    if (pos === null || pos < 0) return fail('invalid', { position: 'Please send a valid position.' });
  }
  const projectId = Number(task.project_id);
  const old = task.status;
  try {
    await db.transaction(async (conn) => {
      const others = await db.query(
        'SELECT id, position FROM tasks WHERE project_id = ? AND status = ? AND id <> ? ORDER BY position ASC, id ASC FOR UPDATE',
        [projectId, status, taskId], conn);
      const at = pos === null ? others.length : Math.min(pos, others.length);
      others.splice(at, 0, { id: taskId, position: -1 });
      for (let i = 0; i < others.length; i++) {
        const row = others[i];
        if (Number(row.id) === taskId) await db.query('UPDATE tasks SET status = ?, position = ? WHERE id = ?', [status, i, taskId], conn);
        else if (Number(row.position) !== i) await db.query('UPDATE tasks SET position = ? WHERE id = ?', [i, Number(row.id)], conn);
      }
      if (old !== status) { // close the gap in the column it left
        const left = await db.query('SELECT id, position FROM tasks WHERE project_id = ? AND status = ? ORDER BY position ASC, id ASC',
          [projectId, old], conn);
        for (let i = 0; i < left.length; i++) {
          if (Number(left[i].position) !== i) await db.query('UPDATE tasks SET position = ? WHERE id = ?', [i, Number(left[i].id)], conn);
        }
      }
    });
  } catch (e) {
    console.error('[tracker] move task:', e.message);
    return fail('failed', { _form: "We couldn't move that task. It has been put back. Please try again." });
  }
  return { ok: true, errors: {}, task: await find(me, taskId) };
}

/**
 * Assign a task. Owner: to the owner or the project's client (or null to unassign).
 * Client: only to the owner, and only on tasks that are theirs to change.
 */
async function assign(user, taskId, assigneeId) {
  const me = await freshUser(user);
  const task = me ? await find(me, taskId) : null;
  if (!task) return fail('not_found');
  if (!userCanModify(me, task)) return fail('forbidden');
  let target = null;
  if (assigneeId !== null && assigneeId !== undefined && assigneeId !== '') {
    target = toInt(assigneeId);
    const err = target === null ? ['invalid', MSG_BAD_ASSIGNEE] : await assigneeError(me, Number(task.project_id), target);
    if (err) return fail(err[0], { assignee_user_id: err[1] });
  } else if (me.role === 'client') {
    return fail('forbidden', { assignee_user_id: 'You can only hand a task back to KodeAura7.' });
  }
  const before = task.assignee_user_id === null ? null : Number(task.assignee_user_id);
  const changed = before !== target;
  if (changed) {
    try { await db.query('UPDATE tasks SET assignee_user_id = ? WHERE id = ?', [target, taskId]); }
    catch (e) { console.error('[tracker] assign task:', e.message); return fail('failed', { _form: MSG_FAILED }); }
  }
  const fresh = await find(me, taskId);
  if (changed && target !== null && target !== Number(me.id)) await mailer.notifyTaskAssigned(fresh, me, target);
  return { ok: true, errors: {}, changed, task: fresh };
}

/**
 * Import tasks from a file's text (Excel, CSV or JSON) into one project. Same permission as creating a task.
 * Rows that are not valid are skipped with a reason; the rest are added (no emails are sent for imports).
 * Optional "assignee" column: "owner"/"me"/"kodeaura7" or the project's client (name or email); ignored for clients.
 */
async function importTasks(user, projectId, content, xlsxBase64) {
  const me = await freshUser(user);
  if (!me || !(await canAccessProject(me, projectId))) return fail('not_found');
  if (!(await userCanCreate(me, projectId))) return fail('forbidden', { _form: MSG_NO_CREATE });
  const read = typeof xlsxBase64 === 'string' && xlsxBase64 !== ''
    ? await importer.readXlsx(Buffer.from(xlsxBase64, 'base64')) : importer.readRows(content);
  if (read.error) return fail('invalid', { file: read.error });

  const owner = await db.one("SELECT id, name, email FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1");
  const clients = await projectClients(projectId);
  const pickAssignee = (raw) => {
    const v = String(raw || '').trim().toLowerCase();
    if (v === '' || me.role !== 'owner') return null;
    if (['owner', 'me', 'kodeaura7', 'kode aura'].includes(v) || (owner && (v === owner.name.toLowerCase() || v === owner.email.toLowerCase()))) return owner ? owner.id : null;
    const named = clients.find((c) => v === c.name.toLowerCase() || v === c.email.toLowerCase());
    if (named) return named.id;
    if (['client', 'customer'].includes(v) && clients.length === 1) return clients[0].id;
    if (['client', 'customer'].includes(v) && clients.length > 1) return { ambiguous: true };
    return undefined;
  };

  const skipped = []; const clean = [];
  read.rows.forEach((r, i) => {
    const line = i + 2; // spreadsheet row number: header is row 1
    const [fields, errors] = validateFields({ title: r.title, description: r.description || '', due_date: undefined }, false);
    if (errors.title) return skipped.push({ row: line, reason: errors.title.replace('Please give the task a title.', 'No title.') });
    if (errors.description) return skipped.push({ row: line, reason: 'Description is too long.' });
    const status = importer.mapStatus(r.status);
    if (status === null) return skipped.push({ row: line, reason: `Unknown status "${String(r.status).slice(0, 30)}".` });
    const due = importer.mapDate(r.due_date);
    if (due === undefined) return skipped.push({ row: line, reason: `Date "${String(r.due_date).slice(0, 20)}" is not understood (use YYYY-MM-DD or DD/MM/YYYY).` });
    const assignee = pickAssignee(r.assignee);
    if (assignee && assignee.ambiguous) return skipped.push({ row: line, reason: 'This project has several clients: use the client\'s name or email in the Assignee column.' });
    if (assignee === undefined) return skipped.push({ row: line, reason: `Assignee "${String(r.assignee).slice(0, 30)}" is not the owner or one of this project's clients.` });
    return clean.push({ title: fields.title, description: fields.description ?? null, status, due, assignee });
  });

  try {
    await db.transaction(async (conn) => {
      const next = {};
      for (const t of clean) {
        if (next[t.status] === undefined) next[t.status] = await nextPosition(projectId, t.status, conn);
        await db.query(
          `INSERT INTO tasks (project_id, title, description, status, assignee_user_id, created_by, due_date, position)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?)`,
          [projectId, t.title, t.description, t.status, t.assignee, Number(me.id), t.due, next[t.status]++], conn);
      }
    });
  } catch (e) {
    console.error('[tracker] import tasks:', e.message);
    return fail('failed', { _form: "We couldn't import the tasks. Nothing was added. Please try again." });
  }
  return { ok: true, errors: {}, imported: clean.length, skipped };
}

// ---------------------------------------------------------------- detail and comments

const escapeRe = (x) => x.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
const mentionRe = (name) => new RegExp(`(^|[^\\p{L}\\p{N}_])@${escapeRe(name)}(?![\\p{L}\\p{N}_])`, 'iu');

/** People who can be tagged in a comment on this task: the owner and the project's clients (active only), never the author. */
async function mentionables(me, projectId) {
  const list = [...(await db.query("SELECT id, name, role FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id")),
    ...(await projectClients(projectId))];
  return list.filter((p) => Number(p.id) !== Number(me.id)).map((p) => ({ id: Number(p.id), name: p.name, role: p.role }));
}

/** Ids of the people tagged as "@Full Name" in text. Only names from `people` count; longest names are matched first. */
function parseMentions(text, people) {
  const found = new Set();
  let rest = text;
  [...people].sort((a, b) => b.name.length - a.name.length).forEach((p) => {
    const re = mentionRe(p.name);
    if (!re.test(rest)) return;
    found.add(Number(p.id));
    rest = rest.replace(new RegExp(re.source, 'giu'), (m, pre) => pre); // used up: "@Bob Smith" must not also tag "Bob"
  });
  return [...found];
}

function presentComment(row, names = []) {
  let html = escapeHtml(row.body);
  if (names.length) { // one pass over all names (longest first), so a short name never re-matches inside a longer one
    const alt = names.map((n) => escapeRe(escapeHtml(n))).join('|');
    html = html.replace(new RegExp(`(^|[^\\p{L}\\p{N}_])(@(?:${alt}))(?![\\p{L}\\p{N}_])`, 'giu'),
      (m, pre, tag) => `${pre}<span class="mention">${tag}</span>`);
  }
  return {
    id: Number(row.id), task_id: Number(row.task_id), user_id: Number(row.user_id),
    author_name: row.author_name, author_role: row.author_role,
    body: row.body, // raw text: insert with textContent
    body_html: html.replace(/\r\n|\r|\n/g, '<br>'), // already escaped: safe for innerHTML
    created_at: row.created_at,
    time_label: fmtTime(row.created_at),
  };
}

/** Names that get highlighted when written as "@Name": the owner(s) and every client on the project. */
async function highlightNames(projectId) {
  const rows = await db.query(
    `SELECT name FROM users WHERE role = 'owner'
      UNION SELECT u.name FROM project_clients pc JOIN users u ON u.id = pc.client_id WHERE pc.project_id = ?`, [Number(projectId)]);
  return rows.map((r) => r.name).sort((a, b) => b.length - a.length);
}

async function commentRows(taskId, projectId) {
  const rows = await db.query(
    `SELECT c.id, c.task_id, c.user_id, c.body, c.created_at, u.name AS author_name, u.role AS author_role
       FROM comments c JOIN users u ON u.id = c.user_id
      WHERE c.task_id = ? ORDER BY c.created_at ASC, c.id ASC`, [taskId]);
  const names = await highlightNames(projectId);
  return rows.map((r) => presentComment(r, names));
}

/** Task page data: task, comments (oldest first) and what this user may do. Null if no access. */
async function detail(user, taskId) {
  const me = await freshUser(user);
  const task = me ? await find(me, taskId) : null;
  if (!task) return null;
  const can = userCanModify(me, task);
  return {
    task,
    status_label: TASK_STATUS_LABELS[task.status] || task.status,
    comments: await commentRows(taskId, task.project_id),
    mention_options: await mentionables(me, task.project_id),
    can_edit: can, can_change_status: can, can_assign: can,
    assign_options: can ? await assignOptions(me, task.project_id) : [],
    can_comment: true,
  };
}

/** Comments on a task, oldest first. Null if the user cannot see the task. */
async function commentList(user, taskId) {
  const me = await freshUser(user);
  const task = me ? await find(me, taskId) : null;
  if (!task) return null;
  return commentRows(taskId, task.project_id);
}

/** Add a comment (anyone who can see the task, including a client without create rights). */
async function commentAdd(user, taskId, body) {
  const me = await freshUser(user);
  const task = me ? await find(me, taskId) : null;
  if (!task) return fail('not_found');
  const text = typeof body === 'string' ? body.trim() : '';
  if (text === '') return fail('invalid', { body: 'Please write something before posting.' });
  if (len(text) > COMMENT_MAX) return fail('invalid', { body: 'Please keep the comment under 5000 characters.' });
  let id;
  try {
    id = (await db.query('INSERT INTO comments (task_id, user_id, body) VALUES (?, ?, ?)', [taskId, Number(me.id), text])).insertId;
  } catch (e) {
    console.error('[tracker] add comment:', e.message);
    return fail('failed', { _form: MSG_FAILED });
  }
  const comment = presentComment({
    id, task_id: taskId, user_id: Number(me.id), body: text, author_name: me.name, author_role: me.role,
    created_at: await db.scalar('SELECT created_at FROM comments WHERE id = ?', [id]),
  }, await highlightNames(task.project_id));
  const tagged = parseMentions(text, await mentionables(me, task.project_id));
  await mailer.notifyCommentAdded(task, me, comment, tagged);
  return { ok: true, errors: {}, comment };
}

module.exports = {
  TASK_STATUSES, TASK_STATUS_LABELS, MSG_FORBIDDEN, fail, freshUser, projectsForUser, projectClients, board, find, userCanCreate,
  userCanModify, assignOptions, create, importTasks, update, setStatus, assign, detail, commentList, commentAdd,
};
