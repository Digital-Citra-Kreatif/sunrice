import assert from 'node:assert/strict';
import { test } from 'node:test';
import { loadAdminModule, render } from './support/render.ts';

test('a long word or address in the help, or in "For developers", wraps within the card', async () => {
    const { FieldHelp } = await loadAdminModule<any>('components/resources/field-help.tsx');
    const html = render(FieldHelp, { data: {}, field: { name: 'google', help: 'https://example.com/long', developerHelp: { text: 'LONG_NAME', example: null, code: 'A=b' } } });
    const [help, developer] = [...html.matchAll(/<div class="([^"]*\bgrid\b[^"]*)"/g)].map((match) => match[1]!);

    // An implicit column is as wide as its longest word; grid-cols-1 is as wide as the card.
    for (const classes of [help!, developer!]) {
        assert.match(classes, /\bgrid-cols-1\b/);
        assert.match(classes, /\bbreak-words\b/);
    }
});
