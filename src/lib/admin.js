'use strict';
/**
 * Owner admin logic: clients and projects. No HTTP in here. Every function returns
 * {ok, errors:{field:message}, ...}; the '_form' key holds an error for the whole form.
 * Callers must already have passed requireOwner().
 */
const db = require('./db');
const { hashPassword } = require('./auth');
const { len, str, validEmail } = require('./util');

const PASSWORD_MIN = 8;
const PASSWORD_MAX = 72; // bcrypt ignores everything after 72 bytes, so refuse longer ones
const PROJECT_STATUSES = ['active', 'on_hold', 'completed', 'archived'];
const MSG_EMAIL_TAKEN = 'That email is already in use. Please use a different one.';

/** A form value (undefined, '3', or ['3','4']) as a list of unique positive ints. */
function idList(v) {
  const arr = Array.isArray(v) ? v : (v === undefined || v === null || v === '' ? [] : [v]);
  return [...new Set(arr.map((x) => (typeof x === 'number' ? x : (typeof x === 'string' && /^\d{1,9}$/.test(x) ? parseInt(x, 10) : 0))).filter((n) => n > 0))];
}

/** Make `clientIds` exactly the clients of the project. Clients taken off the project lose their tasks' assignment. */
async function setProjectClients(conn, projectId, clientIds) {
  const current = (await db.query('SELECT client_id FROM project_clients WHERE project_id = ?', [projectId], conn)).map((r) => Number(r.client_id));
  for (const id of clientIds.filter((c) => !current.includes(c))) {
    await db.query('INSERT IGNORE INTO project_clients (project_id, client_id) VALUES (?, ?)', [projectId, id], conn);
  }
  for (const id of current.filter((c) => !clientIds.includes(c))) {
    await db.query('DELETE FROM project_clients WHERE project_id = ? AND client_id = ?', [projectId, id], conn);
    await db.query('UPDATE tasks SET assignee_user_id = NULL WHERE project_id = ? AND assignee_user_id = ?', [projectId, id], conn);
  }
}

/** Make `projectIds` exactly the projects of the client. */
async function setClientProjects(conn, clientId, projectIds) {
  const current = (await db.query('SELECT project_id FROM project_clients WHERE client_id = ?', [clientId], conn)).map((r) => Number(r.project_id));
  for (const id of projectIds.filter((p) => !current.includes(p))) {
    await db.query('INSERT IGNORE INTO project_clients (project_id, client_id) VALUES (?, ?)', [id, clientId], conn);
  }
  for (const id of current.filter((p) => !projectIds.includes(p))) {
    await db.query('DELETE FROM project_clients WHERE project_id = ? AND client_id = ?', [id, clientId], conn);
    await db.query('UPDATE tasks SET assignee_user_id = NULL WHERE project_id = ? AND assignee_user_id = ?', [id, clientId], conn);
  }
}

async function validProjectIds(ids) {
  if (!ids.length) return [];
  const rows = await db.query(`SELECT id FROM projects WHERE id IN (${ids.map(() => '?').join(',')})`, ids);
  return rows.map((r) => Number(r.id));
}

const projectNames = async (ids) => (ids.length
  ? (await db.query(`SELECT name FROM projects WHERE id IN (${ids.map(() => '?').join(',')}) ORDER BY name`, ids)).map((r) => r.name) : []);

const fail = (errors, extra = {}) => ({ ok: false, errors, ...extra });
const isDuplicate = (e) => e && (e.code === 'ER_DUP_ENTRY' || e.errno === 1062);

function passwordErrors(password) {
  const bytes = Buffer.byteLength(password, 'utf8');
  if (bytes < PASSWORD_MIN) return { password: 'The password needs at least 8 characters.' };
  if (bytes > PASSWORD_MAX) return { password: 'Please keep the password under 72 characters.' };
  return {};
}

/** Trim and check name / company / email. Returns [cleanValues, errors]. */
async function validateClient(input, ignoreId) {
  const name = str(input.name).trim();
  const company = str(input.company).trim();
  const email = str(input.email).trim().toLowerCase();
  const errors = {};
  if (name === '') errors.name = 'Please enter a name.';
  else if (len(name) > 150) errors.name = 'Please keep the name under 150 characters.';
  if (len(company) > 150) errors.company = 'Please keep the company under 150 characters.';
  if (email === '' || email.length > 190 || !validEmail(email)) errors.email = 'Please enter a valid email.';
  else if (await db.one('SELECT 1 FROM users WHERE email = ? AND id <> ?', [email, ignoreId || 0])) errors.email = MSG_EMAIL_TAKEN;
  return [{ name, company: company === '' ? null : company, email }, errors];
}

