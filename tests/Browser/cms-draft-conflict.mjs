#!/usr/bin/env node
/*
 * Run against a disposable, freshly seeded workbench. This changes the
 * About page's draft and published content. Playwright setup matches smoke.mjs.
 *
 * SUNRICE_URL=http://127.0.0.1:8000 PLAYWRIGHT_DIR=/tmp/pw \
 * CHROMIUM_PATH=/path/to/chrome node tests/Browser/cms-draft-conflict.mjs
 */
import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { mkdirSync } from 'node:fs';
import { createRequire } from 'node:module';
import { join } from 'node:path';

const base = new URL(process.env.SUNRICE_URL ?? 'http://127.0.0.1:8000');
assert(['127.0.0.1', '[::1]', 'localhost'].includes(base.hostname), 'Use a local workbench fixture');
const require = createRequire(import.meta.url);
const { chromium } = require(require.resolve('playwright-core', { paths: [process.env.PLAYWRIGHT_DIR ?? process.cwd()] }));
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH });
const screenshots = process.env.SMOKE_SCREENSHOTS;
if (screenshots) mkdirSync(screenshots, { recursive: true });

const edit = new URL('/admin/cms/collections/pages/entries/2/edit', base).href;
const update = new URL('/admin/cms/entries/2', base).href;
const live = new URL('/about', base).href;
const bodySelector = '.tiptap.ProseMirror';
const body = page => page.locator(bodySelector).first();
const button = (scope, name) => scope.getByRole('button', { name, exact: true });
const dialog = page => page.getByRole('dialog');
const conflict = page => page.getByRole('alert').filter({ hasText: 'Your unsaved edits are still here.' });
const photo = async (page, name) => {
    if (screenshots) await page.screenshot({ path: join(screenshots, name + '.png'), animations: 'disabled' });
};

async function open(page) {
    await page.bringToFront();
    assert((await page.goto(edit)).ok());
    await body(page).waitFor();
}

async function replaceBody(page, text) {
    await page.bringToFront();
    await body(page).focus();
    await page.keyboard.press('ControlOrMeta+a');
    await page.keyboard.insertText(text);
    assert.equal(await body(page).innerText(), text);
}

async function expectBody(page, text) {
    await page.waitForFunction(({ selector, text }) => document.querySelector(selector)?.innerText === text, { selector: bodySelector, text });
}

async function submit(page, control) {
    const response = page.waitForResponse(result => result.url() === update && result.request().method() === 'PUT');
    const redirected = page.waitForResponse(result => result.url() === edit && result.request().redirectedFrom()?.url() === update);
    await control.click();
    const mutation = await response;
    assert.equal(mutation.status(), 303);
    const { props } = await (await redirected).json();

    return { payload: mutation.request().postDataJSON(), props };
}

try {
    const context = await browser.newContext({ viewport: { width: 1440, height: 1050 } });
    await context.route('**/*', route => new URL(route.request().url()).origin === base.origin ? route.continue() : route.abort());
    const a = await context.newPage();
    const b = await context.newPage();
    const reader = await context.newPage();
    for (const page of [a, b, reader]) page.setDefaultTimeout(30_000);
    assert((await a.goto(new URL('/_workbench/login/admin@example.com', base).href)).ok());
    const liveText = async () => {
        assert((await reader.goto(live)).ok());
        return reader.locator('article').innerText();
    };

    const baseline = await liveText();
    const run = randomUUID();
    const local = 'Local draft ' + run + ' — مرحبا';
    const retained = local + '日本';
    const firstSave = 'Saved on the first tab ' + run;
    const secondSave = 'Saved during confirmation ' + run;
    assert(!baseline.includes(run));

    await open(a);
    await open(b);
    await replaceBody(b, local);
    const ime = await context.newCDPSession(b);
    await ime.send('Input.imeSetComposition', { text: 'に', selectionStart: 1, selectionEnd: 1 });
    await ime.send('Input.imeSetComposition', { text: '日本', selectionStart: 2, selectionEnd: 2 });
    await ime.send('Input.insertText', { text: '日本' });
    await expectBody(b, retained);

    await replaceBody(a, firstSave);
    const first = await submit(a, button(a, 'Save draft'));
    assert.deepEqual(first.props.errors, {});
    await open(a);
    await b.bringToFront();
    const refused = await submit(b, button(b, 'Publish changes'));
    assert.equal(refused.payload.publish, true);
    assert(refused.props.errors.version);
    await conflict(b).waitFor();
    await expectBody(b, retained);
    assert.equal(await liveText(), baseline);
    await photo(b, 'cms-draft-conflict');

    await button(b, 'Save mine anyway').click();
    await dialog(b).waitFor();
    await photo(b, 'cms-draft-conflict-confirm');
    await replaceBody(a, secondSave);
    const second = await submit(a, button(a, 'Save draft'));
    assert.deepEqual(second.props.errors, {});

    await b.bringToFront();
    const refusedAgain = await submit(b, button(dialog(b), 'Save mine anyway'));
    assert.equal(refusedAgain.payload.version, first.props.entry.version);
    assert.equal(refusedAgain.payload.publish, false);
    assert(refusedAgain.props.errors.version);
    assert(refusedAgain.props.values.data.body.includes(secondSave));
    await conflict(b).waitFor();
    await expectBody(b, retained);

    await button(b, 'Load saved draft').click();
    await button(dialog(b), 'Cancel').click();
    await conflict(b).waitFor();
    await expectBody(b, retained);
    await button(b, 'Save mine anyway').click();
    const recovered = await submit(b, button(dialog(b), 'Save mine anyway'));
    assert.equal(recovered.payload.version, second.props.entry.version);
    assert.equal(recovered.payload.publish, false);
    assert.deepEqual(recovered.props.errors, {});
    await conflict(b).waitFor({ state: 'hidden' });
    await expectBody(b, retained);
    assert.equal(await liveText(), baseline);

    await open(b);
    await expectBody(b, retained);
    const published = await submit(b, button(b, 'Publish changes'));
    assert.equal(published.payload.publish, true);
    assert.deepEqual(published.props.errors, {});
    assert((await liveText()).includes(retained));

    await open(a);
    await open(b);
    await replaceBody(b, 'Unsaved edit to discard ' + run);
    await replaceBody(a, 'Latest saved draft ' + run);
    const latest = await submit(a, button(a, 'Save draft'));
    assert.deepEqual(latest.props.errors, {});
    await b.bringToFront();
    const stale = await submit(b, button(b, 'Save draft'));
    assert(stale.props.errors.version);
    await conflict(b).waitFor();
    await button(b, 'Load saved draft').click();
    await button(dialog(b), 'Load saved draft').click();
    await conflict(b).waitFor({ state: 'hidden' });
    await expectBody(b, 'Latest saved draft ' + run);
    assert((await liveText()).includes(retained));

    console.log('CMS draft conflict passed through two tabs, IME, reload, and explicit publish.');
} finally {
    await browser.close();
}
