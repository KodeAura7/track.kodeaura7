'use strict';
const fs = require('fs');
const path = require('path');
const nodemailer = require('nodemailer');
const config = require('./config');
const db = require('./db');
const { fmtDayYear, validEmail } = require('./util');

/** Strip line breaks and control characters so a value can never inject a header or extra line. */
const oneLine = (s) => String(s == null ? '' : s).replace(/[\x00-\x1F\x7F]+/g, ' ').trim();

const taskLink = (id) => `${config.baseUrl}/tasks/${id}`;
const dueText = (d) => (d ? fmtDayYear(d) : 'Not set');
const excerpt = (b) => { const t = String(b).trim(); const a = Array.from(t); return a.length > 200 ? a.slice(0, 200).join('') + '...' : t; };

const FOOTER = '--\nYou are getting this email because you are part of a project on KodeAura7 Tracker.\n'
  + 'Please do not reply to this email. Use the link above instead.\n';

function composeAssigned(task, recipientName, assignedBy) {
  const title = oneLine(task.title);
  return {
    subject: `${oneLine(assignedBy)} gave you a task: ${title}`,
    body: `Hi ${oneLine(recipientName)},\n\n${oneLine(assignedBy)} has assigned a task to you in the project "${oneLine(task.project_name)}".\n\n`
      + `Task: ${title}\nDue: ${dueText(task.due_date)}\n\nOpen the task here:\n${taskLink(task.id)}\n\nThanks,\nKodeAura7 Tracker\n\n${FOOTER}`,
  };
}

function composeComment(task, recipientName, commenter, commentBody) {
  const title = oneLine(task.title);
  return {
    subject: `New comment on "${title}"`,
    body: `Hi ${oneLine(recipientName)},\n\n${oneLine(commenter)} wrote a comment on "${title}" in the project "${oneLine(task.project_name)}":\n\n`
      + `"${excerpt(commentBody)}"\n\nRead it and reply here:\n${taskLink(task.id)}\n\nThanks,\nKodeAura7 Tracker\n\n${FOOTER}`,
  };
}

function composeMention(task, recipientName, commenter, commentBody) {
  const title = oneLine(task.title);
  return {
    subject: `${oneLine(commenter)} mentioned you on "${title}"`,
    body: `Hi ${oneLine(recipientName)},\n\n${oneLine(commenter)} mentioned you in a comment on "${title}" in the project "${oneLine(task.project_name)}":\n\n`
      + `"${excerpt(commentBody)}"\n\nRead it and reply here:\n${taskLink(task.id)}\n\nThanks,\nKodeAura7 Tracker\n\n${FOOTER}`,
  };
}

let transport = null;
function getTransport() {
  if (!transport) {
    const s = config.smtp;
    transport = nodemailer.createTransport({
      host: s.host, port: s.port,
      secure: s.secure === 'ssl',
      ignoreTLS: s.secure === 'none',
      requireTLS: s.secure === 'tls',
      auth: s.user ? { user: s.user, pass: s.pass } : undefined,
      connectionTimeout: 10000, greetingTimeout: 10000, socketTimeout: 15000,
    });
  }
  return transport;
}

async function record(to, subject, status, error) {
  try {
    await db.query('INSERT INTO email_log (to_email, subject, status, error) VALUES (?, ?, ?, ?)',
      [to.slice(0, 190), subject.slice(0, 255), status, error]);
  } catch (e) { console.error('[tracker] email_log:', e.message); }
}

/** Send (or, in log mode, write to storage/mail.log) one email and record the attempt. Never throws. */
async function send(toEmail, toName, subjectIn, body) {
  const to = oneLine(toEmail); const subject = oneLine(subjectIn);
  try {
    if (!validEmail(to)) throw new Error('Invalid recipient address');
    let note = null;
    if (config.mailMode === 'smtp') {
      const info = await getTransport().sendMail({
        from: { name: oneLine(config.mailFrom.name), address: oneLine(config.mailFrom.address) },
        to: { name: oneLine(toName), address: to },
        subject, text: body,
        headers: { 'Auto-Submitted': 'auto-generated' },
      });
      if (!info.accepted || !info.accepted.length || (info.rejected && info.rejected.length)) {
        throw new Error(`Mail server rejected the recipient: ${(info.rejected || []).join(', ') || 'none accepted'} ${info.response || ''}`.slice(0, 300));
      }
      note = `Accepted by the mail server: ${String(info.response || '').slice(0, 120)}`;
    } else {
      fs.mkdirSync(path.dirname(config.mailLog), { recursive: true, mode: 0o750 });
      fs.appendFileSync(config.mailLog, `=== ${new Date().toISOString()} | To: ${to} | Subject: ${subject}\n${body}\n`);
      note = 'Development mode: written to the mail log, not sent.';
    }
    await record(to, subject, 'sent', note);
    return true;
  } catch (e) {
    console.error(`[tracker] mail to ${to} failed:`, e.message);
    await record(to, subject, 'failed', String(e.message).slice(0, 1000));
    return false;
  }
}

const activeUser = (id) => db.one('SELECT id, role, name, email FROM users WHERE id = ? AND is_active = 1', [id]);

/** A task was assigned or reassigned to recipientId by actor. Never emails the actor or a deactivated user. */
async function notifyTaskAssigned(task, actor, recipientId) {
  try {
    if (Number(recipientId) === Number(actor.id)) return;
    const to = await activeUser(recipientId);
    if (!to) return;
    const m = composeAssigned(task, to.name, actor.name);
    await send(to.email, to.name, m.subject, m.body);
  } catch (e) { console.error('[tracker] notifyTaskAssigned:', e.message); }
}

/** Owner comments go to the project's clients, client comments to the owner, and anyone tagged with @Name (taggedIds)
 *  gets a "mentioned you" email as well. Nobody gets two emails for one comment, and the author gets none. */
async function notifyCommentAdded(task, actor, comment, taggedIds = []) {
  try {
    let recipients;
    if (actor.role === 'owner') {
      recipients = await db.query(
        `SELECT u.id, u.name, u.email FROM project_clients pc JOIN users u ON u.id = pc.client_id
          WHERE pc.project_id = ? AND u.is_active = 1`, [Number(task.project_id)]);
    } else {
      const row = await db.one("SELECT id FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1");
      recipients = row ? [await activeUser(row.id)].filter(Boolean) : [];
    }
    const tagged = new Set(taggedIds.map(Number));
    const sentTo = new Set();
    for (const id of tagged) {
      if (id === Number(actor.id)) continue;
      const to = await activeUser(id);
      if (!to) continue;
      const m = composeMention(task, to.name, actor.name, comment.body);
      await send(to.email, to.name, m.subject, m.body);
      sentTo.add(Number(to.id));
    }
    for (const to of recipients) {
      if (Number(to.id) === Number(actor.id) || sentTo.has(Number(to.id))) continue;
      const m = composeComment(task, to.name, actor.name, comment.body);
      await send(to.email, to.name, m.subject, m.body);
    }
  } catch (e) { console.error('[tracker] notifyCommentAdded:', e.message); }
}

module.exports = { send, composeAssigned, composeComment, composeMention, notifyTaskAssigned, notifyCommentAdded, oneLine };
