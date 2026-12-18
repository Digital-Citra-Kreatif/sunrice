import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';

/** Paste and edit a caption in a disposable workbench draft. */
export async function checkRichTextCaption(page) {
    const title = `Caption smoke ${randomUUID()}`;
    const imageRoute = '**/storage/sunrice-caption-smoke.svg';
    const imageHandler = route => route.fulfill({
        contentType: 'image/svg+xml',
        body: '<svg xmlns="http://www.w3.org/2000/svg" width="160" height="80"><rect width="160" height="80" fill="#507ca6"/></svg>',
    });
    const editor = page.locator('#data-body[contenteditable="true"]');
    const image = editor.locator('img');
    const caption = editor.locator('figcaption');
    const menu = page.getByRole('toolbar', { name: 'Image options' });
    const captionInput = menu.getByRole('textbox', { name: 'Caption' });
    let editUrl;

    const assertImported = async () => {
        await caption.waitFor({ state: 'attached' });
        assert.equal(await caption.locator('em, strong, a').count(), 3, 'The imported caption lost its inline marks or link');
        assert.equal(await caption.locator('em').textContent(), 'Jane');
        assert.equal(await caption.locator('strong').textContent(), 'Sam');
        assert.equal(await caption.locator('a').textContent(), 'source');
        assert.equal(await caption.locator('a').getAttribute('href'), '/caption-source');
    };
    const saveAndReload = async () => {
        const updated = page.waitForResponse(response => response.request().redirectedFrom()?.method() === 'PUT'
            && response.url().split('?')[0] === editUrl.split('?')[0]);
        await page.getByRole('button', { name: 'Save draft', exact: true }).click();
        const { props } = await (await updated).json();
        assert.deepEqual(props.errors, {});
        await page.reload();
        await editor.waitFor();
    };

    await page.route(imageRoute, imageHandler);
    try {
        await page.locator('#title').fill(title);
        await editor.focus();
        await editor.evaluate(element => {
            const clipboard = new DataTransfer();
            clipboard.setData('text/html', '<p>Near the photo</p><figure class="sunrice-img sunrice-img-w-50">'
                + '<img src="/storage/sunrice-caption-smoke.svg" alt="Original illustration">'
                + '<figcaption>Photo by <em>Jane</em> and <strong>Sam</strong> (<a href="/caption-source">source</a>)</figcaption></figure>');
            element.dispatchEvent(new ClipboardEvent('paste', { clipboardData: clipboard, bubbles: true, cancelable: true }));
        });
        await assertImported();
        await Promise.all([
            page.waitForURL(/\/entries\/\d+\/edit(?:\?|$)/),
            page.getByRole('button', { name: 'Create draft', exact: true }).click(),
        ]);
        editUrl = page.url();
        await editor.waitFor();
        await assertImported();

        await image.click();
        await captionInput.focus();
        assert.equal(await captionInput.inputValue(), 'Photo by Jane and Sam (source)');
        await captionInput.blur();
        await assertImported();

        await editor.getByText('Near the photo', { exact: true }).click();
        await page.keyboard.press('End');
        await page.keyboard.insertText(' with an unrelated edit');
        await image.click();
        await menu.getByRole('button', { name: 'Width 75%', exact: true }).click();
        await menu.getByRole('textbox', { name: 'Alt text' }).fill('Updated illustration');
        await assertImported();
        await saveAndReload();
        await assertImported();
        assert.match(await editor.innerText(), /unrelated edit/);
        assert.match(await editor.locator('figure').getAttribute('class'), /sunrice-img-w-75/);
        assert.equal(await image.getAttribute('alt'), 'Updated illustration');

        await image.click();
        await captionInput.fill('A deliberately plain caption');
        assert.equal(await caption.textContent(), 'A deliberately plain caption');
        assert.equal(await caption.locator('em, strong, a').count(), 0);
        await saveAndReload();
        assert.equal(await caption.textContent(), 'A deliberately plain caption');
        assert.equal(await caption.locator('em, strong, a').count(), 0);

        await image.click();
        await captionInput.fill('');
        await editor.locator('figure').waitFor({ state: 'detached' });
        await saveAndReload();
        assert.equal(await editor.locator('figure, figcaption').count(), 0);
        assert.equal(await image.count(), 1);
        assert.equal(await image.getAttribute('alt'), 'Updated illustration');
    } finally {
        try {
            if (editUrl) {
                const discardFixtureEdits = dialog => dialog.accept();
                page.once('dialog', discardFixtureEdits);
                try {
                    await page.goto(editUrl);
                } finally {
                    page.off('dialog', discardFixtureEdits);
                }
                assert.equal(await page.locator('#title').inputValue(), title);
                await page.getByRole('button', { name: 'More actions', exact: true }).click();
                await page.getByRole('menuitem', { name: 'Move to trash', exact: true }).click();
                await Promise.all([
                    page.waitForURL(url => url.pathname.endsWith('/collections/pages/entries')),
                    page.getByRole('dialog').getByRole('button', { name: 'Move to trash', exact: true }).click(),
                ]);
            }
        } finally {
            await page.unroute(imageRoute, imageHandler);
        }
    }
}
