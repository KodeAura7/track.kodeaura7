// Browser checks (desktop + phone) with Playwright against the LOCAL dev server. See docs/TEST_PLAN.md.
//   NODE_PATH=/tmp/ka7test/pw/node_modules node tests/browser_ui.cjs     (after tests/reset-test-db.sh and starting the server)
const { chromium } = require('playwright-core');
const { execFileSync } = require('child_process');
const fs = require('fs');
const BASE = 'http://127.0.0.1:8099';
const SOCK = process.env.KA7_TEST_SOCK || '/tmp/ka7test/my.sock';
const SHOTS = process.env.SHOTS || '/tmp/ka7test/shots';
const MAIL = process.env.KA7_MAIL_LOG || '/tmp/ka7test/mail.log';
fs.mkdirSync(SHOTS, { recursive: true });
const sql = q => execFileSync('mysql', ['--no-defaults', '-uroot', '-S', SOCK, '-N', 'tracker_test', '-e', q]).toString().trim();
const results = [];
function t(id, name, ok, note = '') { results.push([id, name, !!ok, note]); console.log((ok ? 'PASS ' : 'FAIL ') + id + ' ' + name + (ok ? '' : '  [' + note + ']')); }
const exe = process.env.CHROME || (process.env.HOME + '/Library/Caches/ms-playwright/chromium-1243/chrome-mac-arm64/Google Chrome for Testing.app/Contents/MacOS/Google Chrome for Testing');

async function overflow(page) { return page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth); }
async function uiLogin(page, email, pw) {
  await page.goto(BASE + '/login');
  await page.fill('input[name=email]', email); await page.fill('input[name=password]', pw);
  await Promise.all([page.waitForURL('**/projects'), page.click('button[type=submit]')]);
}

