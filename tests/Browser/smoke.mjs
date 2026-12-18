#!/usr/bin/env node
/*
 * Browser smoke test: visits every admin page of the workbench app in a real
 * Chromium, at desktop and phone sizes, in light and dark mode, and fails on
 * JavaScript errors, console errors, failed requests and pages wider than the
 * screen. Not part of `composer test`; run it by hand after UI work.
 *
 *   composer serve                       # or: vendor/bin/testbench workbench:build && vendor/bin/testbench serve
 *   mkdir -p /tmp/pw && (cd /tmp/pw && npm init -y && npm i playwright-core)
 *   CHROMIUM_PATH=/path/to/chrome PLAYWRIGHT_DIR=/tmp/pw node tests/Browser/smoke.mjs
 *
 * playwright-core is deliberately not a dependency of the repository: install
 * it anywhere and point PLAYWRIGHT_DIR at that folder (or run from it). Any
 * Chromium or Chrome works; `npx playwright install chromium` in that folder
 * downloads one if you have none.
 *
 * Environment:
 *   SUNRICE_URL        the app (default http://127.0.0.1:8000)
 *   CHROMIUM_PATH      the browser executable (default: playwright's own download)
 *   PLAYWRIGHT_DIR     where playwright-core is installed (default: the current directory)
 *   SMOKE_SCREENSHOTS  a folder to save a screenshot of every page in (default: none)
 *   SMOKE_VIEWPORTS    desktop,mobile (default both)
 *   SMOKE_SCHEMES      light,dark (default both)
 *   SMOKE_ONLY         only pages whose name contains this text
 *   SMOKE_EMAIL / SMOKE_PASSWORD   for the sign-in form (default admin@example.com / password)
 *   SMOKE_WORKBENCH_LOGIN         sign in via the local workbench fixture route
 *   SMOKE_ALLOW_HOSTS  extra hosts whose failed requests are ignored, comma separated
 *                      (fonts.bunny.net is always ignored: offline machines can't reach it)
 *
 * The workbench needs its demo content (the workbench seeder adds it) and at
 * least one image in the media library for the media details page.
 */
import { createRequire } from 'node:module';
import { mkdirSync } from 'node:fs';
import { join } from 'node:path';
import { checkMediaPickerSearch } from './media-picker-search.mjs';
import { checkRichTextCaption } from './rich-text-caption.mjs';

const require = createRequire(import.meta.url);
let chromium;
try {
    ({ chromium } = require(require.resolve('playwright-core', { paths: [process.env.PLAYWRIGHT_DIR ?? process.cwd(), process.cwd()] })));
} catch {
    console.error('playwright-core not found. Install it outside the repository and set PLAYWRIGHT_DIR:\n  mkdir -p /tmp/pw && (cd /tmp/pw && npm init -y && npm i playwright-core)\n  PLAYWRIGHT_DIR=/tmp/pw CHROMIUM_PATH=... node tests/Browser/smoke.mjs');
    process.exit(2);
}

const base = (process.env.SUNRICE_URL ?? 'http://127.0.0.1:8000').replace(/\/$/, '');
const shots = process.env.SMOKE_SCREENSHOTS;
const viewports = { desktop: { width: 1440, height: 900 }, mobile: { width: 390, height: 844 } };
const wantedViewports = (process.env.SMOKE_VIEWPORTS ?? 'desktop,mobile').split(',').filter((name) => name in viewports);
const schemes = (process.env.SMOKE_SCHEMES ?? 'light,dark').split(',');
const only = process.env.SMOKE_ONLY;
const ignoredHosts = ['fonts.bunny.net', ...(process.env.SMOKE_ALLOW_HOSTS ?? '').split(',').filter(Boolean)];
if (shots) mkdirSync(shots, { recursive: true });

/** Find the first link on a page that matches, for records whose ids differ between installs. */
const firstLink = (from, pattern) => async (page) => {
    await visit(page, from);
    const hrefs = await page.$$eval('a[href]', (links) => links.map((link) => link.getAttribute('href')));
    const href = hrefs.find((candidate) => candidate && pattern.test(candidate));
    if (!href) throw new Error(`no link matching ${pattern} on ${from}`);

    return href;
};

