'use strict';
const path = require('path');
const crypto = require('crypto');
const express = require('express');
const session = require('express-session');
const config = require('./lib/config');
const db = require('./lib/db');
const auth = require('./lib/auth');
const util = require('./lib/util');
const tasks = require('./lib/tasks');
const admin = require('./lib/admin');
const setup = require('./lib/setup');
const activity = require('./lib/activity');

const SESSION_LIFETIME_MS = 8 * 60 * 60 * 1000; // 8 hours

const ERROR_PAGES = {
  403: ['No access', 'This area is only for the KodeAura7 team.'],
  404: ['Page not found', "We can't find that page, or you don't have access to it."],
  419: ['Please try again', 'This page was open for too long. Please reload it and try again.'],
  500: ['Something went wrong', "It's on our side, not yours. Please try again in a moment."],
};
const HTTP_STATUS = { not_found: 404, forbidden: 403, invalid: 422, failed: 500 };

const wantsJson = (req) => req.path.startsWith('/api/') || String(req.headers.accept || '').includes('application/json');
const wrap = (fn) => (req, res, next) => Promise.resolve(fn(req, res, next)).catch(next);
const body = (req) => (req.body && typeof req.body === 'object' ? req.body : {});
const id = (req) => parseInt(req.params.id, 10);
const redirect = (res, to) => res.redirect(303, to);

function flashSet(req, kind, message) { req.session[kind === 'error' ? 'flashError' : 'flash'] = message; }
function flashPull(req) {
  const out = { notice: req.session.flash || null, flash_error: req.session.flashError || null };
  delete req.session.flash; delete req.session.flashError;
  return out;
}

function renderError(req, res, status) {
  const [title, message] = ERROR_PAGES[status] || ERROR_PAGES[500];
  if (wantsJson(req)) return res.status(status).json({ ok: false, error: message, status });
  return res.view('error', { title, message }, status);
}

