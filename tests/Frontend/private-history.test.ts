import assert from 'node:assert/strict';
import { test } from 'node:test';
import { keepHistoryPrivate, pageUser, type HistoryRouter, type HistoryWindow } from '../../packages/admin/resources/js/lib/private-history.ts';

type Page = { encryptHistory?: boolean; props: object };
const page = (id: number | null, by: string | null = null, path = '/admin'): Page => ({ props: { auth: { user: id === null ? null : { id } }, impersonation: by === null ? null : { by }, sunrice: { path } } });
const settled = () => new Promise((resolve) => setTimeout(resolve));

/** A browser tab with this kept page in its history. `server` is who is signed in now: null for nobody, 'offline' without an answer. */
function fakeTab({ state = null, server = null, load = {}, https = true, storage = true }: {
    state?: unknown; server?: { user: number; by: string | null } | null | 'offline'; load?: object; https?: boolean; storage?: boolean;
} = {}) {
    const listeners: Record<string, (event: unknown) => void> = {};
    const kept: Record<string, string> = {};
    const tab = {
        reloads: 0, stopped: 0, cleared: 0, asked: [] as string[], server, state,
        history: { get state() { return tab.state; }, replaceState: (next: unknown) => { tab.state = next; } },
        get sessionStorage() {
            if (!storage) throw new Error('refused');
            return { getItem: (key: string) => kept[key] ?? null, setItem: (key: string, value: string) => { kept[key] = value; } };
        },
        location: { reload: () => { tab.reloads += 1; } },
        crypto: https ? { subtle: {} } : {},
        document: { documentElement: { style: { opacity: '' } } },
        performance: { getEntriesByType: () => [load] },
        fetch: (url: string) => {
            tab.asked.push(url);
            return tab.server === 'offline' ? Promise.reject(new Error('offline')) : Promise.resolve({ ok: tab.server !== null, json: () => Promise.resolve(tab.server) });
        },
        addEventListener: (type: string, listener: (event: unknown) => void) => { listeners[type] = listener; },
        router: { on: (event: string, listener: (event: unknown) => void) => { listeners[event] = listener; }, clearHistory: () => { tab.cleared += 1; }, flushAll: () => {} },
        fire: (type: string, event: object) => listeners[type]?.({ stopImmediatePropagation: () => { tab.stopped += 1; }, ...event }),
        /** Loads a page in this tab; whether it's shown. */
        async open(initial: Page) {
            let shown = false;
            void keepHistoryPrivate(tab as unknown as HistoryWindow, tab.router as unknown as HistoryRouter, initial).then(() => { shown = true; });
            await settled();
            return shown;
        },
        /** An Inertia visit to a page. */
        visit(next: Page) {
            tab.fire('beforeUpdate', { detail: { page: next } });
            tab.fire('navigate', { detail: { page: next } });
            return next;
        },
    };
    return tab;
}

test('encrypts every page, where the browser can', async () => {
    for (const [options, encrypted] of [[{}, true], [{ https: false }, false], [{ storage: false }, false]] as const) {
        const tab = fakeTab(options);
        const first = page(1);
        assert.equal(await tab.open(first), true);
        assert.deepEqual([first.encryptHistory, tab.visit(page(1)).encryptHistory], [encrypted, encrypted]);
        // Also when the app's config asks for it: Inertia would show nothing at all.
        assert.equal(tab.visit({ ...page(1), encryptHistory: true }).encryptHistory, encrypted);
    }
});

test('throws the key away at the first page that is not the same person\'s', async () => {
    const tab = fakeTab();
    await tab.open(page(1));
    const cleared = (next: Page) => { const before = tab.cleared; tab.visit(next); return tab.cleared > before; };
    assert.deepEqual([page(1), page(null), page(null), page(1), page(2, 'Admin'), page(2, 'Admin'), page(2), page(1)].map(cleared),
        [false, true, false, true, true, false, true, true]);
    // The next page load in this tab, and another panel with people of its own.
    const before = tab.cleared;
    await tab.open(page(1));
    assert.equal(tab.cleared, before);
    await tab.open(page(5, null, '/app'));
    const after = tab.cleared;
    await tab.open(page(1));
    assert.equal(tab.cleared, after);
    await tab.open(page(2));
    assert.equal(tab.cleared, after + 1);
});

test('drops a readable page kept for somebody else', async () => {
    for (const [kept, now, dropped] of [
        [page(1), page(2, 'Admin'), true],
        [page(2, 'Admin'), page(1), true],
        [page(2), page(2, 'Admin'), true],
        [page(1), page(null), true],
        [page(1), page(1), false],
        [page(null), page(1), false],
    ] as const) {
        const tab = fakeTab({ state: { page: kept } });
        await tab.open(now);
        assert.equal(tab.state === null, dropped, JSON.stringify([kept, now]));
    }
});

test('loads the page again when going further back to somebody else\'s, before Inertia shows it', async () => {
    const tab = fakeTab({ https: false });
    await tab.open(page(1));
    tab.fire('popstate', { state: { page: page(1) } });
    tab.fire('popstate', { state: null });
    tab.fire('popstate', { state: { page: new ArrayBuffer(2) } });
    assert.deepEqual([tab.reloads, tab.stopped], [0, 0]);
    tab.fire('popstate', { state: { page: page(2, 'Admin') } });
    assert.deepEqual([tab.reloads, tab.stopped], [1, 1]);
    // Signed out since.
    tab.visit(page(null));
    tab.fire('popstate', { state: { page: page(1) } });
    assert.deepEqual([tab.reloads, tab.stopped], [2, 2]);
});

test('shows a page the browser kept whole only once the server says it is still theirs', async () => {
    for (const [server, same] of [[{ user: 1, by: null }, true], [{ user: 2, by: null }, false], [{ user: 1, by: 'Admin' }, false], [null, false], ['offline', false]] as const) {
        const tab = fakeTab();
        await tab.open(page(1, null, '/app'));
        const { cleared } = tab;
        tab.server = server;
        tab.fire('pageshow', { persisted: false });
        assert.deepEqual(tab.asked, []);
        tab.fire('pageshow', { persisted: true });
        assert.equal(tab.document.documentElement.style.opacity, '0');
        await settled();
        assert.deepEqual([tab.asked, tab.document.documentElement.style.opacity, tab.reloads, tab.cleared - cleared], [['/app/preferences/signed-in'], same ? '' : '0', same ? 0 : 1, same ? 0 : 1]);
    }
});

test('asks the same about a page from the browser\'s HTTP cache, before it is shown', async () => {
    const cached = { type: 'back_forward', transferSize: 0 };
    for (const [load, initial, server, asked, shown] of [
        [cached, page(1), { user: 1, by: null }, 1, true],
        [cached, page(1), null, 1, false],
        [cached, page(null), null, 0, true],
        [{ type: 'back_forward', transferSize: 900 }, page(1), null, 0, true],
        [{ type: 'navigate', transferSize: 0 }, page(1), null, 0, true],
    ] as const) {
        const tab = fakeTab({ load, server });
        assert.deepEqual([await tab.open(initial), tab.asked.length, tab.reloads], [shown, asked, shown ? 0 : 1]);
    }
});

test('reads nothing from an encrypted or unknown page', () => {
    assert.equal(pageUser(new ArrayBuffer(2)), null);
    assert.equal(pageUser(undefined), null);
});