const clickFirst = (selector) => async (page) => {
    const target = page.locator(selector).first();
    await target.waitFor({ state: 'visible', timeout: 5000 });
    await target.click();
    await page.waitForTimeout(450);
};

async function checkMobileNavigation(page) {
    const trigger = page.locator('[data-sidebar="trigger"]');
    const drawer = page.locator('[data-sidebar="sidebar"][data-mobile="true"]');
    await trigger.press('Enter');
    await drawer.waitFor();
    await page.keyboard.press('Escape');
    await drawer.waitFor({ state: 'detached' });
    await trigger.and(page.locator(':focus')).waitFor({ timeout: 5000 });
    await trigger.press('Enter');
    await drawer.waitFor();
}

async function checkSidebarTouchTarget(page) {
    const trigger = page.locator('[data-sidebar="trigger"]');
    const drawer = page.locator('[data-sidebar="sidebar"][data-mobile="true"]');
    await trigger.waitFor();
    const { x, y, width, height } = await trigger.boundingBox();
    if (width !== 28 || height !== 28) throw new Error('the sidebar trigger no longer has its compact visual size');

    const edge = { x: x - 7, y: y + height / 2 };
    for (const point of [edge, { x: x + width + 7, y: edge.y }, { x: x + width / 2, y: y - 7 }, { x: x + width / 2, y: y + height + 7 }]) {
        const hit = await trigger.evaluate((element, { x, y }) => element.contains(document.elementFromPoint(x, y)), point);
        if (!hit) throw new Error('touch hit area does not cover the sidebar trigger edge');
    }
    await page.touchscreen.tap(edge.x, edge.y);
    await drawer.waitFor();
    await page.keyboard.press('Escape');
    await drawer.waitFor({ state: 'detached' });
    await trigger.and(page.locator(':focus')).waitFor({ timeout: 5000 });
}

async function checkMediaSelection(page) {
    const selection = page.getByRole('checkbox', { name: /^Select / }).first();
    await selection.waitFor();
    const touch = await page.evaluate(() => matchMedia('(pointer: coarse)').matches);
    await selection.scrollIntoViewIfNeeded();
    const initial = await selection.evaluate((element) => ({
        opacity: getComputedStyle(element).opacity,
        width: element.getBoundingClientRect().width,
        height: element.getBoundingClientRect().height,
        faceWidth: getComputedStyle(element, '::before').width,
    }));

    if (touch) {
        if (initial.opacity !== '1' || initial.width !== 44 || initial.height !== 44 || initial.faceWidth !== '20px') {
            throw new Error(`touch selection must have a visible compact face inside a 44px target (${JSON.stringify(initial)})`);
        }
        if (await page.getByText('Drag files onto a folder to move them.').isVisible()) {
            throw new Error('mouse drag hint is visible on touch');
        }
        const { x, y } = await selection.boundingBox();
        const edge = { x: x + 1, y: y + 1 };
        const oppositeEdge = { x: x + initial.width - 1, y: y + initial.height - 1 };
        for (const point of [edge, oppositeEdge]) {
            const hitsSelection = await selection.evaluate((element, { x, y }) => element.contains(document.elementFromPoint(x, y)), point);
            if (!hitsSelection) throw new Error('touch hit area does not cover the 44px target');
        }
        await page.touchscreen.tap(edge.x, edge.y);
        if (await selection.getAttribute('aria-checked') !== 'true') throw new Error('an edge tap did not select exactly once');
        await page.locator('[data-slot="media-tile-trigger"]').first().tap();
        const details = page.locator('[data-slot="sheet-content"]');
        await details.waitFor();
        await details.getByRole('button', { name: 'Close', exact: true }).tap();
        await details.waitFor({ state: 'hidden' });
    } else {
        if (initial.opacity !== '0') throw new Error('idle desktop selection should be hidden');
        await selection.hover();
        if (await selection.evaluate((element) => getComputedStyle(element).opacity) !== '1') {
            throw new Error('hover did not reveal desktop selection');
        }
        await page.mouse.move(0, 0);
        await selection.focus();
        if (await selection.evaluate((element) => getComputedStyle(element).opacity) !== '1') {
            throw new Error('keyboard focus did not reveal desktop selection');
        }
        await selection.press('Space');
    }
    if (await selection.getAttribute('aria-checked') !== 'true') throw new Error('selection did not toggle');
    await page.getByRole('button', { name: 'Move', exact: true }).click();
    await page.getByRole('dialog').getByRole('heading', { name: 'Move to folder' }).waitFor();
}

