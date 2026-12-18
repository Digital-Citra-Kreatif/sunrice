import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createElement } from 'react';
import { loadAdminModule, render } from './support/render.ts';

test('the standard select and input use the same responsive text sizing', async () => {
    const { Input } = await loadAdminModule<typeof import('../../packages/admin/resources/js/components/ui/input.tsx')>('components/ui/input.tsx');
    const { Select, SelectTrigger } = await loadAdminModule<typeof import('../../packages/admin/resources/js/components/ui/select.tsx')>('components/ui/select.tsx');
    const select = (size: 'default' | 'sm') => render(Select, {}, createElement(SelectTrigger, { size }));

    for (const markup of [render(Input, {}), select('default')]) {
        assert.match(markup, /\btext-base\b/);
        assert.match(markup, /\bmd:text-sm\b/);
    }
    assert.match(select('sm'), /\btext-sm\b/);
    assert.doesNotMatch(select('sm'), /\btext-base\b/);
});
