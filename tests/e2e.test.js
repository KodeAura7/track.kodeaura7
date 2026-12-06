'use strict';
// End-to-end test against a real (private, local) MySQL database. It WIPES that database.
// Run: KA7_ENV_FILE=tests/local.env node --test tests/
const path = require('path');
const fs = require('fs');
process.env.KA7_ENV_FILE = process.env.KA7_ENV_FILE || path.join(__dirname, 'local.env');
const test = require('node:test');
const assert = require('node:assert/strict');
const config = require('../src/lib/config');
const db = require('../src/lib/db');
const { hashPassword } = require('../src/lib/auth');
const { createApp } = require('../src/app');

if (!/test|node/.test(config.db.database)) throw new Error('Refusing to wipe a database that does not look like a test one.');

let server; let base;

/** Tiny browser: keeps cookies, follows no redirects, remembers the CSRF token of the last page. */
class Browser {
  constructor() { this.cookie = ''; this.csrf = ''; }
  async req(method, url, { form, json, headers = {}, csrf = true } = {}) {
    const h = { ...headers, Cookie: this.cookie };
    let bodyData;
    if (form) {
      h['Content-Type'] = 'application/x-www-form-urlencoded';
      const params = new URLSearchParams();
      for (const [k, v] of Object.entries(csrf ? { _csrf: this.csrf, ...form } : form)) (Array.isArray(v) ? v : [v]).forEach((x) => params.append(k, x)); // arrays = repeated fields, like a browser
      bodyData = params.toString();
    }
    if (json) { h['Content-Type'] = 'application/json'; h.Accept = 'application/json'; if (csrf) h['X-CSRF-Token'] = this.csrf; bodyData = JSON.stringify(json); }
    const res = await fetch(base + url, { method, headers: h, body: bodyData, redirect: 'manual' });
    const set = res.headers.getSetCookie ? res.headers.getSetCookie() : [];
    for (const c of set) { const [kv] = c.split(';'); const [k] = kv.split('='); this.cookie = this.cookie.split('; ').filter((x) => x && !x.startsWith(k + '=')).concat(kv).join('; '); }
    const text = await res.text();
    const m = /name="_csrf" value="([a-f0-9]+)"/.exec(text) || /data-csrf="([a-f0-9]+)"/.exec(text);
    if (m) this.csrf = m[1];
    let data = null; try { data = JSON.parse(text); } catch (_) { /* html */ }
    return { status: res.status, text, data, location: res.headers.get('location') };
  }
  get(url, o) { return this.req('GET', url, o); }
  post(url, form, o) { return this.req('POST', url, { form, ...o }); }
  api(method, url, json, o) { return this.req(method, url, { json, ...o }); }
  async login(email, password) { await this.get('/login'); return this.post('/login', { email, password }); }
}

const MAIL = config.mailLog;
const mailLog = () => (fs.existsSync(MAIL) ? fs.readFileSync(MAIL, 'utf8') : '');

test.before(async () => {
  const setup = require('../src/lib/setup');
  await setup.runSetup(); // creates the tables on an empty database, exactly as at server start
  assert.equal(setup.status.state, 'ok', 'setup failed: ' + setup.status.code);
  for (const t of ['comments', 'tasks', 'projects', 'login_attempts', 'email_log', 'users']) await db.query(`DELETE FROM ${t}`);
  await db.query("INSERT INTO users (role,name,email,password_hash,can_create_tasks) VALUES ('owner','Test Owner','owner@test.local',?,1)",
    [await hashPassword('OwnerPass123!')]);
  fs.mkdirSync(path.dirname(MAIL), { recursive: true }); fs.writeFileSync(MAIL, '');
  server = createApp().listen(0);
  base = `http://127.0.0.1:${server.address().port}`;
});
test.after(async () => { server.close(); await db.close(); });

const S = {}; // shared state across the ordered tests below