async function checkMediaDetails(page) {
    const tile = page.locator('[data-slot="media-tile-trigger"]').first();
    await tile.waitFor();
    const visibleText = (await tile.locator('p:visible').allTextContents()).map((text) => text.trim());
    const title = visibleText[0];
    if (!title) throw new Error('the Media tile is missing its visible title');
    const visibleLabel = visibleText.join(' ');
    if (await tile.and(page.getByRole('button', { name: visibleLabel, exact: true })).count() !== 1) {
        throw new Error('the Media tile\'s accessible name differs from its visible text');
    }
    const details = page.getByRole('dialog', { name: title, exact: true });
    for (const [key, closeWith] of [
        ['Enter', () => page.keyboard.press('Escape')],
        ['Space', () => details.getByRole('button', { name: 'Close', exact: true }).click()],
    ]) {
        await tile.press(key);
        await details.waitFor();
        await page.waitForFunction((element) => element.contains(document.activeElement), await details.elementHandle());
        await closeWith();
        await details.waitFor({ state: 'detached' });
        await page.waitForFunction((element) => document.activeElement === element, await tile.elementHandle());
    }
    await tile.press('Enter');
    await details.waitFor();
}

/** Every page, signed in. `path` is fixed or found; `then` opens something on it. */
const pages = [
    { name: 'dashboard', path: '/admin' },
    { name: 'resource-sort-state', path: '/admin/products', then: checkResourceSort },
    { name: 'select-typography', path: firstLink('/admin/products', /\/admin\/products\/[\w-]+\/edit$/), then: checkSelectTypography },
    { name: 'entries-home', path: '/admin/cms/entries' },
    { name: 'entries-list', path: '/admin/cms/collections/blog/entries' },
    { name: 'entry-editor', path: firstLink('/admin/cms/collections/blog/entries', /\/cms\/collections\/[\w-]+\/entries\/\d+\/edit$/) },
    { name: 'entry-editor-secondary', path: async (page) => `${await firstLink('/admin/cms/collections/blog/entries', /\/cms\/collections\/[\w-]+\/entries\/\d+\/edit$/)(page)}?locale=id` },
    { name: 'entry-create', path: '/admin/cms/collections/pages/entries/create' },
    { name: 'rich-text-caption-round-trip', path: '/admin/cms/collections/pages/entries/create', then: checkRichTextCaption },
    { name: 'entry-title-error', path: '/admin/cms/collections/pages/entries/create', then: checkTitleError('title', 'Create draft') },
    { name: 'listing-page', path: '/admin/cms/collections/blog/listing/edit' },
    { name: 'terms-home', path: '/admin/cms/terms' },
    { name: 'terms-list', path: '/admin/cms/taxonomies/topics/terms' },
    { name: 'term-editor', path: firstLink('/admin/cms/taxonomies/topics/terms', /\/cms\/taxonomies\/[\w-]+\/terms\/\d+\/edit(\?|$)/) },
    { name: 'term-title-error', path: '/admin/cms/taxonomies/topics/terms/create', then: checkTitleError('term-title', 'Create term') },
    { name: 'globals-home', path: '/admin/cms/globals' },
    { name: 'globals', path: '/admin/cms/globals/site/values' },
    { name: 'menus-home', path: '/admin/cms/menus' },
    { name: 'menu', path: '/admin/cms/menus/main/links' },
    { name: 'menu-conflict', path: '/admin/cms/menus/main/links', then: checkMenuConflict },
    { name: 'cms-entry-picker', path: '/admin/cms/menus/main/links', then: checkEntryPicker },
    { name: 'comments', path: '/admin/cms/comments' },
    { name: 'submissions-home', path: '/admin/cms/submissions' },
    { name: 'submissions', path: '/admin/cms/forms/contact/submissions' },
    { name: 'blueprints', path: '/admin/cms/blueprints' },
    { name: 'blueprint-builder', path: firstLink('/admin/cms/blueprints', /\/cms\/blueprints\/[\w-]+\/edit$/) },
    { name: 'fieldsets', path: '/admin/cms/fieldsets' },
    { name: 'fieldset-builder', path: firstLink('/admin/cms/fieldsets', /\/cms\/fieldsets\/[\w-]+\/edit$/) },
    { name: 'media', path: '/admin/media' },
    { name: 'media-selection', path: '/admin/media', then: checkMediaSelection },
    { name: 'media-details', path: '/admin/media', then: checkMediaDetails },
    { name: 'media-picker-search-seo', path: '/admin/settings/seo', then: (page) => checkMediaPickerSearch(page, {
        trigger: page.getByRole('button', { name: /^(Choose|Change) Default share image$/ }),
        field: page.locator('#seo-twitter'),
        draft: 'browsercheck',
    }) },
    { name: 'media-picker-search-branding', path: '/admin/settings/branding', then: (page) => checkMediaPickerSearch(page, {
        trigger: page.locator('#field-logo').getByRole('button', { name: /^(Choose|Change)$/ }),
        field: page.locator('#field-tagline'),
        draft: 'Browser search regression',
    }) },
    { name: 'activity', path: '/admin/activity' },
    { name: 'account-password-error', path: '/admin/account', then: checkAccountPasswordError },
    { name: 'ai-access', path: '/admin/ai' },
    { name: 'dialog', path: '/admin/ai', then: clickFirst('button:has-text("New token")') },
    ...['branding', 'security', 'mail', 'site', 'locales', 'code', 'comments'].map((section) => ({ name: `settings-${section}`, path: `/admin/settings/${section}` })),
    { name: 'users', path: '/admin/users' },
    { name: 'user-edit', path: firstLink('/admin/users', /\/users\/\d+\/edit$/) },
    { name: 'roles', path: '/admin/roles' },
    { name: 'role-create', path: '/admin/roles/create' },
    { name: 'collections', path: '/admin/cms/collections' },
    { name: 'collection-edit', path: firstLink('/admin/cms/collections', /\/collections\/[\w-]+\/edit$/) },
    { name: 'forms-resource', path: '/admin/cms/forms' },
    { name: 'redirects', path: '/admin/cms/redirects' },
    { name: 'redirect-create', path: '/admin/cms/redirects/create' },
    { name: 'date-picker', path: '/admin/activity', then: clickFirst('button:has(svg.lucide-calendar)') },
    { name: 'docs', path: '/admin/docs' },
    { name: 'docs-page', path: '/admin/docs/panel/frontend' },
    { name: 'guide', path: '/admin/guide' },
    { name: 'guide-page', path: '/admin/guide/website/entries' },
    { name: 'command-palette', path: '/admin', then: async (page) => { await page.keyboard.press('ControlOrMeta+k'); await page.waitForTimeout(450); } },
    { name: 'mobile-nav', path: '/admin', mobileOnly: true, then: checkMobileNavigation },
    { name: 'sidebar-touch', path: '/admin', mobileOnly: true, then: checkSidebarTouchTarget },
    { name: 'not-found', path: '/admin/this-page-does-not-exist', status: 404 },
];

