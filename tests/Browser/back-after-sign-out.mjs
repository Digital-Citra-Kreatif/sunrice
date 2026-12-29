#!/usr/bin/env node
/*
 * What the browser's Back button shows of a panel, in a real Chrome: nothing
 * once someone signed out, and the page as they left it while they haven't.
 * Run by hand against the workbench app, with playwright-core set up as in
 * smoke.mjs:
 *
 *   composer serve
 *   PLAYWRIGHT_DIR=/tmp/pw CHROMIUM_PATH=/path/to/chrome node tests/Browser/back-after-sign-out.mjs
 *
 * Every check runs four times: with and without the browser's back/forward
 * cache, on localhost and on a plain http address, where a browser has no
 * encryption (crypto.subtle).
 */
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { chromium } = require(require.resolve('playwright-core', { paths: [process.env.PLAYWRIGHT_DIR ?? process.cwd()] }));
const port = new URL(process.env.SUNRICE_URL ?? 'http://127.0.0.1:8000').port;
const only = process.env.ONLY;

const signIn = (page) => page.goto('/_workbench/login/admin@example.com').then(() => page.goto('/admin', { waitUntil: 'networkidle' }));
const memberSignsIn = (page, email = 'admin@example.com') => page.goto(`/members-login/${email}`);
/** Through the panel's own links, without a page load. */
const follow = async (page, path) => {
    await page.locator(`a[href$="${path}"]`).first().click();
    await page.waitForURL(`**${path}`);
    await page.waitForTimeout(400);
};
const signOut = async (page, to) => {
    await page.locator('[data-sidebar="footer"] button[aria-haspopup="menu"]').click();
    await page.getByRole('menuitem', { name: 'Log out', exact: true }).click();
    await page.waitForURL(`**${to}`);
};
/** Presses Back, and gives every text the page showed until it came to rest. */
const back = async (page) => {
    await page.evaluate(() => history.back());
    let seen = '';
    for (let i = 0; i < 25; i++) {
        await page.waitForTimeout(60);
        seen += await page.evaluate(() => (Number(getComputedStyle(document.documentElement).opacity) === 0 ? '' : document.body.innerText)).catch(() => '');
    }
    return seen;
};
const hides = (text, secret) => { if (text.includes(secret)) throw new Error(`still shows "${secret}"`); };
const shows = (text, wanted) => { if (!text.includes(wanted)) throw new Error(`doesn't show "${wanted}", but: ${text.slice(-300)}`); };
const at = (page, path) => { if (new URL(page.url()).pathname !== path) throw new Error(`is at ${page.url()}, not ${path}`); };