test('anonymous users are sent to login; headers are set', async () => {
  const b = new Browser();
  const r = await b.get('/projects');
  assert.equal(r.status, 303); assert.equal(r.location, '/login');
  const l = await b.get('/login');
  assert.equal(l.status, 200);
  assert.match(l.text, /Sign in/);
  const res = await fetch(base + '/login');
  assert.equal(res.headers.get('x-frame-options'), 'DENY');
  assert.ok(res.headers.get('content-security-policy'));
  assert.equal(res.headers.get('x-powered-by'), null);
});

test('POST without a CSRF token is refused', async () => {
  const b = new Browser(); await b.get('/login');
  const r = await b.post('/login', { email: 'owner@test.local', password: 'OwnerPass123!' }, { csrf: false });
  assert.equal(r.status, 419);
});

test('wrong password is refused, correct one signs in', async () => {
  const b = new Browser();
  let r = await b.login('owner@test.local', 'nope-nope');
  assert.equal(r.status, 401); assert.match(r.text, /not correct/);
  r = await b.post('/login', { email: '', password: 'x' });
  assert.equal(r.status, 422);
  r = await b.post('/login', { email: 'owner@test.local', password: 'OwnerPass123!' });
  assert.equal(r.status, 303); assert.equal(r.location, '/projects');
  S.owner = b;
  r = await b.get('/projects');
  assert.equal(r.status, 200); assert.match(r.text, /No projects yet/);
});

test('login is rate limited after repeated failures', async () => {
  const b = new Browser(); await b.get('/login');
  let last;
  for (let i = 0; i < 6; i++) last = await b.post('/login', { email: 'rate@test.local', password: 'wrong-wrong' });
  assert.equal(last.status, 429);
  await db.query('DELETE FROM login_attempts');
});

test('owner creates clients and projects (validation + duplicates)', async () => {
  const o = S.owner;
  await o.get('/admin/clients/new');
  let r = await o.post('/admin/clients', { name: '', email: 'bad', password: 'short' });
  assert.equal(r.status, 422); assert.match(r.text, /Please enter a name/); assert.match(r.text, /valid email/); assert.match(r.text, /at least 8/);
  r = await o.post('/admin/clients', { name: 'Alice Client', company: 'Alice Co', email: 'Alice@Test.local', password: 'AlicePass123' });
  assert.equal(r.status, 303);
  r = await o.post('/admin/clients', { name: 'Bob Client', email: 'bob@test.local', password: 'BobPass12345' });
  assert.equal(r.status, 303);
  r = await o.post('/admin/clients', { name: 'Dup', email: 'alice@test.local', password: 'AlicePass123' });
  assert.equal(r.status, 422); assert.match(r.text, /already in use/);
  S.alice = (await db.one("SELECT id FROM users WHERE email='alice@test.local'")).id;
  S.bob = (await db.one("SELECT id FROM users WHERE email='bob@test.local'")).id;
  r = await o.post('/admin/projects', { name: '', client_ids: [] });
  assert.equal(r.status, 422);
  r = await o.post('/admin/projects', { name: 'Alice Site', client_ids: String(S.alice), description: 'Website build' });
  assert.equal(r.status, 303);
  r = await o.post('/admin/projects', { name: 'Bob App', client_ids: String(S.bob) });
  assert.equal(r.status, 303);
  S.aliceProj = (await db.one("SELECT id FROM projects WHERE name='Alice Site'")).id;
  S.bobProj = (await db.one("SELECT id FROM projects WHERE name='Bob App'")).id;
  r = await o.get('/admin/clients');
  assert.match(r.text, /Alice Client/); assert.match(r.text, /Bob Client/);
  r = await o.get('/admin/projects');
  assert.match(r.text, /Alice Site/);
});

