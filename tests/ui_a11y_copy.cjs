// Keyboard / focus, form errors, empty states and on-screen text, for docs/UI_TEST.md.
// Uses the same seed data as ui_layout.cjs.  NODE_PATH=/tmp/ka7test/pw/node_modules node tests/ui_a11y_copy.cjs
const { chromium } = require('playwright-core');
const BASE = 'http://127.0.0.1:8099';
const exe = process.env.CHROME || (process.env.HOME + '/Library/Caches/ms-playwright/chromium-1243/chrome-mac-arm64/Google Chrome for Testing.app/Contents/MacOS/Google Chrome for Testing');
const log = (...a) => console.log(a.join(' '));
const txt = async (page, sel = 'main') => (await page.locator(sel).first().innerText()).replace(/\n+/g, ' / ').slice(0, 600);

async function login(page, email, pw) {
  await page.goto(BASE + '/login');
  await page.fill('input[name=email]', email); await page.fill('input[name=password]', pw);
  await Promise.all([page.waitForURL('**/projects'), page.click('button[type=submit]')]);
}
// Press Tab up to n times; report every stop and whether it shows a visible focus indicator.
async function tabWalk(page, n) {
  const stops = [];
  await page.evaluate(() => document.activeElement && document.activeElement.blur());
  for (let i = 0; i < n; i++) {
    await page.keyboard.press('Tab');
    const s = await page.evaluate(() => {
      const el = document.activeElement; if (!el || el === document.body) return null;
      const cs = getComputedStyle(el); const r = el.getBoundingClientRect();
      const outline = cs.outlineStyle !== 'none' && parseFloat(cs.outlineWidth) > 0;
      const shadow = cs.boxShadow !== 'none';
      return { tag: el.tagName.toLowerCase(), label: (el.getAttribute('aria-label') || el.textContent || el.name || el.id || '').trim().replace(/\s+/g, ' ').slice(0, 28), visibleRing: outline || shadow, onScreen: r.width > 0 && r.height > 0 };
    });
    if (!s) break; stops.push(s);
  }
  return stops;
}
(async () => {
  const browser = await chromium.launch({ executablePath: exe });
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  const page = await ctx.newPage();

  log('## LOGIN: keyboard + errors');
  await page.goto(BASE + '/login');
  log('page text:', await txt(page, 'body'));
  log('placeholder email:', await page.getAttribute('input[name=email]', 'placeholder'));
  let st = await tabWalk(page, 6);
  log('tab stops:', st.map(s => `${s.tag}:${s.label}${s.visibleRing ? '' : ' [NO RING]'}`).join(' > '));
  await page.click('button[type=submit]');
  log('empty submit ->', await txt(page, 'main'));
  await page.fill('input[name=email]', 'notanemail'); await page.fill('input[name=password]', 'x');
  await page.click('button[type=submit]');
  log('bad email ->', await txt(page, 'main'), '| focused:', await page.evaluate(() => document.activeElement.name || document.activeElement.id));
  await page.fill('input[name=email]', 'owner@test.local'); await page.fill('input[name=password]', '');
  await page.click('button[type=submit]');
  log('empty password ->', await txt(page, 'main'));
  await page.fill('input[name=email]', 'nobody@test.local'); await page.fill('input[name=password]', 'wrongwrong');
  await page.click('button[type=submit]');
  log('wrong ->', await txt(page, 'main'));

  await login(page, 'owner@test.local', 'OwnerPass123!');
  log('\n## NAV + PROJECT LIST (owner)');
  log('text:', await txt(page));
  st = await tabWalk(page, 10);
  log('tab stops:', st.map(s => `${s.tag}:${s.label}${s.visibleRing ? '' : ' [NO RING]'}`).join(' > '));

  log('\n## BOARD keyboard (owner)');
  await page.goto(BASE + '/projects/1');
  st = await tabWalk(page, 16);
  log('tab stops:', st.map(s => `${s.tag}:${s.label}${s.visibleRing ? '' : ' [NO RING]'}`).join(' > '));
  // card move select reachable by keyboard?
  const moveReach = st.some(s => s.tag === 'select');
  log('card status drop-down reachable with Tab:', moveReach);
  // New task dialog
  await page.click('#new-task-btn');
  log('dialog open:', await page.evaluate(() => !!document.querySelector('dialog[open]')), '| focus inside dialog:', await page.evaluate(() => !!document.activeElement.closest('dialog')));
  await page.click('#new-task-form button[type=submit]');
  log('empty title ->', await txt(page, 'dialog'));
  await page.fill('#nt-title', 'x'.repeat(151)); await page.click('#new-task-form button[type=submit]');
  log('151 chars ->', await txt(page, 'dialog'));
  await page.fill('#nt-title', 'ok'); await page.fill('#nt-due', '2026-02-31').catch(() => {});
  await page.keyboard.press('Escape');
  log('Escape closes dialog:', await page.evaluate(() => !document.querySelector('dialog[open]')));

  log('\n## TASK PAGE (owner), task 1 with comments / task 2 none');
  await page.goto(BASE + '/tasks/1'); log('task1:', await txt(page));
  await page.goto(BASE + '/tasks/2'); log('task2:', await txt(page));
  st = await tabWalk(page, 14);
  log('tab stops:', st.map(s => `${s.tag}:${s.label}${s.visibleRing ? '' : ' [NO RING]'}`).join(' > '));
  await page.click('button:has-text("Post comment")');
  log('empty comment ->', await txt(page, 'main'));
  await page.fill('textarea[name=body]', 'QA comment'); await page.click('button:has-text("Post comment")');
  await page.waitForTimeout(800); log('after post ->', await txt(page, 'main'));

  log('\n## ADMIN forms (owner)');
  await page.goto(BASE + '/admin/clients/new');
  await page.click('main form.stack button[type=submit]');
  log('empty client form ->', await txt(page, 'main'));
  await page.fill('#c-name', 'Dup'); await page.fill('#c-email', 'nope'); await page.fill('#c-password', 'short');
  await page.click('main form.stack button[type=submit]');
  log('bad email + short pw ->', await txt(page, 'main'));
  await page.fill('#c-email', 'ALICE@test.local'); await page.fill('#c-password', 'longenough1');
  await page.click('main form.stack button[type=submit]');
  log('duplicate email ->', await txt(page, 'main'));
  await page.goto(BASE + '/admin/projects/new');
  await page.click('main form.stack button[type=submit]');
  log('empty project form ->', await txt(page, 'main'));
  await page.goto(BASE + '/admin/clients'); log('clients page:', await txt(page));
  await page.click('text=Deactivate >> nth=0'); await page.waitForTimeout(300);
  log('deactivate dialog:', await txt(page, 'dialog[open]'));
  await page.keyboard.press('Escape');
  await page.click('text=Reset password >> nth=0'); await page.waitForTimeout(300);
  log('reset dialog:', await txt(page, 'dialog[open]'));
  await page.fill('dialog[open] input[type=password], dialog[open] input[name=password]', 'abc'); await page.click('dialog[open] button[type=submit]');
  log('reset short ->', await txt(page, 'main').catch(() => ''), '|', await txt(page, 'dialog[open]').catch(() => '(dialog closed)'));
  await page.goto(BASE + '/admin/projects'); log('projects admin:', await txt(page));

  log('\n## ERROR PAGES');
  await page.goto(BASE + '/nope'); log('404:', await txt(page, 'body'));
  await page.goto(BASE + '/api/nope'); log('api 404 body:', (await page.textContent('body')).slice(0, 120));

  // clients
  for (const [who, em, urls] of [['alice (can create)', 'alice@test.local', ['/projects', '/projects/3', '/admin/clients', '/projects/2', '/tasks/999']], ['bob (cannot create)', 'bob@test.local', ['/projects/2']], ['cara (no projects)', 'cara@test.local', ['/projects']]]) {
    const c = await browser.newContext({ viewport: { width: 375, height: 667 } }); const p = await c.newPage();
    await login(p, em, 'ClientPass123!');
    log('\n## ' + who);
    for (const u of urls) { await p.goto(BASE + u); log(u, '->', await txt(p, 'body')); }
    await c.close();
  }
  // owner on empty project + project list text
  await page.goto(BASE + '/projects/3'); log('\n## owner empty board:', await txt(page));

  // 200% zoom / reduced motion sanity: 320px width overflow
  const small = await browser.newContext({ viewport: { width: 320, height: 640 } }); const sp = await small.newPage();
  await login(sp, 'alice@test.local', 'ClientPass123!');
  for (const u of ['/projects', '/projects/1', '/projects/1?view=list', '/tasks/1']) { await sp.goto(BASE + u); log('320px overflow', u, await sp.evaluate(() => document.documentElement.scrollWidth - innerWidth)); }
  await browser.close();
})();
