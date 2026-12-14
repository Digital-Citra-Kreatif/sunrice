import assert from 'node:assert/strict';
import { test } from 'node:test';
import { filterParam, filterSummary, parseFilterParam, sameValues, toggleFilterValue } from '../../packages/admin/resources/js/lib/filter-values.ts';
import { queryParams } from '../../packages/admin/resources/js/lib/query-params.ts';
import { loadAdminModule, render } from './support/render.ts';

const sources = [{ value: 'admin', label: 'Admin' }, { value: 'ai', label: 'AI agent' }, { value: 'system', label: 'System' }];

test('writes several values comma-separated, readable, and as a list when one has a comma', () => {
    assert.equal(filterParam([]), undefined);
    assert.equal(filterParam(['ai']), 'ai');
    assert.equal(filterParam(['ai', 'admin']), 'ai,admin');
    assert.deepEqual(filterParam(['a,b', 'c']), ['a,b', 'c']);
});

test('reads the old single values, comma-separated ones and lists', () => {
    assert.deepEqual(parseFilterParam('ai'), ['ai']);
    assert.deepEqual(parseFilterParam('ai, admin,,ai'), ['ai', 'admin']);
    assert.deepEqual(parseFilterParam(['ai', 'system']), ['ai', 'system']);
    assert.deepEqual(parseFilterParam(undefined), []);
    assert.deepEqual(parseFilterParam(''), []);
});

test('ticks and unticks in the options\' order', () => {
    assert.deepEqual(toggleFilterValue([], 'system', sources), ['system']);
    assert.deepEqual(toggleFilterValue(['system'], 'admin', sources), ['admin', 'system']);
    assert.deepEqual(toggleFilterValue(['admin', 'system'], 'admin', sources), ['system']);
    assert.ok(sameValues(['ai', 'admin'], ['admin', 'ai']));
    assert.ok(!sameValues(['ai'], ['admin', 'ai']));
});

test('says the chosen option, or how many', () => {
    assert.deepEqual(filterSummary([], sources), { text: null, count: 0 });
    assert.deepEqual(filterSummary(['ai'], sources), { text: 'AI agent', count: 1 });
    assert.deepEqual(filterSummary(['ai', 'admin'], sources), { text: null, count: 2 });
});

test('puts lists in the query string comma-separated, and leaves empty ones out', () => {
    assert.deepEqual(queryParams({ source: ['ai', 'admin'], type: [], action: ['deleted'], search: '' }), { source: 'ai,admin', action: 'deleted' });
});

test('the filter button names the filter and what is chosen', async () => {
    const { MultiSelectFilter } = await loadAdminModule<{ MultiSelectFilter: Parameters<typeof render>[0] }>('components/app/multi-select-filter.tsx');
    const none = render(MultiSelectFilter, { label: 'Source', options: sources, value: [], onChange: () => undefined });
    assert.match(none, /data-slot="multi-select-filter"/);
    assert.match(none, /aria-label="Source"/);
    assert.doesNotMatch(none, /data-active/);

    const one = render(MultiSelectFilter, { label: 'Source', options: sources, value: ['ai'], onChange: () => undefined });
    assert.match(one, /AI agent/);
    assert.match(one, /data-active=""/);

    const two = render(MultiSelectFilter, { label: 'Source', options: sources, value: ['ai', 'admin'], onChange: () => undefined, className: 'w-44' });
    assert.match(two, /aria-label="Source: 2 chosen"/);
    assert.match(two, /w-44/);
});