test('owner creates tasks; assigning to the client emails the client', async () => {
  const o = S.owner;
  await o.get(`/projects/${S.aliceProj}`);
  let r = await o.api('POST', `/api/projects/${S.aliceProj}/tasks`, { title: '' });
  assert.equal(r.status, 422); assert.ok(r.data.errors.title);
  r = await o.api('POST', `/api/projects/${S.aliceProj}/tasks`, { title: 'Design home page', description: 'Hero + footer', due_date: '2026-12-31' });
  assert.equal(r.status, 201); S.t1 = r.data.task.id;
  assert.equal(r.data.task.status, 'todo');
  r = await o.api('POST', `/api/projects/${S.aliceProj}/tasks`, { title: 'Second', due_date: '2026-02-30' });
  assert.equal(r.status, 422); assert.ok(r.data.errors.due_date);
  r = await o.api('POST', `/api/projects/${S.aliceProj}/tasks`, { title: 'Write copy', assignee_user_id: S.alice });
  assert.equal(r.status, 201); S.t2 = r.data.task.id;
  assert.match(mailLog(), /To: alice@test.local \| Subject: Test Owner gave you a task: Write copy/);
  r = await o.api('POST', `/api/projects/${S.aliceProj}/tasks`, { title: 'Bad assign', assignee_user_id: S.bob });
  assert.equal(r.status, 422);
  const bobTask = await o.api('POST', `/api/projects/${S.bobProj}/tasks`, { title: 'Bob secret task' });
  S.bobTask = bobTask.data.task.id;
});

test('board has four columns; status moves keep positions in order', async () => {
  const o = S.owner;
  let r = await o.get(`/api/projects/${S.aliceProj}/board`, { headers: { Accept: 'application/json' } });
  assert.deepEqual(Object.keys(r.data.columns), ['todo', 'in_progress', 'waiting_on_client', 'done']);
  r = await o.api('POST', `/api/tasks/${S.t1}/status`, { status: 'in_progress' });
  assert.equal(r.status, 200); assert.equal(r.data.task.status, 'in_progress');
  r = await o.api('POST', `/api/tasks/${S.t2}/status`, { status: 'in_progress', position: 0 });
  r = await o.get(`/api/projects/${S.aliceProj}/board`);
  assert.deepEqual(r.data.columns.in_progress.tasks.map((t) => t.id), [S.t2, S.t1]);
  r = await o.api('POST', `/api/tasks/${S.t1}/status`, { status: 'nonsense' });
  assert.equal(r.status, 422);
  for (const s of ['waiting_on_client', 'done', 'todo']) {
    r = await o.api('POST', `/api/tasks/${S.t1}/status`, { status: s });
    assert.equal(r.data.task.status, s);
  }
  r = await o.get(`/projects/${S.aliceProj}?view=list`);
  assert.match(r.text, /Design home page/); assert.match(r.text, /id="list-view"/);
});

test('client sees only their own projects; other links are blocked', async () => {
  const a = new Browser();
  let r = await a.login('alice@test.local', 'AlicePass123');
  assert.equal(r.status, 303);
  r = await a.get('/projects');
  assert.match(r.text, /Alice Site/); assert.doesNotMatch(r.text, /Bob App/);
  r = await a.get(`/projects/${S.bobProj}`); assert.equal(r.status, 404);
  r = await a.get(`/tasks/${S.bobTask}`); assert.equal(r.status, 404);
  r = await a.api('GET', `/api/tasks/${S.bobTask}`); assert.equal(r.status, 404);
  r = await a.api('POST', `/api/tasks/${S.bobTask}/status`, { status: 'done' }); assert.equal(r.status, 404);
  r = await a.api('POST', `/api/tasks/${S.bobTask}/comments`, { body: 'hi' }); assert.equal(r.status, 404);
  r = await a.api('GET', `/api/tasks/${S.bobTask}/comments`); assert.equal(r.status, 404);
  r = await a.get('/admin/clients'); assert.equal(r.status, 403);
  r = await a.get('/admin/projects/new'); assert.equal(r.status, 403);
  assert.equal((await db.one('SELECT status FROM tasks WHERE id=?', [S.bobTask])).status, 'todo');
  S.alice_b = a;
});

