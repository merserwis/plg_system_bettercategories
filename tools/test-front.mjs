// Front-end regression test of Better Categories, as a guest, before every release (1.11.1).
// Reads only: its user agent says HeadlessChrome, so the filter-statistics beacon is refused by the site.
//
//   node tools/test-front.mjs [base-url]        (default http://127.0.0.1:18091 = gbx-web)
//
// Pages (env, paths under the base): BC_TOP  a category whose tiles have subcategories,
//   BC_LIST a category with filters, BC_MENU (optional) a page holding the store menu module.
// Playwright: PW_CORE (playwright-core index.mjs) and PW_CHROME (headless_shell), defaults of the DGX .3 host.
// Exit code 0 = every check passed. The browser is our own child process, always closed.

const HOME = process.env.HOME;
const PW = process.env.PW_CORE || `${HOME}/.npm/_npx/705bc6b22212b352/node_modules/playwright-core/index.mjs`;
const CHROME = process.env.PW_CHROME || `${HOME}/.cache/ms-playwright/chromium_headless_shell-1217/chrome-linux/headless_shell`;
const BASE = (process.argv[2] || 'http://127.0.0.1:18091').replace(/\/$/, '');
const TOP = process.env.BC_TOP || '/component/gridbox/mierniki';
const LIST = process.env.BC_LIST || '/component/gridbox/mierniki/przenosne/multimetry';
const MENU = process.env.BC_MENU || '';

const { chromium } = await import(PW);
const results = [];
const check = async (name, fn) => {
  try {
    const note = await fn();
    results.push([true, name, note || '']);
  } catch (e) {
    results.push([false, name, String(e.message || e).split('\n')[0]]);
  }
};
const assert = (ok, msg) => { if (!ok) throw new Error(msg); };

const DESKTOP = { viewport: { width: 1280, height: 900 } };
const PHONE = { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 };

