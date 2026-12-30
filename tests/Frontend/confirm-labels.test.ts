import assert from 'node:assert/strict';
import { globSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import { App } from '@inertiajs/react';
import type { ReactElement, ReactNode } from 'react';
import { loadAdminModule, render } from './support/render.ts';

const root = fileURLToPath(new URL('../../packages/', import.meta.url));

/** The confirm button and the question of the dialog that this confirm() opens (portals don't render, so this reads the tree). */
async function dialogOf(question: string | null, options: object): Promise<{ button: any; description: any }> {
    const { useConfirm } = await loadAdminModule<any>('components/resources/confirm.tsx');
    let dialog: ReactNode;
    let asked = false;
    const Page = () => {
        const [confirm, node] = useConfirm();
        dialog = node;
        if (!asked) {
            asked = true;
            confirm(question, () => {}, options);
        }

        return null;
    };
    render(App as any, { initialPage: { component: 'Page', props: {}, url: '/', version: null }, initialComponent: Page, resolveComponent: () => Page });
    const all: ReactElement<any>[] = [];
    const walk = (node: any): void => {
        if (Array.isArray(node)) node.forEach(walk);
        else if (node?.props) { all.push(node); walk(node.props.children); }
    };
    walk(dialog);

    return { button: all.find((node) => node.props.onClick), description: all.find((node) => (node.type as { name?: string }).name === 'AlertDialogDescription') };
}

test('the confirm button says what it does, red only when it destroys', async () => {
    const remove = await dialogOf('Delete Blog?', { label: 'Delete', destructive: true });
    assert.equal(remove.button.props.children, 'Delete');
    assert.equal(remove.button.props.variant, 'destructive');
    assert.equal(remove.description.props.children, 'Delete Blog?');

    const publish = await dialogOf('Publish it?', { label: 'Publish' });
    assert.equal(publish.button.props.variant, 'default');
});

test('the "…" of the button that asked is left out of the confirm button', async () => {
    assert.equal((await dialogOf('Delete old lines?', { label: 'Prune…' })).button.props.children, 'Prune');
});

test('no screen asks with the browser\'s dialog or a button that says "Continue"', () => {
    for (const file of globSync('{admin,cms}/resources/js/**/*.{ts,tsx}', { cwd: root })) {
        const code = readFileSync(root + file, 'utf8');
        assert.doesNotMatch(code, /window\.(confirm|alert|prompt)\(/, file);
        assert.doesNotMatch(code, /t\('Continue'\)/, file);
    }
});