function createApp({ sessionStore } = {}) {
  const app = express();
  app.disable('x-powered-by');
  app.set('trust proxy', /^\d+$/.test(config.trustProxy) ? parseInt(config.trustProxy, 10) : config.trustProxy);
  app.set('view engine', 'ejs');
  app.set('views', path.join(config.root, 'views'));

  // ---- security headers
  app.use((req, res, next) => {
    res.set({
      'X-Content-Type-Options': 'nosniff',
      'X-Frame-Options': 'DENY',
      'Referrer-Policy': 'same-origin',
      'Permissions-Policy': 'camera=(), microphone=(), geolocation=(), payment=()',
      'Content-Security-Policy': "default-src 'self'; frame-ancestors 'none'; form-action 'self'",
      'Cache-Control': 'no-store',
    });
    if (config.production) res.set('Strict-Transport-Security', 'max-age=31536000');
    next();
  });

  // ---- health check: set-up state and database reachability only (no secrets, no data)
  app.get('/healthz', wrap(async (req, res) => {
    let database = 'ok'; let dbMessage = null;
    try { await db.query('SELECT 1'); } catch (e) { database = e.code || 'error'; dbMessage = String(e.message).slice(0, 300); }
    const out = { ok: database === 'ok', database, setup: setup.status.state, step: setup.status.step, code: setup.status.code };
    // Detail view for the owner: ?key=<first 8 characters of SESSION_SECRET>. Masked settings only, never the password.
    const key = typeof req.query.key === 'string' ? req.query.key : '';
    if (config.sessionSecret && key.length === 8 && auth.safeEqual(key, config.sessionSecret.slice(0, 8))) {
      const mask = (v) => (v ? `${v.slice(0, 5)}...(${v.length} chars)` : '(empty)');
      let mailLog = [];
      try { mailLog = await db.query('SELECT created_at, status, subject, error, to_email FROM email_log ORDER BY id DESC LIMIT 5'); } catch (e) { mailLog = [{ error: e.code || 'error' }]; }
      const mk = (v) => (v ? `${String(v).slice(0, 3)}...(${String(v).length} chars)` : '(empty)');
      out.mail = {
        mode: config.mailMode, host: config.smtp.host, port: config.smtp.port, secure: config.smtp.secure,
        user: mk(config.smtp.user), passwordLength: config.smtp.pass.length, from: config.mailFrom.address, baseUrl: config.baseUrl,
        recent: mailLog.map((m) => ({ at: m.created_at, status: m.status, to: m.to_email ? String(m.to_email).replace(/^(.).*(@.*)$/, '$1***$2') : null, subject: m.subject && String(m.subject).slice(0, 50), error: m.error })),
      };
      out.detail = {
        mysqlMessage: dbMessage || setup.status.message,
        node: process.version, host: config.db.host, port: config.db.port, socket: config.db.socketPath || null,
        database: mask(config.db.database), user: mask(config.db.user),
        passwordLength: config.db.password.length,
        passwordHasEdgeSpace: config.db.password !== config.db.password.trim(),
        userHasEdgeSpace: config.db.user !== config.db.user.trim(),
      };
    }
    res.status(database === 'ok' ? 200 : 503).json(out);
  }));

  // ---- static files (no directory listing, no dotfiles)
  app.use('/assets', express.static(path.join(config.root, 'public', 'assets'), {
    index: false, dotfiles: 'ignore', redirect: false,
    setHeaders: (res) => res.set('Cache-Control', 'public, max-age=3600'),
  }));
  app.get('/favicon.ico', (req, res) => res.redirect(301, '/assets/img/logo-placeholder.svg'));

  // The import route takes a whole file as text, so it gets a larger body limit than everything else.
  app.use('/api/projects/:id/tasks/import', express.json({ limit: '3mb' }));
  app.use(express.urlencoded({ extended: false, limit: '100kb' }));
  app.use(express.json({ limit: '100kb' }));

  // ---- sessions
  app.use(session({
    name: config.sessionName,
    secret: config.sessionSecret,
    store: sessionStore,
    resave: false,
    saveUninitialized: true, // the login form needs a session to carry its CSRF token
    proxy: true,
    cookie: { httpOnly: true, sameSite: 'lax', secure: config.production, maxAge: SESSION_LIFETIME_MS, path: '/' },
  }));

  // Absolute lifetime, CSRF token, signed-in user, view helper.
  app.use(wrap(async (req, res, next) => {
    const s = req.session;
    if (s.startedAt && Date.now() - s.startedAt > SESSION_LIFETIME_MS) {
      await new Promise((r) => s.regenerate(r));
    }
    req.session.startedAt = req.session.startedAt || Date.now();
    req.session.csrf = req.session.csrf || crypto.randomBytes(32).toString('hex');
    req.user = await auth.loadUser(req);
    if (!req.user && req.session.userId) { // deactivated, or password changed: drop the stale login
      await new Promise((r) => req.session.regenerate(r));
      req.session.startedAt = Date.now();
      req.session.csrf = crypto.randomBytes(32).toString('hex');
    }
    // "Opened the portal": the first page of a visit (or after 30 quiet minutes).
    const now = Date.now();
    if (req.user && req.method === 'GET' && !req.path.startsWith('/api/') && req.path !== '/healthz') {
      if (!req.session.lastSeen || now - req.session.lastSeen > 30 * 60 * 1000) {
        await activity.log(req, 'access', 'portal_opened', `Opened the portal (${req.path})`);
      }
      if (!req.session.lastSeen || now - req.session.lastSeen > 60 * 1000) req.session.lastSeen = now;
    }
    /** True the first time a page is viewed within 10 minutes (so refreshing does not flood the log). */
    req.viewOnce = (key) => {
      const seen = req.session.views = req.session.views || {};
      for (const k of Object.keys(seen)) if (now - seen[k] > 600000) delete seen[k];
      if (seen[key]) return false;
      seen[key] = now;
      return true;
    };
    res.locals.csrfToken = req.session.csrf;
    res.locals.me = req.user;
    res.locals.path = req.path;
    res.locals.u = util;
    res.view = (name, vars = {}, status = 200) => {
      const locals = { ...res.locals, ...vars };
      app.render(name, locals, (err, content) => {
        if (err) return next(err);
        app.render('layout', { ...locals, content }, (err2, html) => {
          if (err2) return next(err2);
          return res.status(status).type('html').send(html);
        });
      });
    };
    next();
  }));

  // ---- CSRF: every non-GET request must carry the session token (form field or X-CSRF-Token header)
  app.use((req, res, next) => {
    if (req.method === 'GET' || req.method === 'HEAD' || req.method === 'OPTIONS') return next();
    const sent = body(req)._csrf || req.get('x-csrf-token');
    if (typeof sent === 'string' && auth.safeEqual(req.session.csrf, sent)) return next();
    return renderError(req, res, 419);
  });

  // ---- guards
  const requireLogin = (req, res, next) => {
    if (req.user) return next();
    if (wantsJson(req)) return res.status(401).json({ ok: false, error: 'Please sign in again.', status: 401 });
    return redirect(res, '/login');
  };
  const requireOwner = [requireLogin, (req, res, next) => (req.user.role === 'owner' ? next() : renderError(req, res, 403))];

  // ---- auth
  app.get('/', (req, res) => redirect(res, req.user ? '/projects' : '/login'));

  app.get('/login', (req, res) => {
    if (req.user) return redirect(res, '/projects');
    const notice = req.session.flash || null; delete req.session.flash;
    return res.view('login', { title: 'Sign in', bare: true, error: null, email: '', notice });
  });

  app.post('/login', wrap(async (req, res) => {
    const email = util.str(body(req).email).trim();
    const password = util.str(body(req).password);
    const show = (error, status, keepEmail = true) =>
      res.view('login', { title: 'Sign in', bare: true, error, email: keepEmail ? email : '', notice: null }, status);
    const bad = auth.validLoginInput(email, password);
    if (bad) return show(bad, 422, bad !== 'Please enter your email.');
    const result = await auth.attemptLogin(email, password, String(req.ip || '0.0.0.0').slice(0, 45));
    if (result.ok) {
      await auth.loginUser(req, result.user);
      req.session.lastSeen = Date.now();
      await activity.log(req, 'access', 'login', 'Signed in', { user: result.user });
      return redirect(res, '/projects');
    }
    await activity.log(req, 'access', result.reason === 'blocked' ? 'login_blocked' : 'login_failed',
      result.reason === 'blocked' ? `Sign-in blocked (too many tries) for ${email}`
        : result.reason === 'deactivated' ? `Sign-in refused: deactivated account ${email}` : `Wrong email or password for ${email}`, { label: email });
    const messages = {
      blocked: ['Too many tries. Please wait a few minutes and try again.', 429],
      deactivated: ['This account has been switched off. Please contact KodeAura7 to get access again.', 403],
      invalid: ['The email or password is not correct. Please try again.', 401],
    };
    const [msg, status] = messages[result.reason];
    return show(msg, status);
  }));

  app.post('/logout', wrap(async (req, res) => {
    if (req.user) await activity.log(req, 'access', 'logout', 'Signed out');
    await new Promise((r) => req.session.regenerate(r)); // old session is gone; the new one only carries the notice
    req.session.flash = 'You have been signed out.';
    req.session.startedAt = Date.now();
    return redirect(res, '/login');
  }));

  // ---- owner admin area
  const clientMsg = (tpl, client) => tpl.replace('{client_name}', client.name);
  const notFound = (req, res) => renderError(req, res, 404);

  app.get('/admin/clients', requireOwner, wrap(async (req, res) =>
    res.view('admin/clients', { title: 'Clients', tab: 'clients', clients: await admin.listClients(), ...flashPull(req) })));

  app.get('/admin/clients/new', requireOwner, wrap(async (req, res) =>
    res.view('admin/client_form', {
      title: 'Add client', clientRec: null, errors: {}, old: { project_ids: util.str(req.query.project_id) ? [util.str(req.query.project_id)] : [] },
      projects: await admin.listProjects(), ...flashPull(req),
    })));

  app.post('/admin/clients', requireOwner, wrap(async (req, res) => {
    const r = await admin.createClient(body(req));
    if (!r.ok) {
      const old = { ...body(req) }; delete old.password; // never echo a password back
      return res.view('admin/client_form', {
        title: 'Add client', clientRec: null, errors: r.errors, old, projects: await admin.listProjects(), ...flashPull(req),
      }, 422);
    }
    await activity.log(req, 'change', 'client_created', `Added client ${r.client.name} (${r.client.email})${r.projects.length ? ' to ' + r.projects.join(', ') : ''}`);
    flashSet(req, 'notice', clientMsg('Client added. {client_name} can now sign in with the email and password you set.', r.client));
    return redirect(res, '/admin/clients');
  }));

  app.get('/admin/clients/:id(\\d{1,9})/edit', requireOwner, wrap(async (req, res) => {
    const client = await admin.findClient(id(req));
    if (!client) return notFound(req, res);
    return res.view('admin/client_form', {
      title: 'Edit client', clientRec: client, errors: {}, old: client, projects: await admin.listProjects(), ...flashPull(req),
    });
  }));

  app.post('/admin/clients/:id(\\d{1,9})', requireOwner, wrap(async (req, res) => {
    const r = await admin.updateClient(id(req), body(req));
    if (r === null) return notFound(req, res);
    if (!r.ok) {
      return res.view('admin/client_form', {
        title: 'Edit client', clientRec: await admin.findClient(id(req)), errors: r.errors, old: body(req),
        projects: await admin.listProjects(), ...flashPull(req),
      }, 422);
    }
    {
      const changes = [];
      const was = r.before; const now = r.client;
      if (was.name !== now.name) changes.push(`name "${was.name}" -> "${now.name}"`);
      if ((was.company || '') !== (now.company || '')) changes.push('company');
      if (was.email !== now.email) changes.push(`email ${was.email} -> ${now.email}`);
      if (r.projects) changes.push(`projects: ${r.projects.join(', ') || 'none'}`);
      await activity.log(req, 'change', 'client_updated', `Edited client ${now.name}${changes.length ? ': ' + changes.join('; ') : ''}`);
    }
    flashSet(req, 'notice', 'Client details saved.');
    return redirect(res, '/admin/clients');
  }));

  app.post('/admin/clients/:id(\\d{1,9})/password', requireOwner, wrap(async (req, res) => {
    const r = await admin.resetClientPassword(id(req), util.str(body(req).password));
    if (r === null) return notFound(req, res);
    if (!r.ok) { flashSet(req, 'error', Object.values(r.errors)[0]); return redirect(res, `/admin/clients/${id(req)}/edit`); }
    await activity.log(req, 'change', 'client_password_reset', `Reset the password of ${r.client.name}`);
    flashSet(req, 'notice', clientMsg('Password changed. Please share the new password with {client_name}.', r.client));
    return redirect(res, '/admin/clients');
  }));

  const setActive = (active) => wrap(async (req, res) => {
    const r = await admin.setClientActive(id(req), active, Number(req.user.id));
    if (r === null) return notFound(req, res);
    if (!r.ok) { flashSet(req, 'error', Object.values(r.errors)[0]); return redirect(res, '/admin/clients'); }
    await activity.log(req, 'change', active ? 'client_reactivated' : 'client_deactivated', `${active ? 'Reactivated' : 'Deactivated'} client ${r.client.name}`);
    flashSet(req, 'notice', clientMsg(active ? '{client_name} can sign in again.' : '{client_name} has been deactivated.', r.client));
    return redirect(res, '/admin/clients');
  });
  app.post('/admin/clients/:id(\\d{1,9})/deactivate', requireOwner, setActive(false));
  app.post('/admin/clients/:id(\\d{1,9})/reactivate', requireOwner, setActive(true));

  app.post('/admin/clients/:id(\\d{1,9})/can-create', requireOwner, wrap(async (req, res) => {
    const raw = body(req).can_create_tasks;
    const allowed = (Array.isArray(raw) ? raw[raw.length - 1] : raw) === '1'; // the form sends a hidden 0 then the checkbox 1
    const r = await admin.setCanCreateTasks(id(req), allowed);
    if (r === null) return notFound(req, res);
    if (!r.ok) { flashSet(req, 'error', Object.values(r.errors)[0]); return redirect(res, '/admin/clients'); }
    await activity.log(req, 'change', 'client_permission', `${allowed ? 'Allowed' : 'Stopped'} ${r.client.name} creating tasks`);
    flashSet(req, 'notice', clientMsg(allowed ? '{client_name} can now create tasks.' : '{client_name} can no longer create tasks.', r.client));
    return redirect(res, '/admin/clients');
  }));

  app.get('/admin/projects', requireOwner, wrap(async (req, res) =>
    res.view('admin/projects', { title: 'Admin projects', tab: 'projects', projects: await admin.listProjects(), ...flashPull(req) })));

  app.get('/admin/projects/new', requireOwner, wrap(async (req, res) =>
    res.view('admin/project_form', {
      title: 'New project', project: null, clients: await admin.listClients(), errors: {},
      old: { client_ids: util.str(req.query.client_id) ? [util.str(req.query.client_id)] : [], status: 'active' }, ...flashPull(req),
    })));

  app.post('/admin/projects', requireOwner, wrap(async (req, res) => {
    const r = await admin.createProject(body(req));
    if (!r.ok) {
      return res.view('admin/project_form', {
        title: 'New project', project: null, clients: await admin.listClients(), errors: r.errors, old: body(req), ...flashPull(req),
      }, 422);
    }
    await activity.log(req, 'change', 'project_created', `Created project "${r.project.name}" for ${r.clients.join(', ')}`, { projectId: r.id });
    flashSet(req, 'notice', `Project created and linked to ${r.clients.join(', ')}.`);
    return redirect(res, '/admin/projects');
  }));

  app.get('/admin/projects/:id(\\d{1,9})/edit', requireOwner, wrap(async (req, res) => {
    const project = await admin.findProject(id(req));
    if (!project) return notFound(req, res);
    return res.view('admin/project_form', {
      title: 'Edit project', project, clients: await admin.listClients(), errors: {}, old: project, ...flashPull(req),
    });
  }));

  app.post('/admin/projects/:id(\\d{1,9})', requireOwner, wrap(async (req, res) => {
    const r = await admin.updateProject(id(req), body(req));
    if (r === null) return notFound(req, res);
    if (!r.ok) {
      return res.view('admin/project_form', {
        title: 'Edit project', project: await admin.findProject(id(req)), clients: await admin.listClients(),
        errors: r.errors, old: body(req), ...flashPull(req),
      }, 422);
    }
    {
      const changes = []; const was = r.before; const now = r.project;
      if (was.name !== now.name) changes.push(`name "${was.name}" -> "${now.name}"`);
      if (was.status !== now.status) changes.push(`status ${was.status} -> ${now.status}`);
      if ((was.description || '') !== (now.description || '')) changes.push('description');
      if (was.client_name !== r.clients.join(', ')) changes.push(`clients: ${r.clients.join(', ')}`);
      await activity.log(req, 'change', 'project_updated', `Edited project "${now.name}"${changes.length ? ': ' + changes.join('; ') : ''}`, { projectId: id(req) });
    }
    flashSet(req, 'notice', 'Project saved.');
    return redirect(res, '/admin/projects');
  }));

  app.get('/admin/activity', requireOwner, wrap(async (req, res) => {
    const userId = util.toInt(util.str(req.query.user)) || null;
    const category = activity.CATEGORIES[util.str(req.query.type)] ? util.str(req.query.type) : '';
    const data = await activity.list({ userId, category, page: util.toInt(util.str(req.query.page)) || 1 });
    return res.view('admin/activity', {
      title: 'Activity', tab: 'activity', ...data, users: await activity.logUsers(), categories: activity.CATEGORIES,
      filter: { user: userId ? String(userId) : '', type: category }, ...flashPull(req),
    });
  }));

  // ---- projects, board, tasks, comments. Each route serves the page flow and the JSON twin under /api.
  const both = (p) => [p, `/api${p}`];

  const taskMessage = (r) => (r.code === 'not_found'
    ? "We can't find that page, or you don't have access to it."
    : (Object.values(r.errors)[0] || tasks.MSG_FORBIDDEN));

  /** Failed result: JSON gets status + messages; HTML gets the 404 page or a flash message and a redirect back. */
  function respondFailure(req, res, r, backUrl) {
    const status = HTTP_STATUS[r.code] || 500;
    if (wantsJson(req)) return res.status(status).json({ ok: false, error: taskMessage(r), errors: r.errors });
    if (r.code === 'not_found') return renderError(req, res, 404);
    flashSet(req, 'error', taskMessage(r));
    return redirect(res, backUrl);
  }
  function respondSuccess(req, res, json, notice, to, status = 200) {
    if (wantsJson(req)) return res.status(status).json({ ok: true, ...json });
    flashSet(req, 'notice', notice);
    return redirect(res, to);
  }

  app.get(both('/projects'), requireLogin, wrap(async (req, res) => {
    const projects = await tasks.projectsForUser(req.user);
    if (wantsJson(req)) return res.json({ ok: true, projects });
    return res.view('projects/index', { title: 'Projects', projects, ...flashPull(req) });
  }));

  app.get(['/projects/:id(\\d{1,9})', '/api/projects/:id(\\d{1,9})/board'], requireLogin, wrap(async (req, res) => {
    const b = await tasks.board(req.user, id(req));
    if (!b) return respondFailure(req, res, tasks.fail('not_found'), '/projects');
    if (wantsJson(req)) return res.json({ ok: true, ...b });
    const assignees = b.can_create_tasks ? await tasks.assignOptions(await tasks.freshUser(req.user), b.project.id) : [];
    if (req.viewOnce(`p${b.project.id}`)) await activity.log(req, 'view', 'view_project', `Opened project "${b.project.name}"`, { projectId: b.project.id });
    return res.view('projects/board', {
      title: b.project.name, board: b, statuses: tasks.TASK_STATUS_LABELS, assignees,
      view: req.query.view === 'list' ? 'list' : 'board', forcedView: req.query.view !== undefined, ...flashPull(req),
    });
  }));

  app.post(both('/projects/:id(\\d{1,9})/tasks'), requireLogin, wrap(async (req, res) => {
    const r = await tasks.create(req.user, id(req), body(req));
    if (!r.ok) return respondFailure(req, res, r, `/projects/${id(req)}`);
    await activity.log(req, 'change', 'task_created', `Created task "${r.task.title}" in "${r.task.project_name}"${r.task.assignee_name ? ` (assigned to ${r.task.assignee_name})` : ''}`,
      { projectId: r.task.project_id, taskId: r.id });
    return respondSuccess(req, res, { task: r.task }, 'Task added.', `/tasks/${r.id}`, 201);
  }));

  app.post('/api/projects/:id(\\d{1,9})/tasks/import', requireLogin, wrap(async (req, res) => {
    const r = await tasks.importTasks(req.user, id(req), body(req).content, body(req).xlsx_base64);
    if (!r.ok) return respondFailure(req, res, r, `/projects/${id(req)}`);
    await activity.log(req, 'change', 'tasks_imported', `Imported ${r.imported} task${r.imported === 1 ? '' : 's'} from a file${r.skipped.length ? ` (${r.skipped.length} skipped)` : ''}`, { projectId: id(req) });
    return res.status(201).json({ ok: true, imported: r.imported, skipped: r.skipped });
  }));

  app.get(both('/tasks/:id(\\d{1,9})'), requireLogin, wrap(async (req, res) => {
    const d = await tasks.detail(req.user, id(req));
    if (!d) return respondFailure(req, res, tasks.fail('not_found'), '/projects');
    if (wantsJson(req)) return res.json({ ok: true, ...d });
    if (req.viewOnce(`t${d.task.id}`)) await activity.log(req, 'view', 'view_task', `Opened task "${d.task.title}" in "${d.task.project_name}"`, { projectId: d.task.project_id, taskId: d.task.id });
    return res.view('tasks/show', { title: d.task.title, statuses: tasks.TASK_STATUS_LABELS, ...d, ...flashPull(req) });
  }));

  app.post(both('/tasks/:id(\\d{1,9})'), requireLogin, wrap(async (req, res) => {
    const me = await tasks.freshUser(req.user);
    const before = me ? await tasks.find(me, id(req)) : null;
    const r = await tasks.update(req.user, id(req), body(req));
    if (!r.ok) return respondFailure(req, res, r, `/tasks/${id(req)}`);
    if (before) {
      const cut = (v) => { const t = String(v == null ? '' : v); return t.length > 60 ? `${t.slice(0, 60)}...` : t; };
      const ch = [];
      if (before.title !== r.task.title) ch.push(`title "${cut(before.title)}" -> "${cut(r.task.title)}"`);
      if ((before.description || '') !== (r.task.description || '')) ch.push('description');
      if ((before.due_date || '') !== (r.task.due_date || '')) ch.push(`due date ${before.due_date || 'none'} -> ${r.task.due_date || 'none'}`);
      if (ch.length) await activity.log(req, 'change', 'task_updated', `Edited task "${cut(r.task.title)}": ${ch.join('; ')}`, { projectId: r.task.project_id, taskId: r.task.id });
    }
    return respondSuccess(req, res, { task: r.task }, 'Changes saved.', `/tasks/${id(req)}`);
  }));

  app.post(both('/tasks/:id(\\d{1,9})/status'), requireLogin, wrap(async (req, res) => {
    const me = await tasks.freshUser(req.user);
    const before = me ? await tasks.find(me, id(req)) : null;
    const r = await tasks.setStatus(req.user, id(req), body(req).status, body(req).position);
    if (!r.ok) return respondFailure(req, res, r, `/tasks/${id(req)}`);
    if (before && before.status !== r.task.status) {
      await activity.log(req, 'change', 'task_status', `Moved "${r.task.title}" from ${tasks.TASK_STATUS_LABELS[before.status]} to ${tasks.TASK_STATUS_LABELS[r.task.status]}`,
        { projectId: r.task.project_id, taskId: r.task.id });
    }
    return respondSuccess(req, res, { task: r.task }, `Moved to ${tasks.TASK_STATUS_LABELS[r.task.status]}.`, `/tasks/${id(req)}`);
  }));

  app.post(both('/tasks/:id(\\d{1,9})/assign'), requireLogin, wrap(async (req, res) => {
    const r = await tasks.assign(req.user, id(req), body(req).assignee_user_id);
    if (!r.ok) return respondFailure(req, res, r, `/tasks/${id(req)}`);
    if (r.changed) {
      await activity.log(req, 'change', 'task_assigned', r.task.assignee_name ? `Assigned "${r.task.title}" to ${r.task.assignee_name}` : `Unassigned "${r.task.title}"`,
        { projectId: r.task.project_id, taskId: r.task.id });
    }
    const name = r.task.assignee_name;
    let notice;
    if (req.user.role === 'client') notice = "Handed back to KodeAura7. We've let them know by email.";
    else notice = name === null ? 'Changes saved.' : `Assigned to ${name}. We've let them know by email.`;
    return respondSuccess(req, res, { task: r.task, changed: r.changed }, notice, `/tasks/${id(req)}`);
  }));

  app.get('/api/tasks/:id(\\d{1,9})/comments', requireLogin, wrap(async (req, res) => {
    const comments = await tasks.commentList(req.user, id(req));
    if (!comments) return respondFailure(req, res, tasks.fail('not_found'), '/projects');
    return res.json({ ok: true, comments });
  }));

  app.post(both('/tasks/:id(\\d{1,9})/comments'), requireLogin, wrap(async (req, res) => {
    const r = await tasks.commentAdd(req.user, id(req), body(req).body);
    if (!r.ok) return respondFailure(req, res, r, `/tasks/${id(req)}`);
    {
      const t = await tasks.find(await tasks.freshUser(req.user), id(req));
      const text = r.comment.body.length > 120 ? `${r.comment.body.slice(0, 120)}...` : r.comment.body;
      await activity.log(req, 'change', 'comment_added', `Commented on "${t ? t.title : 'a task'}": ${text}`, { projectId: t && t.project_id, taskId: id(req) });
    }
    return respondSuccess(req, res, { comment: r.comment }, 'Comment posted.', `/tasks/${id(req)}`, 201);
  }));

  // ---- fallbacks
  app.use((req, res) => renderError(req, res, 404));
  // eslint-disable-next-line no-unused-vars
  app.use((err, req, res, next) => {
    if (err && (err.type === 'entity.parse.failed' || err.type === 'entity.too.large')) {
      return res.status(err.status || 400).json({ ok: false, error: 'We could not read that request.', status: err.status || 400 });
    }
    console.error('[tracker]', err);
    if (res.headersSent) return undefined;
    if (typeof res.view !== 'function') { // failed before the page helpers existed (e.g. the session store cannot reach the database)
      return res.status(500).type('html').send('<!doctype html><meta charset="utf-8"><title>KodeAura7 Tracker</title>'
        + '<body style="font-family:system-ui;max-width:32rem;margin:4rem auto;padding:0 1rem">'
        + '<h1>Something went wrong</h1><p>The tracker could not reach its database. If you run this site, check the database '
        + 'settings and open <a href="/healthz">/healthz</a> for the reason.</p></body>');
    }
    return renderError(req, res, 500);
  });

  return app;
}

module.exports = { createApp, db };