test('client cannot create tasks until the owner allows it', async () => {
  const a = S.alice_b;
  await a.get(`/projects/${S.aliceProj}`);
  let r = await a.api('POST', `/api/projects/${S.aliceProj}/tasks`, { title: 'Sneaky' });
  assert.equal(r.status, 403);
  assert.doesNotMatch((await a.get(`/projects/${S.aliceProj}`)).text, /id="new-task-btn"/);
  // owner switches the permission on (the form posts a hidden 0 first, then the checkbox 1)
  const body = `_csrf=${S.owner.csrf}&can_create_tasks=0&can_create_tasks=1`;
  const res = await fetch(`${base}/admin/clients/${S.alice}/can-create`, {
    method: 'POST', redirect: 'manual', body, headers: { 'Content-Type': 'application/x-www-form-urlencoded', Cookie: S.owner.cookie } });
  assert.equal(res.status, 303);
  assert.equal(Number((await db.one('SELECT can_create_tasks c FROM users WHERE id=?', [S.alice])).c), 1);
  assert.match((await a.get(`/projects/${S.aliceProj}`)).text, /id="new-task-btn"/);
  r = await a.api('POST', `/api/projects/${S.aliceProj}/tasks`, { title: 'Client task' });
  assert.equal(r.status, 201); S.ct = r.data.task.id;
  r = await a.api('POST', `/api/projects/${S.aliceProj}/tasks`, { title: 'Bad', assignee_user_id: S.alice });
  assert.equal(r.status, 422, 'a client may only assign to the owner');
});

test('client hands a task back to the owner, owner gets an email; client cannot assign elsewhere', async () => {
  const a = S.alice_b;
  mailBefore = mailLog().length;
  let r = await a.api('POST', `/api/tasks/${S.t2}/assign`, { assignee_user_id: S.bob });
  assert.equal(r.status, 403, 'a client may only hand back to the owner');
  const owner = (await db.one("SELECT id FROM users WHERE role='owner'")).id;
  r = await a.api('POST', `/api/tasks/${S.t2}/assign`, { assignee_user_id: owner });
  assert.equal(r.status, 200); assert.equal(r.data.changed, true);
  assert.match(mailLog().slice(mailBefore), /To: owner@test.local \| Subject: Alice Client gave you a task: Write copy/);
  r = await a.api('POST', `/api/tasks/${S.t2}/assign`, { assignee_user_id: owner });
  assert.equal(r.status, 403, 'the task is no longer theirs to change');
});
let mailBefore = 0;

test('comments: validation, escaping, and emails to the other party only', async () => {
  const o = S.owner; const a = S.alice_b;
  let r = await o.api('POST', `/api/tasks/${S.t1}/comments`, { body: '   ' });
  assert.equal(r.status, 422);
  const before = mailLog().length;
  r = await o.api('POST', `/api/tasks/${S.t1}/comments`, { body: 'Hello <b>there</b>\nline 2' });
  assert.equal(r.status, 201);
  assert.equal(r.data.comment.body_html, 'Hello &lt;b&gt;there&lt;/b&gt;<br>line 2');
  assert.match(mailLog().slice(before), /To: alice@test.local \| Subject: New comment on "Design home page"/);
  const before2 = mailLog().length;
  r = await a.api('POST', `/api/tasks/${S.t1}/comments`, { body: 'Thanks!' });
  assert.equal(r.status, 201);
  assert.match(mailLog().slice(before2), /To: owner@test.local/);
  assert.doesNotMatch(mailLog().slice(before2), /To: alice@test.local/);
  r = await a.get(`/tasks/${S.t1}`);
  assert.equal(r.status, 200); assert.match(r.text, /Hello &lt;b&gt;there&lt;\/b&gt;/); assert.doesNotMatch(r.text, /Hello <b>/);
  const log = await db.query('SELECT status FROM email_log');
  assert.ok(log.length >= 3 && log.every((x) => x.status === 'sent'));
});

