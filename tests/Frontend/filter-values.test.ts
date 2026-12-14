import assert from 'node:assert/strict';
import { test } from 'node:test';
import { filterParam, filterSelection, filterSummary, parseFilterParam, sameValues, toggleAllFilterValues, toggleFilterValue } from '../../packages/admin/resources/js/lib/filter-values.ts';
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

test('select all says all, some or none of the options are ticked, and how many', () => {
    assert.deepEqual(filterSelection([], sources), { state: false, count: 0, total: 3 });
    assert.deepEqual(filterSelection(['ai'], sources), { state: 'indeterminate', count: 1, total: 3 });
    assert.deepEqual(filterSelection(['system', 'admin', 'ai'], sources), { state: true, count: 3, total: 3 });
    // A value no option has is not counted.
    assert.deepEqual(filterSelection(['gone'], sources), { state: false, count: 0, total: 3 });
    assert.deepEqual(filterSelection([], []), { state: false, count: 0, total: 0 });
});

test('select all ticks every option, in order, and unticks them all when all are', () => {
    assert.deepEqual(toggleAllFilterValues([], sources, sources), ['admin', 'ai', 'system']);
    assert.deepEqual(toggleAllFilterValues(['system'], sources, sources), ['admin', 'ai', 'system']);
    assert.deepEqual(toggleAllFilterValues(['admin', 'ai', 'system'], sources, sources), []);
});

test('select all on the options shown keeps the ticked ones that are hidden', () => {
    const shown = sources.filter((option) => option.label.includes('A'));
    assert.deepEqual(toggleAllFilterValues(['system'], shown, sources), ['admin', 'ai', 'system']);
    assert.deepEqual(toggleAllFilterValues(['admin', 'ai', 'system'], shown, sources), ['system']);
    assert.deepEqual(filterSelection(['admin', 'ai'], shown).state, true);
});

test('a checkbox with some chosen is mixed, and shows a dash', async () => {
    const { Checkbox } = await loadAdminModule<{ Checkbox: Parameters<typeof render>[0] }>('components/ui/checkbox.tsx');
    const mixed = render(Checkbox, { checked: 'indeterminate', 'aria-label': 'Select all' });
    assert.match(mixed, /aria-checked="mixed"/);
    assert.match(mixed, /data-state="indeterminate"/);
    assert.match(mixed, /lucide-minus/);
    assert.match(render(Checkbox, { checked: true }), /aria-checked="true"/);
    assert.match(render(Checkbox, { checked: false }), /aria-checked="false"/);
});
