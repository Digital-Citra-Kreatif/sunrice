#!/usr/bin/env node
/*
 * Checks in a real Chromium that the browser's Back and Forward ask before
 * they leave a form with something typed, as a link does: one step, several
 * at once and impatient presses; and that they never ask otherwise. Run by
 * hand like smoke.mjs, with the same variables.
 */
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { mkdirSync } from 'node:fs';
import { join } from 'node:path';

const require = createRequire(import.meta.url);
const { chromium } = require(require.resolve('playwright-core', { paths: [process.env.PLAYWRIGHT_DIR ?? process.cwd()] }));
const base = (process.env.SUNRICE_URL ?? 'http://127.0.0.1:8000').replace(/\/$/, '');
const shots = process.env.SMOKE_SCREENSHOTS;
if (shots) mkdirSync(shots, { recursive: true });

const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH });
let failed = 0;

/** Products, a product, the settings, then the store's: pages of one document, on the last. */
async function open() {
    const context = await browser.newContext({ viewport: { width: 1400, height: 900 } });
    const page = await context.newPage();
    page.setDefaultTimeout(10_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${base}/_workbench/login/admin@example.com`);
    await page.goto(`${base}/admin/products`, { waitUntil: 'networkidle' });
    const cdp = await context.newCDPSession(page);
    const tab = {
        page,
        errors,
        dialog: page.getByRole('alertdialog'),
        name: page.getByRole('textbox', { name: 'Name' }).first(),
        path: () => new URL(page.url()).pathname,
        /** The browser's own Back (-1), Forward (1), or a choice from the list under them. */
        async press(steps) {
            const { currentIndex, entries } = await cdp.send('Page.getNavigationHistory');
            await cdp.send('Page.navigateToHistoryEntry', { entryId: entries[currentIndex + steps].id });
        },
        async at(path) {
            await page.waitForURL(`${base}${path}`);
            await page.waitForTimeout(500);
            assert.equal(tab.path(), path);
        },
        async asks() {
            await tab.dialog.waitFor();
            await page.waitForTimeout(300);
        },
        async quiet() {
            await page.waitForTimeout(700); // longer than the dialog takes to go
            assert.equal(await tab.dialog.count(), 0, 'It asks');
        },
        choose: (button) => tab.dialog.getByRole('button', { name: button, exact: true }).click(),
    };
    await page.locator('tbody tr a').first().click();
    await page.waitForURL(/products\/\d+\/edit/);
    tab.product = tab.path();
    await page.waitForTimeout(400);
    await page.locator('a[href$="/admin/settings"]').first().click();
    await page.locator('a[href$="/admin/settings/store"]').first().click();
    await tab.at('/admin/settings/store');
    return tab;
}

const cases = {
    async 'one step back: stay, stay with Esc, then leave'(tab) {
        await tab.name.fill('Typed');
        await tab.press(-1);
        await tab.asks();
        assert.equal(tab.path(), '/admin/settings/store');
        if (shots) await tab.page.screenshot({ path: join(shots, 'back-asks.png') });
        await tab.choose('Stay');
        await tab.quiet();
        assert.equal(await tab.name.inputValue(), 'Typed');
        await tab.press(-1);
        await tab.asks();
        await tab.page.keyboard.press('Escape');
        await tab.quiet();
        assert.equal(await tab.name.inputValue(), 'Typed');
        await tab.press(-1); // Esc doesn't count as using the page
        await tab.asks();
        await tab.choose('Leave without saving');
        await tab.page.waitForURL((url) => url.pathname !== '/admin/settings/store');
        await tab.quiet();
        // And Forward, back to a form without what was typed.
        await tab.press(1);
        await tab.at('/admin/settings/store');
        await tab.quiet();
        assert.notEqual(await tab.name.inputValue(), 'Typed');
    },
    async 'several steps back at once'(tab) {
        await tab.name.fill('Typed');
        const steps = await tab.page.evaluate((path) => navigation.entries().findIndex((entry) => entry.url.endsWith(path)) - navigation.currentEntry.index, '/admin/products');
        assert.ok(steps < -1);
        await tab.press(steps);
        await tab.asks();
        assert.equal(tab.path(), '/admin/settings/store');
        await tab.choose('Stay');
        await tab.quiet();
        assert.equal(await tab.name.inputValue(), 'Typed');
        await tab.press(steps);
        await tab.asks();
        await tab.choose('Leave without saving');
        await tab.at('/admin/products');
        await tab.quiet();
        await tab.page.locator('tbody tr').first().waitFor();
        // The pages between are still there.
        await tab.press(1);
        await tab.at(tab.product);
        await tab.quiet();
    },
    async 'forward'(tab) {
        await tab.press(-1);
        await tab.page.waitForTimeout(500);
        while (tab.path() !== tab.product) { await tab.press(-1); await tab.page.waitForTimeout(500); }
        await tab.name.fill('Typed');
        await tab.press(1);
        await tab.asks();
        assert.equal(tab.path(), tab.product);
        await tab.choose('Stay');
        assert.equal(await tab.name.inputValue(), 'Typed');
        await tab.press(1);
        await tab.asks();
        await tab.choose('Leave without saving');
        await tab.page.waitForURL((url) => url.pathname.startsWith('/admin/settings'));
        await tab.quiet();
    },
    async 'pressing Back again while it asks'(tab) {
        await tab.name.fill('Typed');
        for (let i = 0; i < 4; i++) { await tab.press(-1); await tab.page.waitForTimeout(i * 40); }
        await tab.asks();
        assert.equal(tab.path(), '/admin/settings/store');
        await tab.choose('Stay');
        await tab.quiet();
        assert.equal(await tab.name.inputValue(), 'Typed');
    },
    async 'nothing typed, and typed but saved'(tab) {
        await tab.press(-1);
        await tab.page.waitForURL((url) => url.pathname !== '/admin/settings/store');
        await tab.quiet();
        await tab.press(1);
        await tab.at('/admin/settings/store');
        await tab.name.fill(`Store ${Date.now()}`);
        await tab.page.keyboard.press('Control+s');
        await tab.page.getByText('Saved.').waitFor();
        await tab.page.waitForTimeout(500);
        await tab.press(-1);
        await tab.page.waitForURL((url) => url.pathname !== '/admin/settings/store');
        await tab.quiet();
    },
    async 'a link still asks once'(tab) {
        await tab.name.fill('Typed');
        await tab.page.locator('a[href$="/admin/products"]').first().click();
        await tab.asks();
        await tab.choose('Leave without saving');
        await tab.at('/admin/products');
        await tab.quiet();
        await tab.press(-1);
        await tab.at('/admin/settings/store');
        await tab.quiet();
    },
    async 'signing out, then Back'(tab) {
        await tab.name.fill('Typed');
        await tab.press(-1);
        await tab.asks();
        await tab.choose('Stay');
        await tab.quiet();
        await tab.page.locator('[data-slot="dropdown-menu-trigger"]', { hasText: 'Admin' }).last().click();
        await tab.page.getByRole('menuitem', { name: /Sign out|Log out/ }).click();
        await tab.page.waitForURL(/login/);
        await tab.page.waitForTimeout(500);
        await tab.press(-1);
        await tab.page.waitForTimeout(1500);
        assert.equal(await tab.page.getByLabel('Password').count(), 1, 'Not the sign-in page');
        assert.equal(await tab.page.getByText('Payment API key').count(), 0);
        assert.equal(await tab.dialog.count(), 0);
    },
};

for (const [name, run] of Object.entries(cases)) {
    const tab = await open();
    try {
        await run(tab);
        assert.deepEqual(tab.errors, []);
        console.log(`ok   ${name}`);
    } catch (error) {
        failed++;
        if (shots) await tab.page.screenshot({ path: join(shots, `failed-${name.replace(/\W+/g, '-')}.png`) });
        console.error(`FAIL ${name}: ${error.message}`);
    }
    await tab.page.context().close();
}
await browser.close();
process.exit(failed ? 1 : 0);
