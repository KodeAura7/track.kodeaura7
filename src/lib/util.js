'use strict';

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/** Number of characters (code points), like PHP mb_strlen. */
const len = (s) => Array.from(String(s)).length;

/** Value as a string; arrays, objects and other odd types count as empty. */
const str = (v) => (typeof v === 'string' ? v : '');

/** Escape for HTML (used where text is built outside EJS). */
function escapeHtml(v) {
  return String(v == null ? '' : v).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

/** int from an int or a digit string; null for anything else. */
function toInt(v) {
  if (typeof v === 'number' && Number.isInteger(v)) return v;
  return typeof v === 'string' && /^\d{1,9}$/.test(v) ? parseInt(v, 10) : null;
}

/** 'YYYY-MM-DD' when it is a real calendar date, else null. */
function parseDate(s) {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(s);
  if (!m) return null;
  const d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3]));
  return d.getUTCFullYear() === +m[1] && d.getUTCMonth() === +m[2] - 1 && d.getUTCDate() === +m[3] ? s : null;
}

const pad = (n) => String(n).padStart(2, '0');
const todayStr = () => { const d = new Date(); return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`; };

/** '2026-03-05' -> '5 Mar' */
const fmtDay = (s) => (s ? `${parseInt(s.slice(8, 10), 10)} ${MONTHS[parseInt(s.slice(5, 7), 10) - 1]}` : '');
/** '2026-03-05' -> '5 Mar 2026' */
const fmtDayYear = (s) => (s ? `${fmtDay(s)} ${s.slice(0, 4)}` : '');
/** '2026-03-05 14:05:00' -> '5 Mar, 14:05' */
const fmtTime = (s) => (s ? `${fmtDay(s.slice(0, 10))}, ${s.slice(11, 16)}` : '');

/** Up to two initials of a name, for avatars. */
function initials(name) {
  const parts = String(name || '').trim().split(/\s+/).filter(Boolean).slice(0, 2);
  const out = parts.map((p) => Array.from(p)[0].toUpperCase()).join('');
  return out || '?';
}

const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
const validEmail = (s) => EMAIL_RE.test(s);

module.exports = { len, str, escapeHtml, toInt, parseDate, todayStr, fmtDay, fmtDayYear, fmtTime, initials, validEmail };
