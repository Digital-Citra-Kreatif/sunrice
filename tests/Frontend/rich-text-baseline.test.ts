import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import { richTextBaseline } from '../../packages/admin/resources/js/lib/rich-text-baseline.ts';

const saved = '<p>Solid teak.</p><ul><li><p>Seat height 46 cm</p></li></ul>';
// What TipTap makes of it: an empty paragraph after the closing list (the trailing node).
const normalised = `${saved}<p></p>`;

test('the editor\'s own clean-up of the saved HTML is not an edit', () => {
    const baseline = richTextBaseline(saved);
    assert.equal(baseline.normalised(saved), undefined, 'created: nothing reported');
    assert.equal(baseline.normalised(normalised), undefined, 'trailing paragraph appended: nothing reported');
});

test('a real edit is reported, and undoing it gives the saved value back', () => {
    const baseline = richTextBaseline(saved);
    baseline.normalised(saved);
    baseline.normalised(normalised);

    assert.equal(baseline.edit(`${saved}<p>a</p>`), `${saved}<p>a</p>`, 'typing marks the form dirty');
    assert.equal(baseline.edit(normalised), saved, 'back to what was saved: the saved value, so the form is clean');
    assert.equal(baseline.edit(saved), saved);
    assert.equal(baseline.edit(null), null, 'emptied');
});

test('a clean-up after a real edit leaves the edit as it is', () => {
    const baseline = richTextBaseline(saved);
    baseline.normalised(saved);
    baseline.edit('<ul><li><p>New</p></li></ul>');
    baseline.normalised('<ul><li><p>New</p></li></ul><p></p>');

    assert.equal(baseline.edit(saved), saved, 'the saved value as the editor first wrote it still counts as clean');
    assert.equal(baseline.edit('<ul><li><p>New</p></li></ul><p></p>'), '<ul><li><p>New</p></li></ul><p></p>');
});

test('an empty text stays as saved until something is typed', () => {
    const baseline = richTextBaseline('');
    baseline.normalised(null);
    assert.equal(baseline.edit('<p>x</p>'), '<p>x</p>');
    assert.equal(baseline.edit(null), '', 'emptied again: the saved empty value, not null');
});

test('the editor reports only transactions that change the text, and checks the rest against the baseline', async () => {
    const editor = await readFile(new URL('../../packages/admin/resources/js/components/app/rich-text-editor.tsx', import.meta.url), 'utf8');
    assert.match(editor, /richTextBaseline\(value\)/);
    assert.match(editor, /onCreate: \(\{ editor: e \}\) => baseline\.normalised\(/);
    assert.match(editor, /if \(transaction\.docChanged\) onChange\(baseline\.edit\(html\)\);\s*else baseline\.normalised\(html\);/);
    assert.doesNotMatch(editor, /onUpdate: \(\{ editor: e \}\) => onChange\(/, 'no longer every update');
});