async function findClient(id) {
  const row = await db.one(
    "SELECT id, name, company, email, is_active, can_create_tasks, created_at FROM users WHERE id = ? AND role = 'client'", [id]);
  if (!row) return null;
  row.project_ids = (await db.query('SELECT project_id FROM project_clients WHERE client_id = ?', [id])).map((r) => Number(r.project_id));
  return row;
}

const listClients = () => db.query(
  `SELECT u.id, u.name, u.company, u.email, u.is_active, u.can_create_tasks, u.created_at,
          (SELECT COUNT(*) FROM project_clients pc WHERE pc.client_id = u.id) AS project_count,
          (SELECT GROUP_CONCAT(p.name ORDER BY p.name SEPARATOR ', ') FROM project_clients pc JOIN projects p ON p.id = pc.project_id WHERE pc.client_id = u.id) AS project_names
     FROM users u WHERE u.role = 'client' ORDER BY u.is_active DESC, u.name ASC, u.id ASC`);

async function createClient(input) {
  const [clean, errors] = await validateClient(input, null);
  const password = str(input.password);
  Object.assign(errors, passwordErrors(password));
  const projectIds = await validProjectIds(idList(input.project_ids));
  if (Object.keys(errors).length) return fail(errors);
  try {
    const hash = await hashPassword(password);
    const id = await db.transaction(async (conn) => {
      const res = await db.query(
        "INSERT INTO users (role, name, company, email, password_hash, is_active, can_create_tasks) VALUES ('client', ?, ?, ?, ?, 1, 0)",
        [clean.name, clean.company, clean.email, hash], conn);
      await setClientProjects(conn, res.insertId, projectIds);
      return res.insertId;
    });
    return { ok: true, errors: {}, id, client: clean, projects: await projectNames(projectIds) };
  } catch (e) {
    if (isDuplicate(e)) return fail({ email: MSG_EMAIL_TAKEN }); // two submits racing past the check above
    console.error('[tracker] create client:', e.message);
    return fail({ _form: "We couldn't add the client. Please try again." });
  }
}

/** Edit name, company, email and (when the form sends `projects_present`) which projects the client is on. Null if not found. */
async function updateClient(id, input) {
  const before = await findClient(id);
  if (!before) return null;
  const [clean, errors] = await validateClient(input, id);
  if (Object.keys(errors).length) return fail(errors);
  const setProjects = input.projects_present !== undefined || input.project_ids !== undefined;
  const projectIds = setProjects ? await validProjectIds(idList(input.project_ids)) : null;
  try {
    await db.transaction(async (conn) => {
      await db.query("UPDATE users SET name = ?, company = ?, email = ? WHERE id = ? AND role = 'client'",
        [clean.name, clean.company, clean.email, id], conn);
      if (projectIds) await setClientProjects(conn, id, projectIds);
    });
  } catch (e) {
    if (isDuplicate(e)) return fail({ email: MSG_EMAIL_TAKEN });
    console.error('[tracker] update client:', e.message);
    return fail({ _form: "We couldn't save your changes. Please try again." });
  }
  return { ok: true, errors: {}, client: await findClient(id), before, projects: projectIds ? await projectNames(projectIds) : null };
}

/** Owner types a new password. The old hash is overwritten, so the old password (and any open session) stops working. */
async function resetClientPassword(id, password) {
  const client = await findClient(id);
  if (!client) return null;
  const errors = passwordErrors(password);
  if (Object.keys(errors).length) return fail(errors, { client });
  try {
    await db.query("UPDATE users SET password_hash = ? WHERE id = ? AND role = 'client'", [await hashPassword(password), id]);
    await db.query('DELETE FROM login_attempts WHERE email = ?', [client.email]); // also lifts any sign-in lock
  } catch (e) {
    console.error('[tracker] reset password:', e.message);
    return fail({ _form: "We couldn't change the password. Please try again." }, { client });
  }
  return { ok: true, errors: {}, client };
}

/** Deactivate or reactivate. actingOwnerId stops the owner switching off their own login. */
async function setClientActive(id, active, actingOwnerId) {
  if (id === actingOwnerId) return fail({ _form: "You can't deactivate your own account." });
  const client = await findClient(id);
  if (!client) return null;
  try {
    await db.query("UPDATE users SET is_active = ? WHERE id = ? AND role = 'client'", [active ? 1 : 0, id]);
  } catch (e) {
    console.error('[tracker] set active:', e.message);
    return fail({ _form: "We couldn't deactivate this client. Please try again." }, { client });
  }
  return { ok: true, errors: {}, client };
}

async function setCanCreateTasks(id, allowed) {
  const client = await findClient(id);
  if (!client) return null;
  try {
    await db.query("UPDATE users SET can_create_tasks = ? WHERE id = ? AND role = 'client'", [allowed ? 1 : 0, id]);
  } catch (e) {
    console.error('[tracker] set can_create_tasks:', e.message);
    return fail({ _form: "We couldn't save your changes. Please try again." }, { client });
  }
  return { ok: true, errors: {}, client };
}