test('comments: @Name tags notify the tagged person once, highlight, and ignore people outside the project', async () => {
  const o = S.owner; const a = S.alice_b;
  const aliceName = (await db.one('SELECT name FROM users WHERE id = ?', [S.alice])).name;
  const before = mailLog().length;
  let r = await o.api('POST', `/api/tasks/${S.t1}/comments`, { body: `Please check this @${aliceName.toUpperCase()}, thanks` });
  assert.equal(r.status, 201);
  assert.match(r.data.comment.body_html, /<span class="mention">@/);
  const sent = mailLog().slice(before);
  assert.match(sent, /To: alice@test.local \| Subject: Test Owner mentioned you on "Design home page"/);
  assert.equal((sent.match(/To: alice@test.local/g) || []).length, 1); // no second "new comment" email
  const before2 = mailLog().length;
  r = await o.api('POST', `/api/tasks/${S.t1}/comments`, { body: 'Hey @Bob Client, ignore this' }); // Bob is not on this project
  assert.equal(r.status, 201);
  assert.doesNotMatch(mailLog().slice(before2), /To: bob@test.local/);
  assert.doesNotMatch(r.data.comment.body_html, /class="mention"/);
  r = await a.api('POST', `/api/tasks/${S.t1}/comments`, { body: 'Question for @Test Owner' });
  assert.equal(r.status, 201);
  assert.match(mailLog().slice(before2), /To: owner@test.local \| Subject: .* mentioned you on "Design home page"/);
  r = await a.get(`/tasks/${S.t1}`);
  assert.match(r.text, /data-mentions="[^"]*Test Owner/);
});

test('client can only edit tasks that are theirs', async () => {
  const a = S.alice_b;
  let r = await a.api('POST', `/api/tasks/${S.t1}`, { title: 'Hacked' });
  assert.equal(r.status, 403);
  r = await a.api('POST', `/api/tasks/${S.ct}`, { title: 'Client task v2', due_date: '2027-01-15' });
  assert.equal(r.status, 200); assert.equal(r.data.task.due_date, '2027-01-15');
});

test('owner resets a password: old one stops working, open session ends', async () => {
  const o = S.owner;
  let r = await o.post(`/admin/clients/${S.alice}/password`, { password: 'short' });
  assert.equal(r.status, 303);
  assert.equal((await S.alice_b.get('/projects')).status, 200);
  r = await o.post(`/admin/clients/${S.alice}/password`, { password: 'BrandNewPass99' });
  assert.equal(r.status, 303);
  assert.equal((await S.alice_b.get('/projects')).status, 303, 'old session is signed out');
  assert.equal((await new Browser().login('alice@test.local', 'AlicePass123')).status, 401);
  const b = new Browser();
  assert.equal((await b.login('alice@test.local', 'BrandNewPass99')).status, 303);
  S.alice_b = b;
});

test('deactivated client is locked out at once; reactivating restores access', async () => {
  const o = S.owner;
  await o.post(`/admin/clients/${S.alice}/deactivate`, {});
  assert.equal((await S.alice_b.get('/projects')).status, 303);
  const r = await new Browser().login('alice@test.local', 'BrandNewPass99');
  assert.equal(r.status, 403); assert.match(r.text, /switched off/);
  await o.post(`/admin/clients/${S.alice}/reactivate`, {});
  assert.equal((await new Browser().login('alice@test.local', 'BrandNewPass99')).status, 303);
});

test('owner cannot deactivate self; moving a project clears old assignee; logout works', async () => {
  const o = S.owner;
  const ownerId = (await db.one("SELECT id FROM users WHERE role='owner'")).id;
  let r = await o.post(`/admin/clients/${ownerId}/deactivate`, {});
  assert.equal(r.status, 303);
  assert.match((await o.get('/admin/clients')).text, /deactivate your own account/);
  assert.equal(Number((await db.one('SELECT is_active a FROM users WHERE id=?', [ownerId])).a), 1);
  await db.query('UPDATE tasks SET assignee_user_id=? WHERE id=?', [S.alice, S.t2]);
  r = await o.post(`/admin/projects/${S.aliceProj}`, { name: 'Alice Site', client_ids: String(S.bob) });
  assert.equal(r.status, 303);
  assert.equal((await db.one('SELECT assignee_user_id a FROM tasks WHERE id=?', [S.t2])).a, null);
  r = await o.post('/logout', {});
  assert.equal(r.status, 303);
  assert.equal((await o.get('/projects')).status, 303);
  assert.match((await o.get('/login')).text, /signed out/);
});

