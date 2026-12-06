'use strict';
// Activity log: who signed in, opened the portal, viewed a page or changed something, and when.
// Logging never breaks the request: a failure is only written to the server log.
const db = require('./db');

const CATEGORIES = { access: 'Sign-ins', view: 'Page views', change: 'Changes' };
const PAGE_SIZE = 50;

const clip = (s, n) => String(s == null ? '' : s).replace(/[\x00-\x1F\x7F]+/g, ' ').slice(0, n);

/**
 * Record one event.
 * who: the user row (id, name, role), or a plain label (e.g. an email that failed to sign in) via opts.label.
 */
async function log(req, category, action, summary, opts = {}) {
  try {
    const user = opts.user || (req && req.user) || null;
    await db.query(
      `INSERT INTO activity_log (user_id, user_name, user_role, category, action, summary, project_id, task_id, ip, user_agent)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
      [user ? Number(user.id) : null, clip(user ? user.name : (opts.label || 'Unknown'), 190), user ? user.role : null,
        category, action, clip(summary, 600), opts.projectId || null, opts.taskId || null,
        req && req.ip ? clip(String(req.ip).replace(/^::ffff:/, ''), 45) : null, req && req.get ? clip(req.get('user-agent') || '', 255) : null]);
  } catch (e) {
    console.error('[tracker] activity log:', e.message);
  }
}

/** One page of the log, newest first. filters: {userId, category, page}. */
async function list({ userId, category, page = 1 } = {}) {
  const where = []; const params = [];
  if (userId) { where.push('user_id = ?'); params.push(Number(userId)); }
  if (category && CATEGORIES[category]) { where.push('category = ?'); params.push(category); }
  const w = where.length ? `WHERE ${where.join(' AND ')}` : '';
  const total = Number(await db.scalar(`SELECT COUNT(*) FROM activity_log ${w}`, params));
  const pages = Math.max(1, Math.ceil(total / PAGE_SIZE));
  const p = Math.min(Math.max(1, Number(page) || 1), pages);
  // LIMIT/OFFSET are numbers we computed ourselves, so they are safe to inline.
  const rows = await db.query(
    `SELECT id, created_at, user_id, user_name, user_role, category, action, summary, project_id, task_id, ip, user_agent
       FROM activity_log ${w} ORDER BY id DESC LIMIT ${PAGE_SIZE} OFFSET ${(p - 1) * PAGE_SIZE}`, params);
  return { rows, total, page: p, pages };
}

const logUsers = () => db.query(
  'SELECT DISTINCT user_id AS id, user_name AS name FROM activity_log WHERE user_id IS NOT NULL ORDER BY user_name');

module.exports = { log, list, logUsers, CATEGORIES, PAGE_SIZE };
