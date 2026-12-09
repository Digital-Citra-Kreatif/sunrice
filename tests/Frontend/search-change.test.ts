import assert from 'node:assert/strict';
import { test } from 'node:test';
import { SEARCH_DEBOUNCE_MS, searchChange } from '../../packages/admin/resources/js/lib/search-change.ts';

test('emptying a searched list\'s box (×, Esc, deleting the text) reloads at once', () => {
    assert.equal(searchChange('', 'sofa'), 'now');
    assert.equal(searchChange('   ', 'sofa'), 'now');
});

test('typing searches after a pause, and nothing runs when the list already shows that search', () => {
    assert.equal(searchChange('sof', null), 'later');
    assert.equal(searchChange('sofa', 'sofa'), 'none');
    assert.equal(searchChange(' sofa ', 'sofa'), 'none');
    assert.equal(searchChange('', ''), 'none');
    assert.equal(searchChange('', undefined), 'none');
    assert.equal(SEARCH_DEBOUNCE_MS, 400);
});
