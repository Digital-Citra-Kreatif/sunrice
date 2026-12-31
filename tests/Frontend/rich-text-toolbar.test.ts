import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createElement } from 'react';
import { loadAdminModule, render } from './support/render.ts';

const { ToolbarButtons } = await loadAdminModule<any>('components/app/rich-text-editor.tsx');
const { TooltipProvider } = await loadAdminModule<any>('components/ui/tooltip.tsx');
const toolbar = (props: object = {}) => {
    const html = render(TooltipProvider, {}, createElement(ToolbarButtons, { state: {}, onLink: () => {}, onImage: null, ...props }));

    return { buttons: [...html.matchAll(/<button[^>]*aria-label="([^"]+)"/g)].map((match) => match[1]), lines: html.match(/w-px bg-border/g)?.length ?? 0 };
};

test('the rich text toolbar has every button unless told otherwise', () => {
    assert.deepEqual(toolbar(), {
        buttons: ['Bold', 'Italic', 'Underline', 'Strikethrough', 'Code', 'Heading', 'Subheading', 'Bulleted list', 'Numbered list', 'Quote', 'Divider', 'Link', 'Undo', 'Redo'],
        lines: 3,
    });
});

test('hideTools leaves buttons out, and the line of a group with none left', () => {
    const { buttons, lines } = toolbar({ hidden: ['link', 'divider'] });
    assert.equal(buttons.length, 12);
    assert.ok(!buttons.includes('Link') && !buttons.includes('Divider'));
    assert.equal(lines, 2);
    assert.equal(toolbar({ hidden: ['link'], onImage: () => {} }).lines, 3);
});
