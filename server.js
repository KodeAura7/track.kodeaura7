'use strict';
const session = require('express-session');
const MySQLStore = require('express-mysql-session')(session);
const config = require('./src/lib/config');
const db = require('./src/lib/db');
const { createApp } = require('./src/app');

if (!config.sessionSecret || config.sessionSecret.length < 32) {
  console.error('SESSION_SECRET is missing or too short (use at least 32 random characters). See .env.example.');
  process.exit(1);
}
if (!config.db.database || !config.db.user) {
  console.error('Database settings are missing (DB_NAME, DB_USER, DB_PASS). See .env.example.');
  process.exit(1);
}

const store = new MySQLStore({ clearExpired: true, checkExpirationInterval: 900000, expiration: 8 * 60 * 60 * 1000 }, db.getPool());
const app = createApp({ sessionStore: store });
app.listen(config.port, () => console.log(`KodeAura7 Tracker listening on port ${config.port}`));
