import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { ComponentType } from 'react';
import { loadCmsModule, render } from './support/render.ts';

async function fieldInput(): Promise<ComponentType<any>> {
    return (await loadCmsModule<{ FieldInput: ComponentType<any> }>('components/FieldInput.tsx')).FieldInput;
}

test('under a text with a limit: one row, its helper text at the left and the counter at the right, both describing the input', async () => {
    const html = render(await fieldInput(), { field: { handle: 'title', label: 'Meta title', type: 'text', instructions: 'Empty: the title.', config: { max: 255 } },
        value: 'Hello', onChange: () => undefined, errors: {}, id: 'seo-title' });

    // The row sits close under the input (-mt-1 in the field's gap-2), the helper text and the counter in it.
    assert.match(html, /<input[^>]*id="seo-title"[^>]*aria-describedby="seo-title-help seo-title-count"[^>]*\/?>(?:<\/div>)?<div class="cms:-mt-1 cms:flex[^"]*"><div class="[^"]*cms:flex-1"><p id="seo-title-help" class="cms:text-\[0\.8125rem\] cms:leading-\[1\.4\][^"]*">Empty: the title\.<\/p><\/div><p id="seo-title-count" class="cms:ml-auto cms:shrink-0[^"]*">5 \/ 255<\/p><\/div>/);
});

test('the error shows in the same row, under the helper text; without helper text the counter sits alone at the right', async () => {
    const FieldInput = await fieldInput();
    const withError = render(FieldInput, { field: { handle: 'title', label: 'Title', type: 'text', instructions: 'Short.', config: { max: 10 } },
        value: '', onChange: () => undefined, errors: { '': 'Required.' }, id: 'f' });
    assert.match(withError, /<p id="f-help"[^>]*>Short\.<\/p><p id="f-error"[^>]*>Required\.<\/p><\/div><p id="f-count"/);
    assert.match(withError, /aria-describedby="f-help f-count f-error"/);

    const counterOnly = render(FieldInput, { field: { handle: 'title', label: 'Title', type: 'text', config: { max: 10 } }, value: '', onChange: () => undefined, errors: {}, id: 'g' });
    assert.match(counterOnly, /<div class="[^"]*cms:flex-1"><\/div><p id="g-count" class="cms:ml-auto/);
});

test('helper text alone: no counter, no empty row', async () => {
    const FieldInput = await fieldInput();
    const help = render(FieldInput, { field: { handle: 'n', label: 'N', type: 'text', instructions: 'Hi.' }, value: '', onChange: () => undefined, errors: {}, id: 'n' });
    assert.doesNotMatch(help, /-count/);
    assert.match(help, />Hi\.<\/p>/);

    const bare = render(FieldInput, { field: { handle: 'b', label: 'B', type: 'text' }, value: '', onChange: () => undefined, errors: {}, id: 'b' });
    assert.doesNotMatch(bare, /cms:-mt-1 cms:flex/);
});
