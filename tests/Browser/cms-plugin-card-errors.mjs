/*
 * Uses the local workbench and Playwright setup described in smoke.mjs.
 * A synthetic editor card receives controlled validation responses, so no CMS
 * content is saved. Run with SUNRICE_URL and optional SMOKE_SCREENSHOTS.
 */
import assert from 'node:assert/strict';
import { mkdirSync } from 'node:fs';
import { createRequire } from 'node:module';
import { join } from 'node:path';

const require = createRequire(import.meta.url);
const { chromium } = require(require.resolve('playwright-core', { paths: [process.env.PLAYWRIGHT_DIR ?? process.cwd()] }));
const base = process.env.SUNRICE_URL ?? 'http://127.0.0.1:8000';
assert.match(base, /^http:\/\/(127\.0\.0\.1|localhost):\d+$/);
const screenshots = process.env.SMOKE_SCREENSHOTS;
if (screenshots) mkdirSync(screenshots, { recursive: true });

const cardTitle = 'Fixture editor card';
const cardUrl = base + '/admin/cms/fixture-editor-card';
const values = { fixture_primary: 'Saved primary', fixture_secondary: 'Saved secondary' };
const fields = Object.keys(values).map(name => ({
    kind: 'field', type: 'text', name, label: name, span: 1,
}));
const dataScript = /(<script\b[^>]*data-page="app"[^>]*>)([\s\S]*?)(<\/script>)/;

const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
try {
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    await context.route('**/*', route => route.request().url().startsWith(base + '/') ? route.continue() : route.abort());
    assert.equal((await context.request.get(base + '/_workbench/login/admin@example.com', { maxRedirects: 0 })).status(), 302);
    const page = await context.newPage();
    page.setDefaultTimeout(10000);
    await page.goto(base + '/admin/cms/taxonomies/topics/terms');
    const edit = await page.locator('a[href*="/admin/cms/taxonomies/topics/terms/"][href*="/edit"]').first().evaluate(link => link.href);

    await page.route(edit, async route => {
        const response = await route.fetch();
        const html = await response.text();
        assert.match(html, dataScript);
        const body = html.replace(dataScript, (_, prefix, data, suffix) => {
            const fixture = JSON.parse(data);
            fixture.props.cards = [{
                key: 'fixture', title: cardTitle, url: cardUrl, values,
                sections: [{ kind: 'section', columns: 1, title: null, fields }],
            }];
            return prefix + JSON.stringify(fixture).replace(/</g, '\\u003c') + suffix;
        });
        await route.fulfill({ response, body });
    }, { times: 1 });
    await page.goto(edit);

    const initial = JSON.parse(await page.locator('script[data-page=app]').textContent());
    const header = page.getByRole('button', { name: cardTitle, exact: true });
    const card = page.locator('[data-slot=card]').filter({ has: header }).last();
    const save = card.locator('button').filter({ hasText: /^Save$/ });
    const primary = card.locator('#field-fixture_primary');
    const secondary = card.locator('#field-fixture_secondary');
    const primaryError = card.locator('#field-fixture_primary-error');
    const secondaryError = card.locator('#field-fixture_secondary-error');

    async function saveWhileCollapsing(errors) {
        let release;
        const wait = new Promise(resolve => { release = resolve; });
        await page.route(cardUrl, async route => {
            const request = route.request();
            assert.equal(request.method(), 'PUT');
            assert.equal(request.headers()['x-inertia-error-bag'], 'card-fixture');
            const response = structuredClone(initial);
            response.props.errors = errors ? { 'card-fixture': errors } : {};
            if (!errors) response.props.cards[0].values = request.postDataJSON().values;
            await wait;
            await route.fulfill({ headers: { 'X-Inertia': 'true' }, json: response });
        }, { times: 1 });
        try {
            await Promise.all([page.waitForRequest(cardUrl), save.click()]);
            await header.click();
            assert.equal(await header.getAttribute('aria-expanded'), 'false');
        } finally {
            release();
        }
    }

    async function expectError(control, error, message) {
        await header.and(page.locator('[aria-expanded="true"]')).waitFor();
        await error.waitFor({ state: 'visible' });
        assert.equal(await error.innerText(), message);
        assert.equal(await control.getAttribute('aria-invalid'), 'true');
        assert.ok((await control.getAttribute('aria-describedby')).split(' ').includes(await error.getAttribute('id')));
    }

    await primary.fill('First edit');
    await saveWhileCollapsing({ fixture_primary: 'First rejection' });
    await expectError(primary, primaryError, 'First rejection');

    await primary.fill('Corrected first edit');
    await primaryError.waitFor({ state: 'detached' });
    assert.equal(await primary.getAttribute('aria-invalid'), 'false');
    await saveWhileCollapsing({ fixture_primary: 'Second rejection', fixture_secondary: 'Secondary rejection' });
    await expectError(primary, primaryError, 'Second rejection');
    await expectError(secondary, secondaryError, 'Secondary rejection');
    if (screenshots) await page.screenshot({ path: join(screenshots, 'visible-card-errors.png') });
    for (const [control, error] of [[primary, primaryError], [secondary, secondaryError]]) {
        const inputBox = await control.boundingBox();
        const errorBox = await error.boundingBox();
        const gap = Math.round(errorBox.y - inputBox.y - inputBox.height);
        assert.equal(gap, 8, 'An empty warning should not add a second grid gap');
    }

    await primary.fill('Another correction');
    await primaryError.waitFor({ state: 'detached' });
    assert.equal(await secondaryError.innerText(), 'Secondary rejection');
    await saveWhileCollapsing({ fixture_secondary: 'Secondary rejection again' });
    await expectError(secondary, secondaryError, 'Secondary rejection again');
    assert.equal(await primaryError.count(), 0);

    await secondary.fill('Corrected secondary');
    await secondaryError.waitFor({ state: 'detached' });
    await saveWhileCollapsing(null);
    await card.locator('fieldset:not([disabled])').waitFor({ state: 'attached' });
    assert.equal(await header.getAttribute('aria-expanded'), 'false');
    await header.click();
    assert.equal(await secondary.inputValue(), 'Corrected secondary');
    assert.equal(await save.isDisabled(), true);
    assert.equal(await card.locator('[aria-invalid="true"]').count(), 0);
    console.log('CMS editor card reopened on rejection, retained other field errors, and stayed collapsed after success.');
} finally {
    await browser.close();
}
