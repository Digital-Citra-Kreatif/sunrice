import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';

const read = (path: string) => readFileSync(fileURLToPath(new URL(`../../packages/${path}`, import.meta.url)), 'utf8');

test('Save is the primary button of a form\'s header', () => {
    const forms = ['admin/resources/js/pages/Resources/Edit.tsx', 'admin/resources/js/pages/Settings/Edit.tsx', 'admin/resources/js/pages/Account/Edit.tsx',
        'cms/resources/js/pages/Blueprints/Edit.tsx', 'cms/resources/js/pages/Globals/Edit.tsx', 'cms/resources/js/pages/Menus/Edit.tsx', 'cms/resources/js/pages/Seo/Edit.tsx',
        'cms/resources/js/pages/Terms/Edit.tsx', 'cms/resources/js/components/PageValuesForm.tsx'];
    for (const file of forms) assert.match(read(file), /primary=\{[^{}]*?(\{[^{}]*\}[^{}]*?)*<Button type="submit"/, file);
});

test('Delete is in the header\'s menu, for the same people and with the same question', () => {
    const record = read('admin/resources/js/pages/Resources/Edit.tsx');
    assert.match(record, /menu=\{can\.delete \|\| deleteAction \? \[\{ .*destructive: true, onSelect: remove \}\] : \[\]\}/);
    assert.match(record, /const remove = \(\) => \{[^]*?confirm\(/);

    const blueprint = read('cms/resources/js/pages/Blueprints/Edit.tsx');
    assert.match(blueprint, /menu=\{blueprint \? \[\{ .*destructive: true, onSelect: \(\) => \{ remove\(\); \} \}\] : \[\]\}/);
    assert.match(blueprint, /const remove = \(\) => blueprint && confirm\(/);
});

test('a required title has the mark of a required field', () => {
    for (const file of ['Blueprints', 'Entries', 'Terms']) assert.match(read(`cms/resources/js/pages/${file}/Edit.tsx`), /\{t\('Title'\)\}<span className="cms:text-destructive" aria-hidden>\*<\/span>/, file);
});
