import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createElement } from 'react';
import { loadAdminModule, render } from './support/render.ts';

const { Tabs, TabsList, TabsTrigger } = await loadAdminModule<any>('components/ui/tabs.tsx');
const list = (props: object = {}) => render(Tabs, { defaultValue: 'a' }, createElement(TabsList, props, createElement(TabsTrigger, { value: 'a' }, 'A')));
const classesOf = (html: string, slot: string) => html.match(new RegExp(`<[^>]*data-slot="${slot}"[^>]*>`))![0].match(/class="([^"]+)"/)![1]!.split(' ');

test('a row of tabs wider than the page starts at its first tab', () => {
    const classes = classesOf(list(), 'tabs-list');
    assert.ok(classes.includes('justify-center-safe'));
    assert.ok(!classes.includes('justify-center'));
});

test('h-auto gives wrapped tabs all their rows, also with a plugin\'s prefix', () => {
    // A plain class: a plugin's `shop:h-auto`, loaded later, wins over it, as it doesn't over a group's.
    const heights = classesOf(list(), 'tabs-list').filter((name) => /(^|:)h-/.test(name) && !name.includes('vertical'));
    assert.deepEqual(heights, ['h-10']);
    assert.ok(!classesOf(list({ className: 'h-auto' }), 'tabs-list').includes('h-10'));
    // A tab as high as its row, not as the whole list.
    assert.ok(!classesOf(list(), 'tabs-trigger').some((name) => /^h-/.test(name)));
});
