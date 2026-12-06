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

const findClient = (id) => db.one(
  "SELECT id, name, company, email, is_active, can_create_tasks, created_at FROM users WHERE id = ? AND role = 'client'", [id]);

const listClients = () => db.query(
  `SELECT u.id, u.name, u.company, u.email, u.is_active, u.can_create_tasks, u.created_at,
          (SELECT COUNT(*) FROM projects p WHERE p.client_id = u.id) AS project_count
     FROM users u WHERE u.role = 'client' ORDER BY u.is_active DESC, u.name ASC, u.id ASC`);

async function createClient(input) {
  const [clean, errors] = await validateClient(input, null);
  const password = str(input.password);
  Object.assign(errors, passwordErrors(password));
  if (Object.keys(errors).length) return fail(errors);
  try {
    const res = await db.query(
      "INSERT INTO users (role, name, company, email, password_hash, is_active, can_create_tasks) VALUES ('client', ?, ?, ?, ?, 1, 0)",
      [clean.name, clean.company, clean.email, await hashPassword(password)]);
    return { ok: true, errors: {}, id: res.insertId, client: clean };
  } catch (e) {
    if (isDuplicate(e)) return fail({ email: MSG_EMAIL_TAKEN }); // two submits racing past the check above
    console.error('[tracker] create client:', e.message);
    return fail({ _form: "We couldn't add the client. Please try again." });
  }
}

/** Edit name, company and email. Returns null when the client does not exist. */
async function updateClient(id, input) {
  if (!(await findClient(id))) return null;
  const [clean, errors] = await validateClient(input, id);
  if (Object.keys(errors).length) return fail(errors);
  try {
    await db.query("UPDATE users SET name = ?, company = ?, email = ? WHERE id = ? AND role = 'client'",
      [clean.name, clean.company, clean.email, id]);
  } catch (e) {
    if (isDuplicate(e)) return fail({ email: MSG_EMAIL_TAKEN });
    console.error('[tracker] update client:', e.message);
    return fail({ _form: "We couldn't save your changes. Please try again." });
  }
  return { ok: true, errors: {}, client: await findClient(id) };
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

/** Returns [cleanValues, errors]. A missing status counts as 'active'. */
async function validateProject(input) {
  const name = str(input.name).trim();
  const description = str(input.description).trim();
  const status = input.status === undefined ? 'active' : str(input.status);
  const raw = input.client_id;
  const clientId = (typeof raw === 'string' && /^\d{1,9}$/.test(raw)) ? parseInt(raw, 10) : (Number.isInteger(raw) ? raw : 0);
  const errors = {};
  if (name === '') errors.name = 'Please enter a project name.';
  else if (len(name) > 190) errors.name = 'Please keep the project name under 190 characters.';
  if (len(description) > 5000) errors.description = 'Please keep the description under 5000 characters.';
  if (clientId <= 0 || !(await findClient(clientId))) errors.client_id = 'Please choose a client for this project.';
  if (!PROJECT_STATUSES.includes(status)) errors.status = 'Please choose a valid status.';
  return [{ name, description: description === '' ? null : description, client_id: clientId, status }, errors];
}

const findProject = (id) => db.one(
  `SELECT p.id, p.client_id, p.name, p.description, p.status, p.created_at, u.name AS client_name
     FROM projects p JOIN users u ON u.id = p.client_id WHERE p.id = ?`, [id]);

const listProjects = () => db.query(
  `SELECT p.id, p.client_id, p.name, p.description, p.status, p.created_at,
          u.name AS client_name, u.company AS client_company,
          (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id) AS task_count
     FROM projects p JOIN users u ON u.id = p.client_id
    ORDER BY p.created_at DESC, p.id DESC`);

async function createProject(input) {
  const [clean, errors] = await validateProject(input);
  if (Object.keys(errors).length) return fail(errors);
  try {
    const res = await db.query('INSERT INTO projects (client_id, name, description, status) VALUES (?, ?, ?, ?)',
      [clean.client_id, clean.name, clean.description, clean.status]);
    return { ok: true, errors: {}, id: res.insertId, client: await findClient(clean.client_id) };
  } catch (e) {
    console.error('[tracker] create project:', e.message);
    return fail({ _form: "We couldn't save your changes. Please try again." });
  }
}

/**
 * Edit a project. If it is moved to a different client, tasks still assigned to the old client are
 * unassigned so no task points at someone outside the project. Returns null when not found.
 */
async function updateProject(id, input) {
  const existing = await findProject(id);
  if (!existing) return null;
  const merged = { ...input };
  if (merged.status === undefined) merged.status = existing.status; // an edit that omits status keeps it
  const [clean, errors] = await validateProject(merged);
  if (Object.keys(errors).length) return fail(errors);
  try {
    await db.transaction(async (conn) => {
      await db.query('UPDATE projects SET client_id = ?, name = ?, description = ?, status = ? WHERE id = ?',
        [clean.client_id, clean.name, clean.description, clean.status, id], conn);
      if (Number(existing.client_id) !== clean.client_id) {
        await db.query('UPDATE tasks SET assignee_user_id = NULL WHERE project_id = ? AND assignee_user_id = ?',
          [id, Number(existing.client_id)], conn);
      }
    });
  } catch (e) {
    console.error('[tracker] update project:', e.message);
    return fail({ _form: "We couldn't save your changes. Please try again." });
  }
  return { ok: true, errors: {}, client: await findClient(clean.client_id) };
}

module.exports = {
  PASSWORD_MIN, PASSWORD_MAX, PROJECT_STATUSES, findClient, listClients, createClient, updateClient, resetClientPassword,
  setClientActive, setCanCreateTasks, findProject, listProjects, createProject, updateProject,
};