/** Signed out. */
const guestPages = [
    { name: 'login', path: '/admin/login' },
    { name: 'forgot-password', path: '/admin/forgot-password' },
];

let current = { expected: new Set() };

// Simulate consecutive Inertia redirects without writing to the workbench menu.
async function checkMenuConflict(page) {
    const initial = JSON.parse(await page.locator('script[data-page="app"]').textContent());
    const opened = initial.props.version;
    const label = page.locator('input[aria-label^="Label"]').first();
    const save = page.getByRole('button', { name: 'Save', exact: true });
    const replace = page.getByRole('button', { name: 'Save mine anyway', exact: true });
    const versions = [];
    const url = page.url();
    const intercept = async route => {
        if (route.request().method() !== 'PUT') return route.continue();
        versions.push(route.request().postDataJSON().version);
        const response = structuredClone(initial);
        response.props.version = opened + versions.length;
        response.props.errors = { version: 'Conflict ' + versions.length };
        await route.fulfill({ headers: { 'X-Inertia': 'true' }, json: response });
    };
    await page.route(url, intercept);
    try {
        await label.fill('Unsaved menu label');
        for (const [index, expected] of [opened, opened, opened + 2].entries()) {
            if (index === 2) {
                await replace.click();
                await page.getByRole('dialog').getByRole('button', { name: 'Save mine anyway' }).click();
            } else {
                await save.click();
            }
            await page.locator('form [role=alert]').getByText('Conflict ' + (index + 1), { exact: true }).waitFor();
            if (versions[index] !== expected) throw new Error('wrong menu version on save ' + (index + 1));
            if (await label.inputValue() !== 'Unsaved menu label') throw new Error('lost edits on menu conflict');
        }
    } finally {
        await page.unroute(url, intercept);
    }
}

