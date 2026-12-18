import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createElement, type ComponentType } from 'react';
import { loadAdminModule, loadCmsModule, render } from './support/render.ts';

test('disables top-level and nested rich text in shared CMS fields and leaves translated fields editable', async () => {
    const { installRuntime } = await loadAdminModule<{ installRuntime: () => void }>('runtime.ts');
    installRuntime();
    const { Sunrice } = globalThis as unknown as { Sunrice: { modules: Record<string, Record<string, unknown>> } };
    Sunrice.modules['@imajiner/admin-sdk/ui'].RichTextEditor = ({ id, disabled }: { id: string; disabled: boolean }) =>
        createElement('div', { id, contentEditable: !disabled });

    const { FieldSections } = await loadCmsModule<{ FieldSections: ComponentType<any> }>('components/FieldSections.tsx');
    const props = {
        fields: [
            { handle: 'shared', label: 'Shared', type: 'rich_text' },
            { handle: 'local', label: 'Local', type: 'rich_text' },
            { handle: 'group', label: 'Group', type: 'group', fields: [{ handle: 'body', label: 'Body', type: 'rich_text' }] },
        ],
        values: { local: '<p>Translated</p>' },
        shared: ['shared', 'group'],
        sharedValues: { shared: '<p>Shared</p>', group: { body: '<p>Nested shared</p>' } },
        onChange: () => undefined,
        errors: {},
        storageKey: 'shared-rich-text-test',
    };
    const html = render(FieldSections, props);

    assert.match(html, /id="data-shared" contentEditable="false"/);
    assert.match(html, /id="data-group-body" contentEditable="false"/);
    assert.match(html, /id="data-local" contentEditable="true"/);
    assert.match(render(FieldSections, { ...props, disabled: true }), /id="data-local" contentEditable="false"/);
});