test('error pages and unknown routes', async () => {
  const b = new Browser();
  assert.equal((await b.get('/nope')).status, 404);
  assert.equal((await b.get('/assets/../server.js')).status, 404);
  assert.equal((await b.get('/assets/')).status, 404);
  assert.equal((await b.get('/.env')).status, 404);
  const r = await b.api('GET', '/api/projects');
  assert.equal(r.status, 401);
});

test('import tasks from CSV / JSON: mapping, skipped rows, permissions, no emails', async () => {
  const o = new Browser(); await o.login('owner@test.local', 'OwnerPass123!');
  const page = await o.get(`/projects/${S.bobProj}`);
  assert.match(page.text, /id="import-btn"/); assert.match(page.text, /import\.js/);
  const mailBefore = mailLog().length;
  const csv = '﻿Summary;Description;State;Due Date;Assigned To\r\n'
    + 'Imported one;"multi\nline, with comma";Closed;31/12/2026;\r\n'
    + 'Imported two;;In Review;2027-01-15 00:00:00;owner\r\n'
    + 'Imported three;;Backlog;;Bob Client\r\n'
    + ';no title;To Do;;\r\n'
    + 'Bad status;;Nonsense;;\r\n'
    + 'Bad date;;Done;32/13/2026;\r\n'
    + 'Bad person;;Done;;Somebody Else\r\n';
  let r = await o.api('POST', `/api/projects/${S.bobProj}/tasks/import`, { content: csv });
  assert.equal(r.status, 201); assert.equal(r.data.imported, 3); assert.equal(r.data.skipped.length, 4);
  assert.deepEqual(r.data.skipped.map((x) => x.row), [5, 6, 7, 8]);
  assert.equal(mailLog().length, mailBefore, 'imports send no emails');
  const rows = await db.query("SELECT title,status,due_date,assignee_user_id a,description FROM tasks WHERE title LIKE 'Imported %' ORDER BY id");
  assert.deepEqual(rows.map((x) => [x.title, x.status, x.due_date]), [['Imported one', 'done', '2026-12-31'], ['Imported two', 'in_progress', '2027-01-15'], ['Imported three', 'todo', null]]);
  assert.equal(rows[0].description, 'multi\nline, with comma');
  assert.equal(rows[2].a, S.bob); assert.ok(rows[1].a);
  // JSON
  r = await o.api('POST', `/api/projects/${S.bobProj}/tasks/import`, { content: JSON.stringify([{ title: 'From JSON', status: 'done' }, { Title: 'Second JSON' }]) });
  assert.equal(r.data.imported, 2);
  // Excel: the downloadable template and sample files must import cleanly
  const xl = (n) => fs.readFileSync(path.join(__dirname, '..', 'public', 'assets', n)).toString('base64');
  r = await o.api('POST', `/api/projects/${S.bobProj}/tasks/import`, { xlsx_base64: xl('import-sample.xlsx') });
  assert.equal(r.status, 201); assert.equal(r.data.imported, 15); assert.equal(r.data.skipped.length, 0);
  r = await o.api('POST', `/api/projects/${S.bobProj}/tasks/import`, { xlsx_base64: xl('import-template.xlsx') });
  assert.equal(r.status, 201); assert.equal(r.data.imported, 4);
  assert.ok((await db.scalar("SELECT COUNT(*) FROM tasks WHERE title = 'Design the home page' AND due_date = '2026-12-31'")) >= 1);
  r = await o.api('POST', `/api/projects/${S.bobProj}/tasks/import`, { xlsx_base64: Buffer.from('not excel').toString('base64') });
  assert.equal(r.status, 422);
  // bad files
  r = await o.api('POST', `/api/projects/${S.bobProj}/tasks/import`, { content: 'Foo,Bar\n1,2\n' });
  assert.equal(r.status, 422); assert.match(r.data.error, /Title/);
  r = await o.api('POST', `/api/projects/${S.bobProj}/tasks/import`, { content: '' });
  assert.equal(r.status, 422);
  // a client without permission, and a client on someone else's project
  const c = new Browser(); await c.login('bob@test.local', 'BobPass12345'); await c.get('/projects');
  r = await c.api('POST', `/api/projects/${S.bobProj}/tasks/import`, { content: 'Title\nX\n' });
  assert.equal(r.status, 403);
  const other = (await db.query("INSERT INTO projects (name) VALUES ('Alice Own')")).insertId;
  await db.query('INSERT INTO project_clients (project_id, client_id) VALUES (?, ?)', [other, S.alice]);
  r = await c.api('POST', `/api/projects/${other}/tasks/import`, { content: 'Title\nX\n' });
  assert.equal(r.status, 404);
  assert.doesNotMatch((await c.get(`/projects/${S.bobProj}`)).text, /id="import-btn"/);
  // no CSRF token
  r = await o.api('POST', `/api/projects/${S.bobProj}/tasks/import`, { content: 'Title\nX\n' }, { csrf: false });
  assert.equal(r.status, 419);
});

