'use strict';
const mysql = require('mysql2/promise');
const config = require('./config');

let pool = null;

/** Shared connection pool. DATE/TIMESTAMP come back as plain strings ('2026-01-31', '2026-01-31 14:05:00'). */
function getPool() {
  if (!pool) {
    pool = mysql.createPool({
      ...(config.db.socketPath ? { socketPath: config.db.socketPath } : { host: config.db.host, port: config.db.port }),
      user: config.db.user,
      password: config.db.password,
      database: config.db.database,
      charset: 'utf8mb4',
      dateStrings: true,
      waitForConnections: true,
      connectionLimit: 10,
    });
    // Every connection works in UTC, so stored times are unambiguous.
    pool.pool.on('connection', (c) => c.query("SET time_zone = '+00:00'"));
  }
  return pool;
}

/** Prepared statement. Returns rows for SELECT, or the result header (insertId, affectedRows) otherwise. */
async function query(sql, params = [], conn = null) {
  const [rows] = await (conn || getPool()).execute(sql, params);
  return rows;
}

async function one(sql, params = [], conn = null) {
  const rows = await query(sql, params, conn);
  return rows[0] || null;
}

async function scalar(sql, params = [], conn = null) {
  const row = await one(sql, params, conn);
  return row ? Object.values(row)[0] : null;
}

/** Run fn(conn) inside a transaction; rolls back on any error. */
async function transaction(fn) {
  const conn = await getPool().getConnection();
  try {
    await conn.beginTransaction();
    const out = await fn(conn);
    await conn.commit();
    return out;
  } catch (e) {
    try { await conn.rollback(); } catch (_) { /* ignore */ }
    throw e;
  } finally {
    conn.release();
  }
}

async function close() {
  if (pool) { await pool.end(); pool = null; }
}

module.exports = { getPool, query, one, scalar, transaction, close };
