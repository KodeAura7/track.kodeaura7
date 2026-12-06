'use strict';
const session = require('express-session');
const MySQLStore = require('express-mysql-session')(session);
const config = require('./src/lib/config');
const db = require('./src/lib/db');
const { createApp } = require('./src/app');
const { runSetup } = require('./src/lib/setup');

if (!config.sessionSecret || config.sessionSecret.length < 32) {
  console.error('SESSION_SECRET is missing or too short (use at least 32 random characters). See .env.example.');
  process.exit(1);
}
if (!config.db.database || !config.db.user) {
  console.error('Database settings are missing (DB_NAME, DB_USER, DB_PASS). See .env.example.');
  process.exit(1);
}

process.on('unhandledRejection', (e) => console.error('[tracker] unhandled rejection:', e));
process.on('uncaughtException', (e) => { console.error('[tracker] fatal:', e); process.exit(1); });

(async () => {
  try {
    await runSetup(); // create missing tables, and the owner login if OWNER_* settings are present
  } catch (e) {
    console.error('[tracker] Setup failed - check DB_HOST, DB_NAME, DB_USER, DB_PASS and that the database user has all privileges:', e.message);
    process.exit(1);
  }
  const store = new MySQLStore({ clearExpired: true, checkExpirationInterval: 900000, expiration: 8 * 60 * 60 * 1000 }, db.getPool());
  store.onReady().catch((e) => console.error('[tracker] Session store could not reach the database:', e.message));
  const app = createApp({ sessionStore: store });
  app.listen(config.port, '0.0.0.0', () => console.log(`KodeAura7 Tracker listening on port ${config.port}`));
})();
