import assert from 'node:assert/strict';
import { globSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import { App } from '@inertiajs/react';
import { createElement } from 'react';
import { loadAdminModule, render } from './support/render.ts';

const root = fileURLToPath(new URL('../../packages/', import.meta.url));
const { ListFooter, NothingMatches } = await loadAdminModule<any>('components/app/list-parts.tsx');

const html = (component: any, props: object): string => {
    const Page = () => createElement(component, props);

    return render(App as any, { initialPage: { component: 'Page', props: {}, url: '/', version: null }, initialComponent: Page, resolveComponent: () => Page });
};
const footer = (props: object) => html(ListFooter, { from: 1, to: 25, total: 60, page: 1, pages: 3, prevUrl: null, nextUrl: '/list?page=2', ...props });

test('a list\'s foot says which rows are shown, with a link only where there is a page', () => {
    const first = footer({});
    assert.match(first, /1–25 of 60/);
    assert.match(first, /Page 1 of 3/);
    assert.match(first, /<button[^>]*(disabled=""[^>]*aria-label="Previous page"|aria-label="Previous page"[^>]*disabled="")/);
    assert.match(first, /<a[^>]*href="\/list\?page=2"/);
    assert.match(first, /<a[^>]*aria-label="Next page"/);
});

test('one page has no page buttons, and an empty list says so in its own words', () => {
    const one = footer({ to: 4, total: 4, pages: 1, nextUrl: null });
    assert.match(one, /1–4 of 4/);
    assert.doesNotMatch(one, /Next page|Page 1 of/);

    const none = { from: null, to: null, total: 0, pages: 1, nextUrl: null };
    assert.match(footer(none), /No rows/);
    assert.match(footer({ ...none, empty: 'No entries' }), /No entries/);
});

test('a page emptied by deleting its last row keeps the way back', () => {
    const emptied = footer({ from: null, to: null, total: 25, page: 2, pages: 1, prevUrl: '/list?page=1', nextUrl: null });
    assert.match(emptied, /<a[^>]*href="\/list\?page=1"/);
    assert.match(emptied, /No rows/);
    assert.match(readFileSync(root + 'cms/resources/js/pages/Comments/Index.tsx', 'utf8'), /comments\.prev_page_url && <Button/);
});

test('the page size shows only where a list can be longer than its smallest one', () => {
    const perPage = { value: 25, options: [25, 50], onChange: () => {} };
    assert.match(footer({ perPage }), /aria-label="Rows per page"/);
    assert.doesNotMatch(footer({ perPage, to: 25, total: 25, pages: 1, nextUrl: null }), /Rows per page/);
    assert.doesNotMatch(footer({}), /Rows per page/);
});

test('a search without a result offers a way out', () => {
    assert.match(html(NothingMatches, { onClear: () => {} }), /Nothing matches\..*<button[^>]*type="button".*Clear filters/s);
});

test('every list of the panel and the CMS becomes stacked rows on a phone, each value with its label', () => {
    const lists = ['admin/resources/js/pages/Activity/Index.tsx', 'admin/resources/js/pages/Ai/Index.tsx', 'cms/resources/js/pages/Entries/Index.tsx',
        'cms/resources/js/pages/Submissions/Index.tsx', 'cms/resources/js/components/StructureList.tsx'];
    for (const file of lists) {
        const code = readFileSync(root + file, 'utf8');
        assert.match(code, /<Table className="sunrice-resource-table" role="table">/, file);
        assert.match(code, /data-col="?\{?.*title/, file);
        for (const cell of code.match(/<TableCell[^]*?(?<!=)>/g) ?? []) {
            assert.match(cell, /role="cell"/, `${file}: ${cell}`);
            assert.match(cell, /data-col=/, `${file}: ${cell}`);
            if (cell.includes('data-col="field"')) assert.match(cell, /data-label=/, `${file}: ${cell}`);
        }
        for (const part of code.match(/<Table(Head|Row|Body|Header)\b[^]*?(?<!=)>/g) ?? []) assert.match(part, /role="/, `${file}: ${part}`);
    }
});

test('the CMS\'s class prefix comes first, or the class does nothing', () => {
    for (const file of globSync('cms/resources/js/**/*.{ts,tsx}', { cwd: root })) {
        assert.doesNotMatch(readFileSync(root + file, 'utf8'), /[a-z\]]:cms:/, file);
    }
});