test('several clients on one project; Project field on the client form', async () => {
  const o = new Browser(); await o.login('owner@test.local', 'OwnerPass123!'); await o.get('/admin/clients/new');
  // Add client form shows a Project field
  const form = await o.get('/admin/clients/new');
  assert.match(form.text, /name="project_ids"/); assert.match(form.text, /Projects/);
  // Create a client already on two projects
  let r = await o.post('/admin/clients', { name: 'Carol Client', email: 'carol@test.local', password: 'CarolPass1234', projects_present: '1', project_ids: [String(S.aliceProj), String(S.bobProj)] }).catch((e) => e);
  assert.equal(r.status, 303);
  const carol = (await db.one("SELECT id FROM users WHERE email='carol@test.local'")).id;
  assert.deepEqual((await db.query('SELECT project_id p FROM project_clients WHERE client_id=? ORDER BY 1', [carol])).map((x) => x.p), [S.aliceProj, S.bobProj].sort((a, b) => a - b));
  // Bob and Carol share Bob App; both can see it, Alice (not a member) cannot
  const c = new Browser(); await c.login('carol@test.local', 'CarolPass1234');
  assert.match((await c.get(`/projects/${S.bobProj}`)).text, /Bob App/);
  assert.match((await c.get('/projects')).text, /Alice Site/);
  assert.equal((await new Browser().login('alice@test.local', 'BrandNewPass99').then(async () => 0)), 0);
  const a = new Browser(); await a.login('alice@test.local', 'BrandNewPass99');
  assert.equal((await a.get(`/projects/${S.bobProj}`)).status, 404);
  // Owner assigns a task to Carol (a member) and not to Alice (not a member)
  await o.get(`/projects/${S.bobProj}`);
  const t = (await o.api('POST', `/api/projects/${S.bobProj}/tasks`, { title: 'Shared task' })).data.task.id;
  assert.equal((await o.api('POST', `/api/tasks/${t}/assign`, { assignee_user_id: carol })).status, 200);
  assert.equal((await o.api('POST', `/api/tasks/${t}/assign`, { assignee_user_id: S.alice })).status, 422);
  // Owner comment emails every active client on the project (Bob and Carol), not Alice
  const before = mailLog().length;
  await o.api('POST', `/api/tasks/${t}/comments`, { body: 'Hello both' });
  const sent = mailLog().slice(before);
  assert.match(sent, /To: bob@test.local/); assert.match(sent, /To: carol@test.local/); assert.doesNotMatch(sent, /To: alice@test.local/);
  // Project form: several clients at once; removing one clears their assignment
  r = await o.post(`/admin/projects/${S.bobProj}`, { name: 'Bob App', client_ids: [String(S.bob)] });
  assert.equal(r.status, 303);
  assert.equal((await db.one('SELECT assignee_user_id a FROM tasks WHERE id=?', [t])).a, null);
  assert.equal((await c.get(`/projects/${S.bobProj}`)).status, 404, 'removed client loses access');
  r = await o.post(`/admin/projects/${S.bobProj}`, { name: 'Bob App', clients_present: '1' });
  assert.equal(r.status, 422); assert.match(r.text, /at least one client/);
  // Edit client: tick/untick projects
  r = await o.post(`/admin/clients/${carol}`, { name: 'Carol Client', email: 'carol@test.local', projects_present: '1', project_ids: String(S.bobProj) });
  assert.equal(r.status, 303);
  assert.deepEqual((await db.query('SELECT project_id p FROM project_clients WHERE client_id=?', [carol])).map((x) => x.p), [S.bobProj]);
  r = await o.post(`/admin/clients/${carol}`, { name: 'Carol Client', email: 'carol@test.local', projects_present: '1' });
  assert.equal((await db.query('SELECT 1 FROM project_clients WHERE client_id=?', [carol])).length, 0, 'nothing ticked = no projects');
});

