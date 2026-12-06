'use strict';
// Usage: node scripts/create-owner.js "Owner Name" owner@example.com 'password'
// Creates the single owner account. Refuses if an owner already exists. Reads DB settings from .env / environment.
const config = require('../src/lib/config');
const db = require('../src/lib/db');
const { hashPassword } = require('../src/lib/auth');
const { validEmail } = require('../src/lib/util');

(async () => {
  const [name, email, password] = process.argv.slice(2);
  if (!name || !email || !password) { console.error('Usage: node scripts/create-owner.js NAME EMAIL PASSWORD'); process.exit(1); }
  if (!validEmail(email)) { console.error('Invalid email.'); process.exit(1); }
  if (password.length < 10) { console.error('Password must be at least 10 characters.'); process.exit(1); }
  if (!config.db.database) { console.error('Create .env first (see .env.example).'); process.exit(1); }
  try {
    if (Number(await db.scalar("SELECT COUNT(*) FROM users WHERE role = 'owner'")) > 0) {
      console.error('An owner account already exists.'); process.exit(1);
    }
    await db.query("INSERT INTO users (role, name, email, password_hash, is_active, can_create_tasks) VALUES ('owner', ?, ?, ?, 1, 1)",
      [name, email.toLowerCase(), await hashPassword(password)]);
    console.log(`Owner created: ${email}`);
  } finally {
    await db.close();
  }
})().catch((e) => { console.error(e.message); process.exit(1); });
