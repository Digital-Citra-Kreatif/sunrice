import assert from 'node:assert/strict';

/** Check the real picker and settings requests in the workbench. */
export async function checkMediaPickerSearch(page, { trigger, field, draft }) {
    const settingsPath = new URL(page.url()).pathname;
    const original = await field.inputValue();
    const value = original === draft ? 'browsercheck2' : draft;
    const writes = [];
    const searches = [];
    const watch = (request) => {
        const url = new URL(request.url());
        if (url.pathname === settingsPath && ['POST', 'PUT', 'PATCH', 'DELETE'].includes(request.method())) writes.push(request);
        const query = url.searchParams.get('search');
        if (url.pathname === '/admin/media/picker' && request.method() === 'GET' && query) searches.push(query);
    };
    page.on('request', watch);

    const searchFor = async (query, submit) => {
        const [response] = await Promise.all([
            page.waitForResponse((result) => {
                const url = new URL(result.url());
                return url.pathname === '/admin/media/picker' && url.searchParams.get('search') === query && result.request().method() === 'GET';
            }),
            submit(),
        ]);
        assert.equal(response.status(), 200);
        await response.finished();
        assert.equal(writes.length, 0, 'Media search submitted the settings form');
        assert.equal(await field.inputValue(), value, 'Media search changed the unsaved field');
    };

    const save = async () => {
        const [response, redirected] = await Promise.all([
            page.waitForResponse((result) => new URL(result.url()).pathname === settingsPath && result.request().method() === 'PUT'),
            page.waitForResponse((result) => new URL(result.url()).pathname === settingsPath && result.request().redirectedFrom()?.method() === 'PUT'),
            page.getByRole('button', { name: 'Save', exact: true }).first().click(),
        ]);
        assert.equal(response.status(), 303);
        assert.equal(redirected.status(), 200);
        await redirected.finished();
        await page.reload({ waitUntil: 'networkidle' });
    };

    try {
        await field.fill(value);
        await trigger.click();
        const dialog = page.getByRole('dialog', { name: 'Choose a file' });
        const search = dialog.getByRole('searchbox', { name: 'Search media' });
        await search.fill('keyboard-search');
        await searchFor('keyboard-search', () => search.press('Enter'));
        await search.fill('pointer-search');
        await searchFor('pointer-search', () => dialog.getByRole('button', { name: 'Search', exact: true }).click());

        await search.selectText();
        await search.evaluate((input) => {
            input.addEventListener('keydown', (event) => {
                if (event.key === 'Enter') input.dataset.composingEnter = String(event.isComposing);
            });
        });
        const cdp = await page.context().newCDPSession(page);
        try {
            await cdp.send('Input.imeSetComposition', { text: '仮', selectionStart: 1, selectionEnd: 1 });
            await search.press('Enter');
            assert.equal(await search.getAttribute('data-composing-enter'), 'true', 'Chromium did not send Enter during composition');
            await cdp.send('Input.insertText', { text: '資料' });
        } finally {
            await cdp.detach();
        }
        assert.equal(await search.inputValue(), '資料');
        await searchFor('資料', () => search.press('Enter'));
        assert.deepEqual(searches, ['keyboard-search', 'pointer-search', '資料'], 'Enter submitted the intermediate IME text');

        await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
        await dialog.waitFor({ state: 'hidden' });
        assert.equal(await field.inputValue(), value);
        await save();
        assert.equal(writes.length, 1, 'The settings form must submit exactly once on Save');
        assert.equal(await field.inputValue(), value, 'The deliberate save did not persist the edits');
    } finally {
        page.off('request', watch);
        if (writes.length > 0) {
            await page.reload({ waitUntil: 'networkidle' });
            if (await field.inputValue() !== original) {
                await field.fill(original);
                await save();
                assert.equal(await field.inputValue(), original);
            }
        }
    }
}
