import assert from 'node:assert/strict';
import { test } from 'node:test';
import { loadAdminModule, render } from './support/render.ts';

const { ColorInput } = await loadAdminModule<any>('components/app/color-input.tsx');
const inputs = (props: object) => {
    const html = render(ColorInput, { value: '', onChange: () => {}, ...props });
    const [picker, code] = html.match(/<input[^>]*>/g)!;

    return { html, picker: picker!, code: code! };
};

test('shows a colour in the picker and as its code, with a sample of text on it', () => {
    const { html, picker, code } = inputs({ value: '#1E66F5' });
    assert.match(picker, /type="color"[^>]*value="#1e66f5"/);
    assert.match(code, /value="#1E66F5"/);
    assert.match(html, />Aa</);
});

test('has no colour when empty or while one is typed', () => {
    for (const value of [null, '', '#1e6']) {
        const { html, code } = inputs({ value, placeholder: '#111111' });
        assert.match(code, new RegExp(`value="${value ?? ''}"`));
        assert.match(code, /placeholder="#111111"/);
        assert.doesNotMatch(html, />Aa</);
    }
});

test('takes its label, error and disabled as the other inputs do', () => {
    const { picker, code } = inputs({ id: 'accent', invalid: true, disabled: true, 'aria-describedby': 'accent-error' });
    assert.match(code, /id="accent"/);
    assert.match(code, /aria-invalid="true"/);
    assert.match(code, /aria-describedby="accent-error"/);
    for (const input of [picker, code]) assert.match(input, / disabled=""/);
    assert.doesNotMatch(picker, /id="accent"/);
});
