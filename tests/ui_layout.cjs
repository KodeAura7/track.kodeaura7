// Look-and-feel / device checks at 375, 768 and 1280 px. See docs/UI_TEST.md.
// Needs the seed data from docs/UI_TEST.md (owner, Alice [can create], Bob [cannot], Cara [no projects]).
//   NODE_PATH=/tmp/ka7test/pw/node_modules node tests/ui_layout.cjs
const { chromium } = require('playwright-core');
const fs = require('fs');
const BASE = 'http://127.0.0.1:8099';
const SHOTS = process.env.SHOTS || '/tmp/ka7test/ui';
fs.mkdirSync(SHOTS, { recursive: true });
const exe = process.env.CHROME || (process.env.HOME + '/Library/Caches/ms-playwright/chromium-1243/chrome-mac-arm64/Google Chrome for Testing.app/Contents/MacOS/Google Chrome for Testing');
const SIZES = [['phone', 375, 667], ['tablet', 768, 1024], ['desktop', 1280, 800]];
const out = [];
const log = (...a) => { const s = a.join(' '); out.push(s); console.log(s); };

async function login(page, email, pw) {
  await page.goto(BASE + '/login');
  await page.fill('input[name=email]', email); await page.fill('input[name=password]', pw);
  await Promise.all([page.waitForURL('**/projects'), page.click('button[type=submit]')]);
}

async function measure(page) {
  return page.evaluate(() => {
    const vw = window.innerWidth;
    const de = document.documentElement;
    const bodyBg = getComputedStyle(document.body).backgroundColor;
    const logo = document.querySelector('img[src*="logo"]');
    const lr = logo && logo.getBoundingClientRect();
    // small tap targets: visible buttons/links/inputs/selects under 44x44 (links inside running text are ignored)
    const small = [];
    document.querySelectorAll('button, a.btn, nav a, select, input:not([type=hidden]):not([type=checkbox]), .seg a, summary, [role=button], .switch').forEach(el => {
      const r = el.getBoundingClientRect(); const cs = getComputedStyle(el);
      if (r.width === 0 || r.height === 0 || cs.visibility === 'hidden') return;
      if (r.height < 44 || r.width < 44) small.push((el.tagName + '.' + (el.className || '') + ' "' + (el.textContent || el.name || '').trim().slice(0, 24) + '" ' + Math.round(r.width) + 'x' + Math.round(r.height)));
    });
    // elements poking outside the viewport (excluding the scrollable board)
    const wide = [];
    document.querySelectorAll('body *').forEach(el => {
      if (el.closest('.board, .board-scroll, [data-scroll]')) return;
      const r = el.getBoundingClientRect();
      if (r.width && r.right > vw + 1) wide.push(el.tagName + '.' + el.className + ' right=' + Math.round(r.right));
    });
    // smallest text
    let minFont = 99;
    document.querySelectorAll('body *').forEach(el => { if (el.childNodes.length && [...el.childNodes].some(n => n.nodeType === 3 && n.textContent.trim())) minFont = Math.min(minFont, parseFloat(getComputedStyle(el).fontSize)); });
    return { vw, scrollW: de.scrollWidth, bodyBg, logoTop: lr ? Math.round(lr.top) : null, logoH: lr ? Math.round(lr.height) : null, small, wide: wide.slice(0, 5), minFont };
  });
}

(async () => {
  const browser = await chromium.launch({ executablePath: exe });
  const errors = [];
  for (const [label, w, h] of SIZES) {
    log('\n=== ' + label + ' ' + w + 'px ===');
    for (const [who, email, pw] of [['owner', 'owner@test.local', 'OwnerPass123!'], ['alice', 'alice@test.local', 'ClientPass123!'], ['bob', 'bob@test.local', 'ClientPass123!'], ['cara', 'cara@test.local', 'ClientPass123!']]) {
      const ctx = await browser.newContext({ viewport: { width: w, height: h }, hasTouch: w < 800, isMobile: w < 800, deviceScaleFactor: 2 });
      const page = await ctx.newPage();
      page.on('pageerror', e => errors.push(who + '@' + w + ': ' + e.message));
      page.on('console', m => { if (m.type() === 'error') errors.push(who + '@' + w + ' console: ' + m.text()); });
      let pages;
      if (who === 'owner') pages = ['/login', '/projects', '/projects/1', '/projects/1?view=list', '/projects/2', '/tasks/1', '/admin/clients', '/admin/clients/new', '/admin/clients/10/edit', '/admin/projects', '/admin/projects/new', '/nope'];
      else if (who === 'alice') pages = ['/projects', '/projects/1', '/projects/1?view=list', '/tasks/1', '/admin/clients'];
      else if (who === 'bob') pages = ['/projects/2', '/projects/2?view=list'];
      else pages = ['/projects'];
      if (who === 'owner') { await page.goto(BASE + '/login'); await measure(page).then(m => report(label, 'login (signed out)', m, page, who, '/login')); await page.screenshot({ path: `${SHOTS}/${label}-login.png`, fullPage: true }); }
      await login(page, email, pw);
      for (const p of pages) {
        if (who === 'owner' && p === '/login') continue;
        await page.goto(BASE + p);
        await page.waitForLoadState('networkidle');
        const m = await measure(page);
        await report(label, p, m, page, who, p);
        await page.screenshot({ path: `${SHOTS}/${label}-${who}-${p.replace(/[^a-z0-9]+/gi, '_')}.png`, fullPage: true });
      }
      await ctx.close();
    }
  }
  log('\nJS errors: ' + (errors.length ? '\n' + errors.join('\n') : 'none'));
  fs.writeFileSync(SHOTS + '/results.txt', out.join('\n'));
  await browser.close();

  async function report(label, p, m, page, who) {
    const over = m.scrollW - m.vw;
    const flags = [];
    if (over > 0) flags.push('H-SCROLL +' + over + 'px');
    if (m.bodyBg !== 'rgb(255, 255, 255)') flags.push('bg=' + m.bodyBg);
    if (m.wide.length) flags.push('WIDE: ' + m.wide.join(' | '));
    if (m.minFont < 12) flags.push('tiny text ' + m.minFont + 'px');
    log(`${who} ${p}: logoTop=${m.logoTop} logoH=${m.logoH} ${flags.length ? '!! ' + flags.join('; ') : 'ok'}`);
    if (m.small.length) log('   small targets (' + m.small.length + '): ' + [...new Set(m.small)].slice(0, 8).join(' ; '));
  }
})();
