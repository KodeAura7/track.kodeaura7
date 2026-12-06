'use strict';
// Settings come from environment variables. For convenience a `.env` file in the project root is read too
// (simple KEY=VALUE lines; real environment variables win). `.env` is git-ignored.
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..');

(function loadDotEnv() {
  const file = process.env.KA7_ENV_FILE || path.join(ROOT, '.env');
  if (!fs.existsSync(file)) return;
  for (const raw of fs.readFileSync(file, 'utf8').split(/\r?\n/)) {
    const line = raw.trim();
    if (!line || line.startsWith('#')) continue;
    const i = line.indexOf('=');
    if (i < 1) continue;
    const key = line.slice(0, i).trim();
    let val = line.slice(i + 1).trim();
    if ((val.startsWith('"') && val.endsWith('"')) || (val.startsWith("'") && val.endsWith("'"))) val = val.slice(1, -1);
    if (process.env[key] === undefined) process.env[key] = val;
  }
})();

const env = (k, d) => (process.env[k] !== undefined && process.env[k] !== '' ? process.env[k] : d);

const config = {
  root: ROOT,
  port: parseInt(env('PORT', '3000'), 10),
  // 'production' (default) = secure cookies + HSTS. Set NODE_ENV=development for plain-http local testing.
  production: env('NODE_ENV', 'production') === 'production',
  baseUrl: env('BASE_URL', 'http://localhost:3000').replace(/\/+$/, ''),
  sessionSecret: env('SESSION_SECRET', ''),
  sessionName: env('SESSION_NAME', 'ka7_tracker'),
  db: {
    host: env('DB_HOST', 'localhost'),
    port: parseInt(env('DB_PORT', '3306'), 10),
    socketPath: env('DB_SOCKET', ''), // optional: connect through a Unix socket instead of TCP
    database: env('DB_NAME', ''),
    user: env('DB_USER', ''),
    password: env('DB_PASS', ''),
  },
  // 'smtp' really sends. Anything else = 'log': write each email to storage/mail.log instead.
  mailMode: env('MAIL_MODE', 'log'),
  mailLog: env('MAIL_LOG', path.join(ROOT, 'storage', 'mail.log')),
  smtp: {
    host: env('SMTP_HOST', 'smtp.hostinger.com'),
    port: parseInt(env('SMTP_PORT', '465'), 10),
    secure: env('SMTP_SECURE', 'ssl'), // 'ssl' (465), 'tls' (587 STARTTLS) or 'none'
    user: env('SMTP_USER', ''),
    pass: env('SMTP_PASS', ''),
  },
  mailFrom: { address: env('MAIL_FROM', 'noreply@kodeaura7.in'), name: env('MAIL_FROM_NAME', 'KodeAura7 Tracker') },
  // Times are stored in UTC and shown in this time zone (IANA name).
  timezone: env('TIMEZONE', 'Asia/Kolkata'),
  trustProxy: env('TRUST_PROXY', '1'),
};

module.exports = config;
