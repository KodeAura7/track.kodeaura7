'use strict';
// Runs at startup: creates any missing tables (sql/schema.sql is safe to run repeatedly) and, if no owner
// exists yet and OWNER_EMAIL / OWNER_PASSWORD are set, creates the owner login.
const fs = require('fs');
const path = require('path');
const config = require('./config');
const db = require('./db');
const { hashPassword } = require('./auth');
const { validEmail } = require('./util');

async function ensureSchema() {
  const sql = fs.readFileSync(path.join(config.root, 'sql', 'schema.sql'), 'utf8')
    .split('\n').filter((l) => !l.trim().startsWith('--')).join('\n');
  for (const stmt of sql.split(';').map((s) => s.trim()).filter(Boolean)) {
    await db.getPool().query(stmt);
  }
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

async function runSetup() {
  await ensureSchema();
  await ensureOwner();
}

module.exports = { runSetup, ensureSchema, ensureOwner };