test('activity log records sign-ins, portal opens, views and changes; owner-only page', async () => {
  const o = new Browser(); await o.login('owner@test.local', 'OwnerPass123!');
  await o.get('/projects');
  const p = await o.get(`/projects/${S.bobProj}`);
  await o.api('POST', `/api/projects/${S.bobProj}/tasks`, { title: 'Logged task' });
  const tid = (await db.one("SELECT id FROM tasks WHERE title='Logged task'")).id;
  await o.api('POST', `/api/tasks/${tid}/status`, { status: 'done' });
  await o.api('POST', `/api/tasks/${tid}`, { title: 'Logged task 2', due_date: '2027-03-01' });
  await o.get(`/tasks/${tid}`); await o.get(`/tasks/${tid}`);
  await o.api('POST', `/api/tasks/${tid}/comments`, { body: 'A logged comment' });
  const bad = new Browser(); await bad.login('owner@test.local', 'wrong-password');
  const rows = await db.query("SELECT category, action, summary, user_name, ip FROM activity_log ORDER BY id");
  const has = (action, re) => rows.some((r) => r.action === action && (!re || re.test(r.summary)));
  assert.ok(has('login', /Signed in/)); assert.ok(has('view_project', /Bob App/));
  assert.ok(!has('portal_opened'), 'a fresh sign-in is the visit; no duplicate "opened" event');
  assert.ok(has('task_created', /Logged task/)); assert.ok(has('task_status', /from To Do to Done/));
  assert.ok(has('task_updated', /title "Logged task" -> "Logged task 2"; due date none -> 2027-03-01/));
  assert.ok(has('comment_added', /A logged comment/)); assert.ok(has('login_failed', /owner@test.local/));
  assert.equal(rows.filter((r) => r.action === 'view_task' && /Logged task 2/.test(r.summary)).length, 1, 'refreshing is logged once');
  assert.ok(rows.every((r) => r.ip)); assert.ok(!rows.some((r) => /OwnerPass|wrong-password/.test(r.summary)), 'no passwords in the log');
  // owner page
  const page = await o.get('/admin/activity');
  assert.equal(page.status, 200); assert.match(page.text, /Logged task 2/); assert.match(page.text, /Signed in/);
  assert.match((await o.get('/admin/activity?type=change')).text, /Logged task/);
  assert.doesNotMatch((await o.get('/admin/activity?type=change')).text, /Signed in/);
  // clients cannot open it
  const c = new Browser(); await c.login('bob@test.local', 'BobPass12345');
  assert.equal((await c.get('/admin/activity')).status, 403);
});
