'use strict';
// Runs at startup: creates any missing tables (sql/schema.sql is safe to run repeatedly) and, if no owner
// exists yet and OWNER_EMAIL / OWNER_PASSWORD are set, creates the owner login.
const fs = require('fs');
const path = require('path');
const config = require('./config');
const db = require('./db');
const { hashPassword } = require('./auth');
const { validEmail } = require('./util');

/** Result of the last start-up setup, shown (code only, no secrets) at /healthz. */
const status = { state: 'pending', step: null, code: null, message: null };

async function ensureSchema() {
  const sql = fs.readFileSync(path.join(config.root, 'sql', 'schema.sql'), 'utf8')
    .split('\n').map((l) => l.replace(/\s--\s.*$/, '')).filter((l) => !l.trim().startsWith('--')).join('\n'); // drop comments (they may contain ;)
  for (const stmt of sql.split(';').map((s) => s.trim()).filter(Boolean)) {
    status.step = stmt.slice(0, 60).replace(/\s+/g, ' ');
    await db.getPool().query(stmt);
  }
}

/** One-off upgrades for databases created by an earlier version. Safe to run on every start. */
async function migrate() {
  // v2: a project can have several clients. Move the old single client into project_clients, then clear the legacy column.
  const col = await db.one(
    "SELECT IS_NULLABLE n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projects' AND COLUMN_NAME = 'client_id'");
  if (col && col.n === 'NO') {
    status.step = 'migrate: projects.client_id nullable';
    await db.getPool().query('ALTER TABLE projects MODIFY client_id INT UNSIGNED NULL');
  }
  status.step = 'migrate: project_clients backfill';
  await db.getPool().query('INSERT IGNORE INTO project_clients (project_id, client_id) SELECT id, client_id FROM projects WHERE client_id IS NOT NULL');
  await db.getPool().query('UPDATE projects SET client_id = NULL WHERE client_id IS NOT NULL');
  // Keep the activity log to about a year.
  await db.getPool().query('DELETE FROM activity_log WHERE created_at < DATE_SUB(NOW(), INTERVAL 400 DAY)');
}

async function ensureOwner() {
  const email = (process.env.OWNER_EMAIL || '').trim().toLowerCase();
  const password = process.env.OWNER_PASSWORD || '';
  if (!email && !password) return;
  if (Number(await db.scalar("SELECT COUNT(*) FROM users WHERE role = 'owner'")) > 0) return; // already there: settings are ignored
  if (!validEmail(email) || password.length < 10) {
    console.error('[tracker] OWNER_EMAIL must be a valid email and OWNER_PASSWORD at least 10 characters. Owner not created.');
    return;
  }
  const name = (process.env.OWNER_NAME || 'KodeAura7').trim().slice(0, 150);
  await db.query("INSERT INTO users (role, name, email, password_hash, is_active, can_create_tasks) VALUES ('owner', ?, ?, ?, 1, 1)",
    [name, email, await hashPassword(password)]);
  console.log(`[tracker] Owner login created for ${email}. Remove OWNER_PASSWORD from the settings now.`);
}

/** Never throws: a setup problem is logged and reported at /healthz, but the site still starts. */
async function runSetup() {
  try {
    await ensureSchema();
    await migrate();
    status.step = 'owner';
    await ensureOwner();
    status.state = 'ok'; status.step = null;
  } catch (e) {
    status.state = 'failed'; status.code = e.code || e.name || 'ERROR'; status.message = String(e.message).slice(0, 300);
    console.error(`[tracker] Setup failed at "${status.step}": ${e.code || ''} ${e.message}`);
    console.error('[tracker] Check DB_HOST, DB_NAME, DB_USER, DB_PASS and that the database user has all privileges.');
  }
}

module.exports = { runSetup, ensureSchema, migrate, ensureOwner, status };