// ---------------------------------------------------------------- projects

/** Returns [cleanValues, errors]. A missing status counts as 'active'. Clients come from `client_ids` (one or several). */
async function validateProject(input) {
  const name = str(input.name).trim();
  const description = str(input.description).trim();
  const status = input.status === undefined ? 'active' : str(input.status);
  const wanted = idList(input.client_ids !== undefined ? input.client_ids : input.client_id);
  const errors = {};
  if (name === '') errors.name = 'Please enter a project name.';
  else if (len(name) > 190) errors.name = 'Please keep the project name under 190 characters.';
  if (len(description) > 5000) errors.description = 'Please keep the description under 5000 characters.';
  let clientIds = [];
  if (wanted.length) {
    clientIds = (await db.query(`SELECT id FROM users WHERE role = 'client' AND id IN (${wanted.map(() => '?').join(',')})`, wanted)).map((r) => Number(r.id));
  }
  if (!clientIds.length || clientIds.length !== wanted.length) errors.client_ids = 'Please choose at least one client for this project.';
  if (!PROJECT_STATUSES.includes(status)) errors.status = 'Please choose a valid status.';
  return [{ name, description: description === '' ? null : description, client_ids: clientIds, status }, errors];
}

async function findProject(id) {
  const row = await db.one(
    `SELECT p.id, p.name, p.description, p.status, p.created_at,
            (SELECT GROUP_CONCAT(u.name ORDER BY u.name SEPARATOR ', ') FROM project_clients pc JOIN users u ON u.id = pc.client_id WHERE pc.project_id = p.id) AS client_name
       FROM projects p WHERE p.id = ?`, [id]);
  if (!row) return null;
  row.client_ids = (await db.query('SELECT client_id FROM project_clients WHERE project_id = ?', [id])).map((r) => Number(r.client_id));
  return row;
}

const listProjects = () => db.query(
  `SELECT p.id, p.name, p.description, p.status, p.created_at,
          (SELECT GROUP_CONCAT(u.name ORDER BY u.name SEPARATOR ', ') FROM project_clients pc JOIN users u ON u.id = pc.client_id WHERE pc.project_id = p.id) AS client_name,
          (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id) AS task_count
     FROM projects p
    ORDER BY p.created_at DESC, p.id DESC`);

const clientNames = async (ids) => (ids.length
  ? (await db.query(`SELECT name FROM users WHERE id IN (${ids.map(() => '?').join(',')}) ORDER BY name`, ids)).map((r) => r.name) : []);

async function createProject(input) {
  const [clean, errors] = await validateProject(input);
  if (Object.keys(errors).length) return fail(errors);
  try {
    const id = await db.transaction(async (conn) => {
      const res = await db.query('INSERT INTO projects (name, description, status) VALUES (?, ?, ?)',
        [clean.name, clean.description, clean.status], conn);
      await setProjectClients(conn, res.insertId, clean.client_ids);
      return res.insertId;
    });
    return { ok: true, errors: {}, id, clients: await clientNames(clean.client_ids), project: clean };
  } catch (e) {
    console.error('[tracker] create project:', e.message);
    return fail({ _form: "We couldn't save your changes. Please try again." });
  }
}

/**
 * Edit a project and its clients. A client taken off the project loses the assignment of their tasks in it.
 * Returns null when not found.
 */
async function updateProject(id, input) {
  const existing = await findProject(id);
  if (!existing) return null;
  const merged = { ...input };
  if (merged.status === undefined) merged.status = existing.status; // an edit that omits status keeps it
  if (merged.client_ids === undefined && merged.client_id === undefined) {
    // The form always sends `clients_present`, so an untouched list means "no clients ticked"; an API call that omits both keeps them.
    merged.client_ids = input.clients_present !== undefined ? [] : existing.client_ids;
  }
  const [clean, errors] = await validateProject(merged);
  if (Object.keys(errors).length) return fail(errors);
  try {
    await db.transaction(async (conn) => {
      await db.query('UPDATE projects SET name = ?, description = ?, status = ? WHERE id = ?',
        [clean.name, clean.description, clean.status, id], conn);
      await setProjectClients(conn, id, clean.client_ids);
    });
  } catch (e) {
    console.error('[tracker] update project:', e.message);
    return fail({ _form: "We couldn't save your changes. Please try again." });
  }
  return { ok: true, errors: {}, clients: await clientNames(clean.client_ids), before: existing, project: clean };
}

module.exports = {
  PASSWORD_MIN, PASSWORD_MAX, PROJECT_STATUSES, findClient, listClients, createClient, updateClient, resetClientPassword,
  setClientActive, setCanCreateTasks, findProject, listProjects, createProject, updateProject,
};
