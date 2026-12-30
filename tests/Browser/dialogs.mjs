#!/usr/bin/env node
/*
 * Checks the shared dialogs of the workbench app in a real Chromium: none is
 * taller than the screen, everything in it can be reached by touch, wheel and
 * keyboard, the focus goes back to what opened it, and what was filled in
 * isn't thrown away without asking. Run by hand like
 * smoke.mjs, with the same variables (SMOKE_SCREENSHOTS for screenshots).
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

const screens = [
    { width: 360, height: 640, touch: true },
    { width: 740, height: 360, touch: true },
    { width: 1440, height: 900, touch: false },
];
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH });
let failed = 0;

for (const { width, height, touch } of screens) {
    for (const colorScheme of ['light', 'dark']) {
        const name = `${width}x${height}-${colorScheme}`;
        const context = await browser.newContext({ viewport: { width, height }, hasTouch: touch, isMobile: touch, colorScheme });
        const page = await context.newPage();
        page.setDefaultTimeout(10_000);
        const shot = (what) => (shots ? page.screenshot({ path: join(shots, `${name}-${what}.png`) }) : undefined);
        try {
            await page.goto(`${base}/_workbench/login/admin@example.com`);
            await page.goto(`${base}/admin/products`, { waitUntil: 'networkidle' });
            await check(page, { width, height, touch, shot });
            console.log(`ok   ${name}`);
        } catch (error) {
            failed++;
            await shot('failed');
            console.error(`FAIL ${name}: ${error.message}`);
        }
        await context.close();
    }
}
await browser.close();
process.exit(failed ? 1 : 0);

async function check(page, { width, height, touch, shot }) {
    const press = (target) => (touch ? target.tap() : target.click());
    const rowMenu = page.locator('tbody tr').first().locator('[aria-haspopup="menu"]');
    const onScreen = async (target, what) => {
        await page.waitForTimeout(400); // the entrance
        const box = await target.boundingBox();
        assert.ok(box && box.x >= 0 && box.y >= 0 && box.x + box.width <= width + 0.5 && box.y + box.height <= height + 0.5, `${what} leaves the screen: ${JSON.stringify(box)}`);
    };
    const focused = (target, what) => target.and(page.locator(':focus')).waitFor({ timeout: 3000 }).catch(() => assert.fail(`${what} has no focus`));

    // From a row's menu, with the keyboard: a long text, a select and a date.
    const dialog = page.getByRole('alertdialog');
    const open = async () => {
        await rowMenu.focus();
        await page.keyboard.press('Enter');
        await page.getByRole('menuitem', { name: 'Schedule' }).press('Enter');
        await dialog.getByRole('combobox').first().waitFor();
    };
    await open();
    await onScreen(dialog, 'The dialog');
    await shot('dialog-top');
    assert.ok(await dialog.evaluate((node) => node.scrollWidth <= node.clientWidth), 'The dialog scrolls sideways');
    await page.keyboard.press('Escape');
    await dialog.waitFor({ state: 'detached' });
    await focused(rowMenu, 'The row\'s menu button');

    // By touch or wheel to its end.
    await open();
    await page.waitForTimeout(400);
    if (await dialog.evaluate((node) => node.scrollHeight > node.clientHeight)) {
        const middle = { x: width / 2, y: height / 2 };
        if (touch) {
            const cdp = await page.context().newCDPSession(page);
            const finger = (type, y) => cdp.send('Input.dispatchTouchEvent', { type, touchPoints: y === undefined ? [] : [{ x: middle.x, y }] });
            await finger('touchStart', height - 60);
            for (let y = height - 70; y > 40; y -= 10) await finger('touchMove', y);
            await finger('touchEnd');
        } else {
            await page.mouse.move(middle.x, middle.y);
            await page.mouse.wheel(0, 2000);
        }
        await page.waitForFunction(() => { const node = document.querySelector('[role=alertdialog]'); return node.scrollTop + node.clientHeight >= node.scrollHeight - 1; }, null, { timeout: 3000 });
    }
    await onScreen(dialog.getByRole('button', { name: 'Schedule' }), 'The dialog\'s button');
    await press(dialog.getByRole('combobox').first());
    await onScreen(page.getByRole('listbox'), 'The select\'s list');
    await shot('dialog-select');
    await press(page.getByRole('option', { name: 'Bandung' }));
    const date = dialog.locator('[aria-haspopup="dialog"]');
    await press(date);
    const calendar = page.locator('[data-slot="popover-content"]');
    await calendar.waitFor();
    await onScreen(calendar, 'The calendar');
    await shot('dialog-date');
    await press(calendar.locator('button:not([disabled])', { hasText: /^15$/ }).first());
    await page.waitForTimeout(400);
    if (await calendar.isVisible()) await page.keyboard.press('Escape');
    await calendar.waitFor({ state: 'detached' });
    if (await dialog.isVisible()) {
        await shot('dialog-end');
        // With something filled in, nothing is thrown away without asking.
        const question = page.getByRole('alertdialog', { name: 'Discard what you typed?' });
        await page.keyboard.press('Escape');
        await onScreen(question, 'The question');
        await shot('dialog-discard');
        await press(question.getByRole('button', { name: 'Keep editing' }));
        await question.waitFor({ state: 'detached' });
        assert.match(await dialog.getByRole('combobox').first().innerText(), /Bandung/);
        await press(dialog.getByRole('button', { name: 'Cancel' }));
        await press(question.getByRole('button', { name: 'Discard' }));
    }
    await dialog.waitFor({ state: 'detached' });
    await focused(rowMenu, 'The row\'s menu button, after touch');

    // The command search, over whatever has the focus.
    await rowMenu.focus();
    await page.keyboard.press('Control+k');
    const palette = page.getByRole('dialog');
    await palette.getByRole('combobox').waitFor();
    await onScreen(palette, 'The command search');
    await shot('command');
    await page.keyboard.press('Escape');
    await palette.waitFor({ state: 'detached' });
    await focused(rowMenu, 'What was focused before the command search');

    // A row that goes: the page's content.
    const name = await page.locator('tbody tr').first().innerText();
    await rowMenu.press('Enter');
    await page.getByRole('menuitem', { name: /Delete|trash/i }).press('Enter');
    await dialog.locator('button').last().press('Enter');
    await page.waitForFunction((gone) => (document.querySelector('tbody tr')?.innerText ?? gone) !== gone, name);
    await focused(page.locator('main'), 'The page\'s content');
    await shot('after-delete');
}
