import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import { loadAdminModule } from './support/render.ts';

test('every navigation icon the docs name is one the panel has, and the other way round', async () => {
    const { navIcon } = await loadAdminModule<any>('components/app/nav-icon.tsx');
    const read = (path: string) => readFile(new URL(`../../packages/admin/${path}`, import.meta.url), 'utf8');
    const line = (await read('docs/panel.md')).split('\n').find((each) => each.includes('**Icons.**'));
    const documented = [...line!.matchAll(/`([a-z-]+)`/g)].map((match) => match[1]!);
    const dot = navIcon('no-such-icon');

    assert.ok(documented.length > 40);
    for (const name of documented) assert.notEqual(navIcon(name), dot, name);

    const list = (await read('resources/js/components/app/nav-icon.tsx')).split('= {')[1]!.split('};')[0]!;
    const listed = [...list.matchAll(/(?:'([a-z-]+)'|\b([a-z]+)): [A-Z]/g)].map((match) => match[1] ?? match[2]);
    assert.deepEqual(documented, [...listed].sort());
});
