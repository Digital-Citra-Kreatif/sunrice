import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';

const read = (path: string) => readFile(new URL(`../../packages/admin/${path}`, import.meta.url), 'utf8');

test('a resource index row is tagged for the compact layout without a second copy of its controls', async () => {
    const page = await read('resources/js/pages/Resources/Index.tsx');

    assert.match(page, /className="sunrice-resource-table" role="table"/);
    // One checkbox and one row menu per record: the compact layout restyles the same cells.
    assert.equal((page.match(/aria-label=\{t\('Select :title'/g) ?? []).length, 1);
    assert.equal((page.match(/aria-label=\{t\('Actions for :title'/g) ?? []).length, 1);
    // The first column is the linked title, the others carry their column label for the "label  value" lines.
    assert.match(page, /data-col=\{index === 0 \? 'title' : 'field'\} data-label=\{index === 0 \? undefined : column\.label\}/);
    assert.match(page, /data-col=\{trashed \? 'trash-actions' : 'actions'\}/);
    // Sorting stays a real button with aria-sort on its header.
    assert.match(page, /aria-sort=\{direction\} role="columnheader" data-col=\{column\.sortable \? 'sort' : 'plain'\}/);
    // Long values wrap instead of truncating on narrow screens.
    assert.match(page, /max-lg:whitespace-normal max-lg:\[overflow-wrap:anywhere\]/);
});

test('the compact resource layout applies below the lg breakpoint only and never scrolls sideways', async () => {
    const css = await read('resources/css/admin.css');
    const start = css.indexOf('@media (max-width: 1023.98px) {\n    .sunrice-resource-table');
    assert.ok(start > -1, 'compact layout media query is present');
    const block = css.slice(start, css.indexOf('/* A scrolling list fades', start));

    assert.match(block, /tbody tr \{\s*display: grid;/);
    assert.match(block, /td\[data-col="field"\]::before \{\s*content: attr\(data-label\);/);
    assert.match(block, /th \{\s*display: none;/);
    // Nothing outside the media query touches the table, so desktop is unchanged.
    assert.doesNotMatch(css.replace(block, ''), /\.sunrice-resource-table/);
});
