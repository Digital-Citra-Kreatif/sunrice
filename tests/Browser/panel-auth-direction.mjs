// Use the local Playwright setup in smoke.mjs. Run with a seeded panel account
// whose saved locale differs from the workbench's default guest locale.
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { chromium } = require(require.resolve('playwright-core', { paths: [process.env.PLAYWRIGHT_DIR ?? process.cwd()] }));
const base = process.env.SUNRICE_URL ?? 'http://127.0.0.1:8000';
const { RTL_GUEST, RTL_ACCOUNT, RTL_EMAIL, RTL_PASSWORD } = process.env;
assert.match(base, /^http:\/\/(127\.0\.0\.1|localhost):\d+$/);
assert.ok(RTL_EMAIL && RTL_PASSWORD && RTL_GUEST !== RTL_ACCOUNT);
const direction = locale => locale === 'ar' ? 'rtl' : 'ltr';
assert.ok([RTL_GUEST, RTL_ACCOUNT].every(locale => ['en', 'ar'].includes(locale)));

const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
try {
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    await context.route('**/*', route => route.request().url().startsWith(base + '/') ? route.continue() : route.abort());
    const page = await context.newPage();
    page.setDefaultTimeout(10000);
    const results = [];
    const measure = async (stage, expectedLocale) => {
        const { lang, dir } = await page.locator('html').evaluate(root => ({ lang: root.lang, dir: root.dir }));
        const sameDocument = await page.evaluate(() => window.sunriceAuthDirectionProof === true);
        results.push({ stage, lang, dir, expectedLocale, expectedDirection: direction(expectedLocale), sameDocument });
    };

    await page.goto(base + '/admin/login');
    await page.locator('#email').waitFor();
    await page.evaluate(() => { window.sunriceAuthDirectionProof = true; });
    await measure('guest', RTL_GUEST);
    await page.locator('#email').fill(RTL_EMAIL);
    await page.locator('#password').fill(RTL_PASSWORD);
    await page.getByRole('button', { name: 'Log in', exact: true }).click();
    await page.waitForURL(url => url.pathname === '/admin');
    const sidebar = page.locator('[data-slot="sidebar"]');
    await sidebar.waitFor();
    await measure('signed-in', RTL_ACCOUNT);
    const side = await sidebar.getAttribute('data-side');
    await sidebar.locator('[data-sidebar="footer"] button[aria-haspopup="menu"]').press('Enter');
    const menu = page.getByRole('menu');
    await menu.getByRole('menuitem', { name: 'Log out', exact: true }).waitFor();
    const portalDirection = await menu.evaluate(element => getComputedStyle(element).direction);
    await menu.getByRole('menuitem', { name: 'Log out', exact: true }).click();
    await page.waitForURL(url => url.pathname === '/admin/login');
    await page.locator('#email').waitFor();
    await measure('signed-out', RTL_GUEST);

    console.log(JSON.stringify({ results, side, portalDirection }));
    for (const result of results) {
        assert.equal(result.sameDocument, true, result.stage);
        assert.equal(result.lang, result.expectedLocale, result.stage);
        assert.equal(result.dir, result.expectedDirection, result.stage);
    }
    assert.equal(side, RTL_ACCOUNT === 'ar' ? 'right' : 'left');
    assert.equal(portalDirection, direction(RTL_ACCOUNT));
} finally {
    await browser.close();
}