async function checkEntryPicker(page) {
    const dialog = page.getByRole('dialog');
    const input = dialog.getByRole('combobox');
    const list = dialog.getByRole('listbox');
    await page.route('**/cms/entries/picker?*', async (route) => {
        await dialog.getByRole('status').filter({ hasText: 'Loading entries…' }).waitFor();
        await route.abort('aborted');
    }, { times: 1 });
    await page.getByRole('button', { name: 'Entry', exact: true }).first().press('Enter');
    await dialog.getByRole('alert').filter({ hasText: 'Entries could not be loaded.' }).waitFor();
    await input.press('Tab');
    const retry = dialog.getByRole('button', { name: 'Try again', exact: true });
    if (!(await retry.evaluate((element) => document.activeElement === element))) throw new Error('entry retry is outside the tab order');
    await page.keyboard.press('Enter');
    await list.getByRole('option').first().waitFor();
    if (!(await input.evaluate((element) => document.activeElement === element))) throw new Error('entry retry did not restore focus to the search');
    const listBox = await list.boundingBox();
    const cancel = dialog.getByRole('button', { name: 'Cancel', exact: true });
    const cancelBox = await cancel.boundingBox();
    if (listBox.y + listBox.height > cancelBox.y) throw new Error('entry results cover the dialog footer');

    await input.press('Escape');
    await list.waitFor({ state: 'hidden' });
    if (!await dialog.isVisible()) throw new Error('Escape also closed the entry dialog');
    await input.press('ArrowDown');
    const first = list.getByRole('option').first();
    await first.waitFor();
    await input.press('ArrowDown');
    if (await input.getAttribute('aria-activedescendant') !== await first.getAttribute('id')) {
        throw new Error('Arrow Down did not activate the first entry');
    }
    await input.press('Enter');
    if (!await dialog.getByRole('button', { name: 'Add', exact: true }).isEnabled()) {
        throw new Error('Enter did not choose the active entry');
    }
    await cancel.click();
}

async function checkResourceSort(page) {
    const sorted = page.locator('th[aria-sort]');
    const name = page.getByRole('button', { name: 'Name', exact: true });
    const price = page.getByRole('button', { name: 'Price', exact: true });
    await sorted.and(page.locator('th[aria-sort="ascending"]')).filter({ has: name }).waitFor();
    await price.click();
    await sorted.and(page.locator('th[aria-sort="ascending"]')).filter({ has: price }).waitFor();
    if (await sorted.count() !== 1) throw new Error('multiple columns announce the active sort');
    await price.click();
    await sorted.and(page.locator('th[aria-sort="descending"]')).filter({ has: price }).waitFor();
    if (await sorted.count() !== 1) throw new Error('multiple columns announce the active sort');
}