const browser = await chromium.launch({ executablePath: CHROME, args: ['--no-sandbox'] });
try {
  // a page with its script errors collected (a missing image of a test copy is not an error of the page)
  const open = async (ctx, path) => {
    const page = await ctx.newPage();
    page.errors = [];
    page.on('pageerror', (e) => page.errors.push(e.message));
    const res = await page.goto(BASE + path, { waitUntil: 'load', timeout: 120000 });
    assert(res && res.status() === 200, `${path}: HTTP ${res && res.status()}`);
    // a cookie consent dialog (MerTools) covers the page: refused, as a visitor who wants nothing more would
    const no = page.locator('.mtc .mtc-no:visible');
    if (await no.count()) {
      await no.first().click();
      await page.waitForTimeout(300);
    }
    return page;
  };
  const boxes = (page, sel) => page.$$eval(sel, (els) => els.map((e) => { const r = e.getBoundingClientRect(); return [Math.round(r.left), Math.round(r.top), Math.round(r.width), Math.round(r.height)]; }));

  const desk = await browser.newContext(DESKTOP);
  const phone = await browser.newContext(PHONE);
  const nojs = await browser.newContext({ ...DESKTOP, javaScriptEnabled: false });

  await check('desktop: tiles, site.js, no script error', async () => {
    const page = await open(desk, TOP);
    assert(await page.locator('.bettercategories-list').count() > 0, 'no .bettercategories-list');
    assert(await page.locator('script[src*="plg_system_bettercategories/js/site.js"]').count() === 1, 'site.js not once in the page');
    const b = await boxes(page, '.bettercategories-list > .bettercategories-item');
    assert(b.length > 1, `only ${b.length} tiles`);
    for (let i = 0; i < b.length; i++) {
      for (let j = i + 1; j < b.length; j++) {
        const [x1, y1, w1, h1] = b[i], [x2, y2, w2, h2] = b[j];
        assert(x1 + w1 <= x2 + 1 || x2 + w2 <= x1 + 1 || y1 + h1 <= y2 + 1 || y2 + h2 <= y1 + 1, `tiles ${i} and ${j} overlap`);
      }
    }
    // Column by column (1.10.1): every column of the grid holds a tile (multicol had left the last one empty)
    const cols = await page.$eval('.bettercategories', (n) => n.classList.contains('bettercategories--columns')
      ? getComputedStyle(n.querySelector('.bettercategories-list')).gridTemplateColumns.split(' ').length : 0);
    if (cols) {
      const used = new Set(b.map((x) => x[0])).size;
      assert(used === Math.min(cols, b.length), `columns layout: tiles in ${used} of ${cols} columns`);
    }
    assert(!page.errors.length, page.errors.join('; '));
    await page.close();
    return `${b.length} tiles${cols ? `, ${cols} columns` : ''}`;
  });

  // in the Row by row layout a drawer opens under its tile and moves the rows below down: no tile may move sideways
  await check('desktop: hover on a tile with subcategories moves no tile sideways', async () => {
    const page = await open(desk, TOP);
    const li = page.locator('.bettercategories-has-sub').first();
    assert(await li.count() === 1, 'no tile with subcategories');
    await li.scrollIntoViewIfNeeded();
    const before = await boxes(page, '.bettercategories-list > .bettercategories-item');
    await li.hover();
    await page.waitForTimeout(500);
    const after = await boxes(page, '.bettercategories-list > .bettercategories-item');
    assert(JSON.stringify(before.map((x) => x[0])) === JSON.stringify(after.map((x) => x[0])), 'tiles moved sideways on hover');
    await page.close();
  });

  await check('phone: no sideways scroll, subcategory toggle opens and Escape closes', async () => {
    const page = await open(phone, TOP);
    const over = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    assert(over <= 1, `page ${over}px wider than the screen`);
    const li = page.locator('.bettercategories-has-sub').first();
    const toggle = li.locator('.bettercategories-toggle');
    assert(await toggle.count() === 1, 'no subcategory toggle');
    await toggle.scrollIntoViewIfNeeded();
    await toggle.tap();
    await page.waitForTimeout(400);
    assert(await toggle.getAttribute('aria-expanded') === 'true', 'toggle not expanded');
    assert(await li.locator('.bettercategories-sub').isVisible(), 'subcategories not visible');
    await toggle.focus();
    await page.keyboard.press('Escape');
    await page.waitForTimeout(400);
    assert(await toggle.getAttribute('aria-expanded') === 'false', 'Escape did not close');
    assert(!page.errors.length, page.errors.join('; '));
    await page.close();
  });

  await check('filters: a choice narrows the list and the page is signed for the statistics', async () => {
    const page = await open(desk, LIST);
    const count = () => page.locator('.ba-blog-post').count();
    const before = await count();
    // the option with the fewest products: it must narrow the list
    const options = page.locator('.bcf-group--field .bcf-option:has(input[type=checkbox]:not(:checked))');
    const n = await options.evaluateAll((els) => els.map((e) => parseInt((e.querySelector('.bcf-count') || {}).textContent, 10) || 1e9));
    assert(n.length > 0, 'no option of a list filter');
    const expected = Math.min(...n);
    const option = options.nth(n.indexOf(expected)).locator('input');
    await option.scrollIntoViewIfNeeded();
    await option.check({ force: true });
    // auto-apply (AJAX) or the Apply button
    if (await page.locator('.bcf-root.bcf-auto').count() === 0) {
      await page.locator('.bcf-apply').first().click();
    }
    await page.waitForFunction(() => /[?&]f-/.test(location.search) && !document.querySelector('.is-loading'), null, { timeout: 30000 });
    await page.waitForTimeout(300);
    const after = await count();
    assert(after === Math.min(expected, before), `${after} products shown, the option says ${expected} (before: ${before})`);
    assert(await page.locator('[data-bcf-stat][data-bcf-sig]').count() > 0, 'filtered page without signed statistics data');
    assert(!page.errors.length, page.errors.join('; '));
    await page.close();
    return `${before} → ${after} products`;
  });

  await check('phone: filters drawer opens and closes', async () => {
    const page = await open(phone, LIST);
    const btn = page.locator('[data-bcf-open]').first();
    assert(await btn.isVisible(), 'no visible filters button');
    await btn.scrollIntoViewIfNeeded();
    await btn.tap();
    const panel = page.locator('[data-bcf-panel]').first();
    await page.waitForTimeout(400);
    assert(await panel.evaluate((p) => p.classList.contains('is-open')), 'drawer not open');
    await page.locator('button[data-bcf-close]:visible').first().tap();
    await page.waitForTimeout(400);
    assert(!(await panel.evaluate((p) => p.classList.contains('is-open'))), 'drawer not closed');
    await page.close();
  });

  await check('without JavaScript: tile links and the Apply button', async () => {
    const page = await open(nojs, TOP);
    assert(await page.locator('.bettercategories-link[href]').count() > 0, 'no tile links');
    await page.close();
    const list = await open(nojs, LIST);
    assert(await list.locator('[data-bcf-form] .bcf-apply').first().isVisible(), 'Apply not visible');
    await list.close();
  });

  await check('description (when the page has one folded): Read more opens it', async () => {
    const page = await open(desk, TOP);
    const t = page.locator('.bettercategories-desc--fold:not(.is-short) .bettercategories-desc-toggle').first();
    if (await t.count() === 0) {
      await page.close();
      return 'skipped: no folded description';
    }
    await t.scrollIntoViewIfNeeded();
    await t.click();
    await page.waitForTimeout(600);
    assert(await t.getAttribute('aria-expanded') === 'true', 'not opened');
    await page.close();
  });

  if (MENU) {
    await check('store menu: opens and Escape closes (desktop and phone)', async () => {
      for (const ctx of [desk, phone]) {
        const page = await open(ctx, MENU);
        const btn = page.locator('.bcm button[aria-expanded]:visible').first();
        assert(await btn.count() === 1, 'no visible menu button');
        await btn.click();
        await page.waitForTimeout(400);
        assert(await btn.getAttribute('aria-expanded') === 'true', 'menu not opened');
        assert(await page.locator('.bcm-panel:visible').count() > 0, 'no visible panel');
        await page.keyboard.press('Escape');
        await page.waitForTimeout(400);
        assert(await btn.getAttribute('aria-expanded') === 'false', 'Escape did not close');
        assert(!page.errors.length, page.errors.join('; '));
        await page.close();
      }
    });
  }
} finally {
  await browser.close();
}

for (const [ok, name, note] of results) {
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${note ? '  — ' + note : ''}`);
}
const failed = results.filter((r) => !r[0]).length;
console.log(failed ? `${failed} of ${results.length} failed` : `all ${results.length} passed`);
process.exit(failed ? 1 : 0);