(async () => {
  const browser = await chromium.launch({ executablePath: exe });
  const errors = [];
  const ctxD = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  const owner = await ctxD.newPage();
  owner.on('pageerror', e => errors.push('owner: ' + e.message));
  
  // ---- login page look
  await owner.goto(BASE + '/login');
  t('U-01', 'login page: logo image at top, white background', await owner.locator('img[src*="logo"]').count() > 0 && (await owner.evaluate(() => getComputedStyle(document.body).backgroundColor)) === 'rgb(255, 255, 255)');
  await owner.screenshot({ path: SHOTS + '/01-login-desktop.png' });
  await owner.fill('input[name=email]', 'owner@test.local'); await owner.fill('input[name=password]', 'wrong-pass');
  await owner.click('button[type=submit]');
  t('U-02', 'wrong password shows a plain-language error on the page', /not correct/i.test(await owner.textContent('body')));
  await uiLogin(owner, 'owner@test.local', 'OwnerPass123!');
  t('U-03', 'owner signs in through the form and reaches Projects', owner.url().endsWith('/projects'));

  // ---- owner creates client + project through the UI
  await owner.goto(BASE + '/admin/clients/new');
  await owner.fill('#c-name', 'Uma UI'); await owner.fill('#c-company', 'UI Ltd'); await owner.fill('#c-email', 'uma@ui.test'); await owner.fill('#c-password', 'UmaPass12345');
  await Promise.all([owner.waitForURL('**/admin/clients'), owner.click('main form.stack button[type=submit]')]);
  t('U-04', 'owner adds a client in the admin form', (await owner.textContent('body')).includes('Uma UI'));
  await owner.screenshot({ path: SHOTS + '/02-admin-clients-desktop.png' });
  await owner.goto(BASE + '/admin/projects/new');
  await owner.selectOption('#p-client', { label: (await owner.locator('#p-client option', { hasText: 'Uma UI' }).first().textContent()).trim() });
  await owner.fill('#p-name', 'UI Project');
  await Promise.all([owner.waitForURL('**/admin/projects'), owner.click('main form.stack button[type=submit]')]);
  t('U-05', 'owner adds a project linked to the client', (await owner.textContent('body')).includes('UI Project'));
  const pid = sql("SELECT id FROM projects WHERE name='UI Project'");

  // ---- empty board then New task dialog
  await owner.goto(BASE + '/projects/' + pid);
  t('U-06', 'empty project shows "No tasks yet" and New task button', /No tasks yet/.test(await owner.textContent('body')) && await owner.locator('#new-task-btn').isVisible());
  for (const [title, status] of [['Card one', 'todo'], ['Card two', 'todo'], ['Card three', 'in_progress']]) {
    await owner.click('#new-task-btn');
    await owner.fill('#nt-title', title); await owner.fill('#nt-desc', 'Details for ' + title);
    await owner.fill('#nt-due', '2027-01-20'); await owner.selectOption('#nt-status', status);
    await Promise.all([owner.waitForNavigation(), owner.click('#new-task-form button[type=submit]')]);
  }
  t('U-07', 'owner creates 3 tasks with the New task dialog', sql(`SELECT COUNT(*) FROM tasks WHERE project_id=${pid}`) === '3');
  await owner.click('#new-task-btn'); await owner.click('#new-task-form button[type=submit]'); await owner.waitForSelector('#new-task-form [data-error]:not([hidden])');
  t('U-08', 'empty title in dialog shows inline error and nothing is saved', (await owner.textContent('#new-task-form')).includes('give the task a title') && sql(`SELECT COUNT(*) FROM tasks WHERE project_id=${pid}`) === '3');
  await owner.click('#new-task-dialog [data-close-dialog]');

  // ---- desktop board layout + drag and drop
  await owner.goto(BASE + '/projects/' + pid + '?view=board');
  const heads = await owner.locator('.column-head h2').allTextContents();
  t('U-09', 'board shows the four columns in order', JSON.stringify(heads) === JSON.stringify(['To Do', 'In Progress', 'Waiting on Client', 'Done']), heads.join('|'));
  const xs = await owner.locator('.column').evaluateAll(els => els.map(e => Math.round(e.getBoundingClientRect().left)));
  t('U-10', 'desktop: columns sit side by side', new Set(xs).size === 4, xs.join(','));
  t('U-11', 'desktop: no horizontal page scroll', (await overflow(owner)) <= 0);
  await owner.screenshot({ path: SHOTS + '/03-board-desktop.png', fullPage: true });
  const dragTo = async (title, colStatus) => {
    const card = owner.locator('.card', { hasText: title });
    await card.dragTo(owner.locator(`.column[data-status="${colStatus}"] .cards`));
    await owner.waitForSelector('#board-notice:not([hidden])', { timeout: 5000 }).catch(() => {});
  };
  await dragTo('Card one', 'waiting_on_client');
  t('U-12', 'drag card To Do -> Waiting on Client saves to the database', sql("SELECT status FROM tasks WHERE title='Card one'") === 'waiting_on_client', sql("SELECT status FROM tasks WHERE title='Card one'"));
  await dragTo('Card one', 'done');
  t('U-13', 'drag card Waiting -> Done', sql("SELECT status FROM tasks WHERE title='Card one'") === 'done');
  await dragTo('Card one', 'in_progress');
  t('U-14', 'drag card Done -> In Progress (back)', sql("SELECT status FROM tasks WHERE title='Card one'") === 'in_progress');
  await dragTo('Card two', 'in_progress');
  await dragTo('Card two', 'todo');
  t('U-15', 'drag card In Progress -> To Do', sql("SELECT status FROM tasks WHERE title='Card two'") === 'todo');
  await owner.reload();
  t('U-16', 'moves survive a page reload', (await owner.locator('.column[data-status="in_progress"] .card').count()) === 2);
  // drop-down
  const sel = owner.locator('.card', { hasText: 'Card three' }).locator('[data-move-select]');
  await sel.selectOption('done');
  await owner.waitForSelector('#board-notice:not([hidden])');
  t('U-17', 'status drop-down moves card to Done and saves', sql("SELECT status FROM tasks WHERE title='Card three'") === 'done' && (await owner.locator('.column[data-status="done"] .card', { hasText: 'Card three' }).count()) === 1);
  for (const s of ['waiting_on_client', 'in_progress', 'todo']) {
    await owner.locator('.card', { hasText: 'Card three' }).locator('[data-move-select]').selectOption(s);
    await owner.waitForTimeout(400);
  }
  t('U-18', 'drop-down works for every status (ends at To Do)', sql("SELECT status FROM tasks WHERE title='Card three'") === 'todo');
  // list view
  await owner.click('#view-switch a[data-view=list]');
  t('U-19', 'List view shows a table with all tasks', await owner.locator('#list-view tbody tr').count() === 3 && await owner.locator('#list-view').isVisible());
  await owner.screenshot({ path: SHOTS + '/04-list-desktop.png' });
  // optimistic rollback when server refuses (kill session on the fly is hard; simulate with bad CSRF)
  await owner.click('#view-switch a[data-view=board]');
  await owner.evaluate(() => document.getElementById('board-page').setAttribute('data-csrf', 'bad'));
  await owner.locator('.card', { hasText: 'Card two' }).locator('[data-move-select]').selectOption('done');
  await owner.waitForSelector('#board-alert:not([hidden])');
  t('U-20', 'failed move is rolled back and an error message appears', sql("SELECT status FROM tasks WHERE title='Card two'") === 'todo' && (await owner.locator('.column[data-status="todo"] .card', { hasText: 'Card two' }).count()) === 1);
  await owner.reload();

  // ---- task page: edit, assign, comment
  const tid = sql("SELECT id FROM tasks WHERE title='Card one'");
  await owner.goto(BASE + '/tasks/' + tid);
  const bodyText = await owner.textContent('body');
  t('U-21', 'task page shows title, status, assignee, due date and comments', ['Card one', 'Assigned to', 'Due date', 'Comments', 'Status', 'Details for Card one'].every(s => bodyText.includes(s)) && bodyText.includes('Details for Card one') && (await owner.textContent('body')).includes('20 Jan 2027'));
  await owner.screenshot({ path: SHOTS + '/05-task-desktop.png', fullPage: true });
  await owner.click('#edit-form-box summary');
  await owner.fill('#et-title', 'Card one renamed'); await owner.fill('#et-due', '2027-02-02');
  await owner.selectOption('#et-status', 'waiting_on_client');
  await owner.click('#edit-form button[type=submit]');
  await owner.waitForTimeout(1200);
  t('U-22', 'edit form saves title, due date and status', sql(`SELECT CONCAT(title,'|',due_date,'|',status) FROM tasks WHERE id=${tid}`) === 'Card one renamed|2027-02-02|waiting_on_client', sql(`SELECT CONCAT(title,'|',due_date,'|',status) FROM tasks WHERE id=${tid}`));
  fs.writeFileSync(MAIL, '');
  await owner.goto(BASE + '/tasks/' + tid);
  await owner.click('#assign-box button:has-text("Assign to Uma UI")');
  await owner.waitForTimeout(1200);
  t('U-23', 'owner assigns to client via button; email logged for the client only', sql(`SELECT u.email FROM tasks t JOIN users u ON u.id=t.assignee_user_id WHERE t.id=${tid}`) === 'uma@ui.test' && /To: uma@ui\.test/.test(fs.readFileSync(MAIL, 'utf8')) && !/owner@test\.local/.test(fs.readFileSync(MAIL, 'utf8')));
  await owner.fill('#c-body', 'Owner comment from the UI\nsecond line');
  await owner.click('#comment-form button[type=submit]');
  await owner.waitForSelector('#comment-list .comment');
  t('U-24', 'owner comment appears without reload and is saved', (await owner.locator('#comment-list .comment').count()) === 1 && sql(`SELECT COUNT(*) FROM comments WHERE task_id=${tid}`) === '1');
  t('U-25', 'comment email goes to the client', (fs.readFileSync(MAIL, 'utf8').match(/=== /g) || []).length === 2 && /Subject: New comment/.test(fs.readFileSync(MAIL, 'utf8')));

  // ---- client in a fresh context (desktop)
  const ctxC = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  const cl = await ctxC.newPage();
  cl.on('pageerror', e => errors.push('client: ' + e.message));
  await uiLogin(cl, 'uma@ui.test', 'UmaPass12345');
  t('U-26', 'client sees projects page without an Admin link', await cl.locator('a[href^="/admin"]').count() === 0 && (await cl.textContent('body')).includes('UI Project'));
  await cl.screenshot({ path: SHOTS + '/06-projects-client-desktop.png' });
  await cl.goto(BASE + '/projects/' + pid);
  t('U-27', 'client board: no New task button (permission off)', await cl.locator('#new-task-btn').count() === 0);
  t('U-28', 'client can drag only own tasks: Card one draggable, others not', (await cl.locator('.card[draggable=true]').count()) === 1);
  await cl.goto(BASE + '/tasks/' + tid);
  await cl.click('#assign-box button:has-text("Hand back")');
  await cl.waitForTimeout(1200);
  t('U-29', 'client hands task back through the UI', sql(`SELECT u.role FROM tasks t JOIN users u ON u.id=t.assignee_user_id WHERE t.id=${tid}`) === 'owner');
  t('U-30', 'hand-back email goes to owner', /To: owner@test\.local/.test(fs.readFileSync(MAIL, 'utf8')));
  const r404 = await cl.goto(BASE + '/projects/' + (Number(pid) + 99));
  t('U-31', 'client opening a non-existent/other project link sees the 404 page', r404.status() === 404);
  await owner.goto(BASE + '/admin/clients');
  await owner.locator('tr', { hasText: 'Uma UI' }).locator('.switch .track').click();
  await owner.waitForLoadState('networkidle');
  t('U-32', 'owner toggles "can create tasks" switch in admin; saved', sql("SELECT can_create_tasks FROM users WHERE email='uma@ui.test'") === '1');
  await cl.goto(BASE + '/projects/' + pid);
  t('U-33', 'client now sees New task button', await cl.locator('#new-task-btn').isVisible());
  await cl.click('#new-task-btn'); await cl.fill('#nt-title', 'Client made this');
  await Promise.all([cl.waitForNavigation(), cl.click('#new-task-form button[type=submit]')]);
  t('U-34', 'client creates a task via the dialog', sql("SELECT COUNT(*) FROM tasks WHERE title='Client made this'") === '1');
  const assignOpts = await cl.locator('#nt-assignee option').allTextContents();
  await cl.click('#new-task-btn');
  t('U-35', 'client assignee choices are only "Nobody yet" and the owner', assignOpts.length === 2, assignOpts.join('|'));

  // ---- phone
  const phones = [['iphone-se', 375, 667], ['android', 360, 740]];
  for (const [name, w, h] of phones) {
    const ctx = await browser.newContext({ viewport: { width: w, height: h }, hasTouch: true, isMobile: true });
    const p = await ctx.newPage();
    await p.goto(BASE + '/login');
    t(`PH-${name}-01`, `${name} ${w}px: login has no sideways scroll`, (await overflow(p)) <= 0);
    await p.screenshot({ path: `${SHOTS}/10-login-${name}.png` });
    await uiLogin(p, 'owner@test.local', 'OwnerPass123!');
    const pages = ['/projects', '/projects/' + pid, '/projects/' + pid + '?view=list', '/tasks/' + tid, '/admin/clients', '/admin/projects', '/admin/clients/new'];
    for (const [i, u] of pages.entries()) {
      await p.goto(BASE + u);
      const o = await overflow(p);
      t(`PH-${name}-${String(i + 2).padStart(2, '0')}`, `${name} ${w}px: ${u} no sideways scroll`, o <= 0, 'overflow ' + o + 'px');
      await p.screenshot({ path: `${SHOTS}/11-${name}-${i}.png`, fullPage: true });
    }
    await p.goto(BASE + '/projects/' + pid + '?view=board');
    const colX = await p.locator('.column').evaluateAll(els => els.map(e => Math.round(e.getBoundingClientRect().left)));
    t(`PH-${name}-09`, `${name}: board columns stack (not squeezed side by side)`, new Set(colX).size === 1, colX.join(','));
    t(`PH-${name}-10`, `${name}: status drop-down is visible on cards (drag is not needed)`, await p.locator('.card [data-move-select]').first().isVisible());
    const btn = await p.locator('.card [data-move-select]').first().boundingBox();
    t(`PH-${name}-11`, `${name}: drop-down tap target at least 40px high`, btn && btn.height >= 40, btn && String(btn.height));
    // move on phone
    await p.locator('.card', { hasText: 'Card two' }).locator('[data-move-select]').selectOption('in_progress');
    await p.waitForTimeout(600);
    t(`PH-${name}-12`, `${name}: moving a card with the drop-down saves`, sql("SELECT status FROM tasks WHERE title='Card two'") === 'in_progress');
    await p.locator('.card', { hasText: 'Card two' }).locator('[data-move-select]').selectOption('todo');
    await p.waitForTimeout(600);
    await ctx.close();
  }

  // ---- accent colour & logo
  const colours = await owner.evaluate(() => { const s = getComputedStyle(document.documentElement); return s.getPropertyValue('--accent').trim(); });
  t('U-36', 'single accent colour defined', /^#[0-9a-f]{6}$/i.test(colours), colours);
  t('U-37', 'no uncaught JavaScript errors during the run', errors.length === 0, errors.join(' || '));
  await browser.close();
  const pass = results.filter(r => r[2]).length;
  console.log(`\n${pass} / ${results.length} passed`);
  fs.writeFileSync('/tmp/ka7test/browser_results.json', JSON.stringify(results));
  process.exit(pass === results.length ? 0 : 1);
})().catch(e => { console.error('CRASH', e); process.exit(2); });