const checks = {
    'the staff sign out': async (page) => {
        await signIn(page);
        await follow(page, '/admin/products');
        await signOut(page, '/admin/login');
        for (let i = 0; i < 2; i++) hides(await back(page), 'SKU-0');
        await page.getByRole('button', { name: 'Log in', exact: true }).waitFor();
    },
    'a customer signs out': async (page) => {
        await memberSignsIn(page);
        await signOut(page, '/members-login');
        hides(await back(page), 'admin@example.com');
        at(page, '/members-login');
    },
    'the staff sign a customer out everywhere': async (page, context) => {
        await memberSignsIn(page, 'editor@example.com');
        await page.waitForTimeout(1100); // sign-ins are kept to the second
        const staff = await context.browser().newContext({ baseURL: new URL(page.url()).origin });
        const users = await staff.newPage();
        await signIn(users);
        await users.goto('/admin/users');
        await users.getByRole('button', { name: 'Actions for Eddie Editor' }).click();
        await users.getByRole('menuitem', { name: 'Sign out everywhere' }).click();
        const done = users.waitForResponse((response) => response.request().method() === 'POST');
        await users.getByRole('button', { name: 'Sign out everywhere' }).click();
        await done;
        await staff.close();
        await page.locator('a[href$="/members"]').first().click();
        await page.waitForURL('**/members-login');
        hides(await back(page), 'editor@example.com');
        at(page, '/members-login');
    },
    'the session ends, and the next click finds out': async (page, context) => {
        await signIn(page);
        await follow(page, '/admin/products');
        await context.clearCookies();
        await page.locator('a[href$="/admin/media"]').first().click();
        await page.waitForURL('**/admin/login');
        for (let i = 0; i < 2; i++) hides(await back(page), 'SKU-0');
    },
    'the session ends while they are on another page': async (page, context) => {
        await signIn(page);
        await follow(page, '/admin/products');
        await page.goto('/members-login');
        await context.clearCookies();
        hides(await back(page), 'SKU-0');
        at(page, '/admin/login');
    },
    'someone else signs in after them': async (page) => {
        await memberSignsIn(page);
        await signOut(page, '/members-login');
        await memberSignsIn(page, 'editor@example.com');
        for (let i = 0; i < 2; i++) hides(await back(page), 'admin@example.com');
    },
    'impersonating starts and ends': async (page) => {
        await signIn(page);
        await follow(page, '/admin/users');
        await page.getByRole('button', { name: 'Actions for Eddie Editor' }).click();
        await page.getByRole('menuitem', { name: 'Impersonate' }).click();
        await page.getByRole('button', { name: 'Impersonate' }).click();
        const goBack = page.getByRole('button', { name: 'Return to Admin' });
        await goBack.waitFor();
        shows(await back(page), 'Return to Admin');
        await goBack.click();
        await goBack.waitFor({ state: 'detached' });
        hides(await back(page), 'Return to Admin');
    },
    'going back in the panel keeps the scroll place': async (page) => {
        await signIn(page);
        await follow(page, '/admin/products');
        await page.evaluate(() => window.scrollTo(0, 300));
        await page.waitForTimeout(300);
        const place = await page.evaluate(() => window.scrollY);
        await page.locator('a[href$="/admin/users"]').first().click();
        await page.waitForURL('**/admin/users');
        await page.waitForTimeout(500);
        shows(await back(page), 'SKU-0');
        const now = await page.evaluate(() => window.scrollY);
        if (place === 0 || now !== place) throw new Error(`scrolled to ${now}, not ${place}`);
    },
    'coming back from another page keeps what was typed': async (page, context, { cached }) => {
        await signIn(page);
        page.on('dialog', (dialog) => dialog.accept());
        // Whether the browser keeps the whole page is its own choice each time.
        for (let i = 0, kept = false; !kept && i < (cached ? 8 : 1); i++) {
            await page.goto('/admin/account', { waitUntil: 'networkidle' });
            await page.locator('#field-name').fill('Half a name');
            await page.evaluate(() => { window.kept = true; });
            await page.goto('/members-profile');
            shows(await back(page), 'Your account');
            at(page, '/admin/account');
            kept = await page.evaluate(() => window.kept === true);
            const typed = await page.locator('#field-name').inputValue();
            if (kept && typed !== 'Half a name') throw new Error(`the field says "${typed}"`);
            if (cached && !kept && i === 7) throw new Error('the browser never kept the page');
        }
    },
};

let failed = 0;
for (const cached of [true, false]) {
    const browser = await chromium.launch({
        executablePath: process.env.CHROMIUM_PATH || undefined,
        args: ['--host-resolver-rules=MAP plain.test 127.0.0.1'],
        ignoreDefaultArgs: cached ? ['--disable-back-forward-cache'] : [],
    });
    for (const host of ['localhost', 'plain.test']) {
        for (const [name, check] of Object.entries(checks)) {
            if (only && !name.includes(only)) continue;
            const context = await browser.newContext({ baseURL: `http://${host}:${port}`, viewport: { width: 1280, height: 500 } });
            const page = await context.newPage();
            page.setDefaultTimeout(10000);
            const problems = [];
            page.on('pageerror', (error) => problems.push(error.message));
            page.on('console', (message) => { if (/encrypt/i.test(message.text())) problems.push(message.text()); });
            let problem = null;
            try { await check(page, context, { cached }); } catch (error) { problem = error.message.split('\n')[0]; }
            problem ??= problems[0] ?? null;
            if (problem) failed++;
            console.log(`${problem ? 'FAIL' : 'ok  '} ${host}${cached ? ', back/forward cache' : ''}: ${name}${problem ? ` (${problem})` : ''}`);
            await context.close();
        }
    }
    await browser.close();
}
process.exit(failed ? 1 : 0);