async function checkSelectTypography(page) {
    const input = page.locator('#field-name');
    const select = page.locator('#field-status');
    const fontSize = await page.evaluate(() => matchMedia('(min-width: 48rem)').matches ? '14px' : '16px');
    for (const control of [input, select]) {
        const dimensions = await control.evaluate(element => ({
            height: element.getBoundingClientRect().height,
            font: getComputedStyle(element).fontSize,
        }));
        if (dimensions.height !== 40 || dimensions.font !== fontSize) {
            throw new Error(`standard form control must be 40px high with ${fontSize} text (${JSON.stringify(dimensions)})`);
        }
    }
    await page.locator('#field-price').focus();
    await page.keyboard.press('Tab');
    await select.and(page.locator(':focus-visible')).waitFor();
    await select.press('Enter');
    await page.getByRole('option', { name: 'Draft', exact: true }).waitFor();
    await page.keyboard.press('Escape');
    await page.getByRole('listbox').waitFor({ state: 'detached' });
    await select.and(page.locator(':focus')).waitFor();
}

function checkTitleError(id, submit) {
    return async (page) => {
        const input = page.locator(`#${id}`);
        await page.getByRole('button', { name: submit, exact: true }).press('Enter');
        await input.and(page.locator('[aria-invalid="true"]')).waitFor();
        const errorId = await input.getAttribute('aria-describedby');
        if (!errorId) throw new Error('the invalid title does not reference its error');
        const error = page.locator(`#${errorId}`);
        await error.waitFor();
        if (await error.count() !== 1 || !(await error.innerText()).trim()) {
            throw new Error('the title must reference one error with text');
        }
        await input.fill('Example title');
        await error.waitFor({ state: 'detached' });
        if (await input.getAttribute('aria-describedby')) throw new Error('the title still references the cleared error');
        await input.fill('');
    };
}

async function visit(page, path) {
    const response = await page.goto(base + path, { waitUntil: 'networkidle' });
    await page.waitForTimeout(600); // entrance animations

    return response;
}

async function checkAccountPasswordError(page) {
    const name = page.locator('#field-name');
    const email = page.locator('#field-email');
    const newPassword = page.locator('#field-password');
    const currentPassword = page.locator('#field-current_password');
    const save = page.getByRole('button', { name: 'Save', exact: true });
    const savedName = await name.inputValue();
    const savedEmail = await email.inputValue();
    const fields = [
        [name, [], 'field-name-error'],
        [newPassword, ['field-password-rules'], 'field-password-error'],
        [currentPassword, ['field-current_password-help'], 'field-current_password-error'],
    ];

    async function checkDescriptions(invalid) {
        for (const [field, guidanceIds, errorId] of fields) {
            await field.and(page.locator(`[aria-invalid="${invalid}"]`)).waitFor();
            const expected = invalid ? [...guidanceIds, errorId] : guidanceIds;
            const ids = (await field.getAttribute('aria-describedby') ?? '').split(/\s+/).filter(Boolean);
            if (ids.join(' ') !== expected.join(' ')) throw new Error(`unexpected descriptions for ${errorId}: ${ids.join(' ')}`);
            for (const id of expected) {
                const description = page.locator(`#${id}`);
                if (await description.count() !== 1 || !(await description.innerText()).trim()) {
                    throw new Error(`the field must reference a single, non-empty ${id}`);
                }
            }
            if (!invalid && await page.locator(`#${errorId}`).count() !== 0) throw new Error(`the cleared error ${errorId} is still rendered`);
        }
    }

    await checkDescriptions(false);
    await name.fill('x'.repeat(256));
    await email.fill('validation-fixture@example.com');
    await newPassword.fill('short');
    await save.press('Enter');
    await checkDescriptions(true);

    await name.fill(savedName);
    await email.fill(savedEmail);
    await newPassword.fill('');
    await save.press('Enter');
    await checkDescriptions(false);
    await page.reload();
    if (await name.inputValue() !== savedName || await email.inputValue() !== savedEmail) {
        throw new Error('the failed save changed the account details');
    }
}

const problems = [];

