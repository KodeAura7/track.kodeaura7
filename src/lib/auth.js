'use strict';
const crypto = require('crypto');
const bcrypt = require('bcryptjs');
const db = require('./db');
const { validEmail } = require('./util');

const BCRYPT_COST = 11;
const LOGIN_WINDOW_SECONDS = 600; // 10 minutes
const LOGIN_MAX_PER_EMAIL = 5; // per email + IP pair, so a stranger cannot lock the real user out
const LOGIN_MAX_PER_IP = 20;

const hashPassword = (pw) => bcrypt.hash(pw, BCRYPT_COST);
const fingerprint = (hash) => crypto.createHash('sha256').update(hash).digest('hex');

function safeEqual(a, b) {
  const x = Buffer.from(String(a)); const y = Buffer.from(String(b));
  return x.length === y.length && crypto.timingSafeEqual(x, y);
}

// ---- rate limiting (failed sign-ins are stored in login_attempts)
async function loginIsBlocked(email, ip) {
  const byEmail = await db.scalar(
    'SELECT COUNT(*) FROM login_attempts WHERE email = ? AND ip = ? AND attempted_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)',
    [email, ip, LOGIN_WINDOW_SECONDS]);
  if (byEmail >= LOGIN_MAX_PER_EMAIL) return true;
  const byIp = await db.scalar(
    'SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)',
    [ip, LOGIN_WINDOW_SECONDS]);
  return byIp >= LOGIN_MAX_PER_IP;
}

async function loginRecordFailure(email, ip) {
  await db.query('INSERT INTO login_attempts (email, ip) VALUES (?, ?)', [email.slice(0, 190), ip.slice(0, 45)]);
  await db.query('DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
}

const loginClearFailures = (email) => db.query('DELETE FROM login_attempts WHERE email = ?', [email]);

let dummyHash = null;

/**
 * Check credentials. Returns {ok:true,user} or {ok:false,reason:'invalid'|'blocked'|'deactivated'}.
 * 'deactivated' only follows a correct password, so it never reveals which emails exist.
 */
async function attemptLogin(emailIn, password, ip) {
  const email = String(emailIn).trim().toLowerCase();
  if (await loginIsBlocked(email, ip)) return { ok: false, reason: 'blocked' };
  const user = await db.one('SELECT * FROM users WHERE email = ?', [email]);

  // Always run one bcrypt compare so timing does not reveal unknown emails.
  dummyHash = dummyHash || (await hashPassword('not-a-real-password'));
  const match = await bcrypt.compare(password, user ? user.password_hash : dummyHash);
  if (!user || !match) {
    await loginRecordFailure(email, ip);
    return { ok: false, reason: 'invalid' };
  }
  if (Number(user.is_active) !== 1) return { ok: false, reason: 'deactivated' };
  await loginClearFailures(email);
  return { ok: true, user };
}

/** Start the signed-in session (a new session id prevents fixation). */
function loginUser(req, user) {
  return new Promise((resolve, reject) => {
    req.session.regenerate((err) => {
      if (err) return reject(err);
      req.session.userId = Number(user.id);
      req.session.pw = fingerprint(user.password_hash);
      req.session.csrf = crypto.randomBytes(32).toString('hex');
      req.session.startedAt = Date.now();
      resolve();
    });
  });
}

/** The signed-in user row, or null. Reloaded from the DB every request so deactivation is immediate. */
async function loadUser(req) {
  const id = req.session && req.session.userId;
  if (!Number.isInteger(id)) return null;
  const row = await db.one(
    'SELECT id, role, name, email, is_active, can_create_tasks, password_hash FROM users WHERE id = ?', [id]);
  // A password reset invalidates sessions opened with the old password.
  const ok = row && Number(row.is_active) === 1 && safeEqual(fingerprint(row.password_hash), req.session.pw || '');
  if (!ok) return null;
  delete row.password_hash;
  return row;
}

function validLoginInput(email, password) {
  if (email === '') return 'Please enter your email.';
  if (!validEmail(email) || email.length > 190) return "That email doesn't look right. Please check it.";
  if (password === '' || password.length > 1024) return 'Please enter your password.';
  return null;
}

module.exports = {
  hashPassword, fingerprint, safeEqual, attemptLogin, loginUser, loadUser, validLoginInput, loginClearFailures,
  BCRYPT_COST,
};
