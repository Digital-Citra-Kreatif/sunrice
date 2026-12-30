import assert from 'node:assert/strict';
import { test } from 'node:test';
import { guardForm, guardHistory, type GuardedWindow } from '../../packages/admin/resources/js/lib/history-guard.ts';

/** A browser tab on the last of these pages, and what Inertia hears of its Back and Forward. */
function fakeTab(pages: string[]) {
    const popstate: ((event: object) => void)[] = [];
    const change: ((event: object) => void)[] = [];
    let entries = [...pages];
    let index = entries.length - 1;
    const tab = {
        shown: [] as string[],
        asked: [] as (() => void)[],
        get at() { return entries[index]; },
        go(to: number, state: object | null = {}) {
            index = to;
            change.forEach((listener) => listener({ navigationType: 'traverse' }));
            let stopped = false;
            for (const listener of popstate) {
                if (!stopped) listener({ state, stopImmediatePropagation: () => { stopped = true; } });
            }
        },
        push(page: string) {
            entries = [...entries.slice(0, index + 1), page];
            index += 1;
            change.forEach((listener) => listener({ navigationType: 'push' }));
        },
    };
    const win = {
        navigation: {
            get currentEntry() { return { key: entries[index]! }; },
            traverseTo(key: string) {
                tab.go(entries.indexOf(key));
                return { committed: Promise.reject(new Error('overtaken')), finished: Promise.reject(new Error('overtaken')) };
            },
            addEventListener: (_: string, listener: (event: object) => void) => change.push(listener),
        },
        addEventListener: (_: string, listener: (event: object) => void) => popstate.push(listener),
    };
    guardHistory(win as unknown as GuardedWindow, (go) => tab.asked.push(go));
    popstate.push(() => tab.shown.push(entries[index]!));

    return tab;
}

/** A form, guarded until the test ends. */
function form(t: { after(run: () => void): void }, unsaved: boolean) {
    const guarded = { typed: unsaved, left: 0, unsaved: () => guarded.typed && guarded.left === 0, leaving: () => { guarded.left += 1; } };
    t.after(guardForm(guarded));

    return guarded;
}

test('Back returns to a form with unsaved edits and asks, however many steps it was', (t) => {
    for (const target of [2, 0]) {
        const tab = fakeTab(['list', 'product', 'help', 'form']);
        const guarded = form(t, true);
        tab.go(target);
        assert.deepEqual([tab.at, tab.shown, tab.asked.length], ['form', [], 1], 'Inertia hears nothing');
        // Stayed; again.
        tab.go(target);
        assert.deepEqual([tab.at, tab.shown, tab.asked.length], ['form', [], 2]);
        tab.asked[1]!();
        const page = ['list', 'product', 'help'][target];
        assert.deepEqual([tab.at, tab.shown, tab.asked.length, guarded.left], [page, [page], 2, 1], 'left once, not asked again');
        guarded.typed = false;
    }
});

test('Forward asks too, and the last place asked for is where it goes', (t) => {
    const tab = fakeTab(['list', 'form', 'help']);
    tab.go(1);
    const guarded = form(t, true);
    tab.go(2);
    assert.equal(tab.at, 'form');
    tab.go(0);
    tab.asked[1]!();
    assert.deepEqual([tab.at, tab.shown, guarded.left], ['list', ['form', 'list'], 1]);
});

test('nothing is asked without unsaved edits, or once the form is gone', (t) => {
    const tab = fakeTab(['list', 'product', 'form']);
    form(t, false);
    tab.go(1);
    const stop = guardForm({ unsaved: () => true, leaving: () => {} });
    stop();
    tab.go(0);
    tab.go(2);
    assert.deepEqual([tab.shown, tab.asked.length], [['product', 'list', 'form'], 0]);
});

test('follows the entries a page adds of its own', (t) => {
    const tab = fakeTab(['list', 'form']);
    form(t, true);
    tab.push('form in Indonesian');
    tab.push('form#help');
    tab.go(3, null); // the browser says so, without a state: the page stays
    tab.go(0);
    assert.deepEqual([tab.at, tab.asked.length], ['form#help', 1]);
});

test('does nothing in a browser without the Navigation API', () => {
    guardHistory({ addEventListener: () => assert.fail('listens') }, () => {});
});