function watch(page) {
    const report = (kind, detail) => problems.push(`[${current.label}] ${kind}: ${detail}`);
    const ignored = (url) => ignoredHosts.some((host) => url.includes(`//${host}`));
    page.on('pageerror', (error) => report('page error', error.message));
    page.on('console', (message) => {
        if (message.type() !== 'error') return;
        const location = message.location()?.url ?? '';
        if (ignored(location) || (/Failed to load resource/.test(message.text()) && (current.expected.has(location) || /net::ERR_/.test(message.text())))) return;
        report('console error', message.text());
    });
    page.on('requestfailed', (request) => {
        const error = request.failure()?.errorText ?? '';
        if (ignored(request.url()) || error === 'net::ERR_ABORTED') return; // aborted: Inertia cancelled a visit
        report('request failed', `${request.url()} ${error}`);
    });
    page.on('response', (response) => {
        if (response.status() < 400 || current.expected.has(response.url()) || ignored(response.url())) return;
        report(`HTTP ${response.status()}`, response.url());
    });
}

async function checkPage(page, entry, label) {
    current = { label, expected: new Set() };
    try {
        const path = typeof entry.path === 'function' ? await entry.path(page) : entry.path;
        current.expected = new Set(entry.status ? [base + path] : []);
        const response = await visit(page, path);
        if (entry.status && response?.status() !== entry.status) problems.push(`[${label}] expected HTTP ${entry.status}, got ${response?.status()}`);
        if (entry.then) await entry.then(page);
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
        if (overflow > 1) problems.push(`[${label}] the page is ${overflow}px wider than the screen`);
        if (shots) await page.screenshot({ path: join(shots, `${label}.png`), fullPage: !entry.then });
    } catch (error) {
        problems.push(`[${label}] ${error.message.split('\n')[0]}`);
    }
}

const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
let count = 0;
for (const viewportName of wantedViewports) {
    for (const scheme of schemes) {
        const context = await browser.newContext({ viewport: viewports[viewportName], hasTouch: viewportName === 'mobile', isMobile: viewportName === 'mobile', colorScheme: scheme, reducedMotion: 'no-preference' });
        // The panel follows the system theme unless a choice is stored (hooks/use-appearance.ts).
        await context.addInitScript(() => { try { localStorage.removeItem('sunrice-appearance'); } catch { /* none */ } });
        const page = await context.newPage();
        watch(page);
        const suffix = `${viewportName}-${scheme}`;

        for (const entry of guestPages) {
            if (only && !entry.name.includes(only)) continue;
            await checkPage(page, entry, `${entry.name}-${suffix}`);
            count++;
        }

        current = { label: `sign-in-${suffix}`, expected: new Set() };
        const workbenchLogin = '/_workbench/login/' + encodeURIComponent(process.env.SMOKE_EMAIL ?? 'admin@example.com');
        if (process.env.SMOKE_WORKBENCH_LOGIN === '1') {
            const response = await context.request.get(base + workbenchLogin, { maxRedirects: 0 });
            if (response.status() !== 302) throw new Error(`Workbench sign-in returned HTTP ${response.status()}`);
        } else {
            // Sign in through the form; with two-factor on, the code page is checked too.
            await visit(page, '/admin/login');
            await page.fill('input[type="email"], input[name="email"]', process.env.SMOKE_EMAIL ?? 'admin@example.com');
            await page.fill('input[type="password"]', process.env.SMOKE_PASSWORD ?? 'password');
            await Promise.all([page.waitForURL((url) => !url.pathname.endsWith('/admin/login'), { timeout: 10000 }).catch(() => {}), page.locator('button[type="submit"]').first().click()]);
            await page.waitForLoadState('networkidle');
            if (page.url().includes('/login/code')) {
                await page.waitForTimeout(600);
                if (shots) await page.screenshot({ path: join(shots, `two-factor-${suffix}.png`) });
                await visit(page, workbenchLogin);
            } else if (page.url().endsWith('/admin/login')) {
                await visit(page, workbenchLogin);
            }
        }

        for (const entry of pages) {
            if (only && !entry.name.includes(only)) continue;
            if (entry.mobileOnly && viewportName !== 'mobile') continue;
            await checkPage(page, entry, `${entry.name}-${suffix}`);
            count++;
        }
        await context.close();
    }
}
await browser.close();

if (problems.length > 0) {
    console.error(`${problems.length} problem(s) on ${count} page views:\n  ${problems.join('\n  ')}`);
    process.exit(1);
}
console.log(`OK: ${count} page views, no errors${shots ? `; screenshots in ${shots}` : ''}.`);
