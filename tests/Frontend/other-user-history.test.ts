import assert from 'node:assert/strict';
import { test } from 'node:test';
import { pageUser, reloadOtherUsersHistory, type HistoryWindow } from '../../packages/admin/resources/js/lib/other-user-history.ts';

const page = (id: number | null, by: string | null = null) => ({ props: { auth: { user: id === null ? null : { id } }, impersonation: by === null ? null : { by } } });

/** A browser window with this kept page in the history and this user stored by the last page load. */
function fakeWindow(state: unknown, stored: string | null = null) {
    const listeners: Record<string, (event: Event) => void> = {};
    const win = {
        reloads: 0, stopped: 0, state, stored,
        history: { get state() { return win.state; }, replaceState: (next: unknown) => { win.state = next; } },
        localStorage: { getItem: () => win.stored, setItem: (_key: string, value: string) => { win.stored = value; } },
        location: { reload: () => { win.reloads += 1; } },
        addEventListener: (type: string, listener: (event: Event) => void) => { listeners[type] = listener; },
        fire: (type: string, event: object) => listeners[type]({ stopImmediatePropagation: () => { win.stopped += 1; }, ...event } as unknown as Event),
    };
    return win;
}
const start = (win: ReturnType<typeof fakeWindow>, initial: unknown) => reloadOtherUsersHistory(win as unknown as HistoryWindow, initial, () => initial);

test('drops a page kept in the history for another user, or from before impersonating', () => {
    for (const [kept, now, dropped] of [
        [page(1), page(2, 'Admin'), true],
        [page(2, 'Admin'), page(1), true],
        [page(2), page(2, 'Admin'), true],
        [page(1), page(1), false],
        [page(null), page(1), false],
    ] as const) {
        const win = fakeWindow({ page: kept });
        start(win, now);
        assert.equal(win.state === null, dropped, JSON.stringify([kept, now]));
    }
});

test('loads the page again when going further back to another user\'s, before Inertia shows it', () => {
    const win = fakeWindow(null);
    start(win, page(1));
    win.fire('popstate', { state: { page: page(1) } });
    win.fire('popstate', { state: null });
    assert.deepEqual([win.reloads, win.stopped], [0, 0]);
    win.fire('popstate', { state: { page: page(2, 'Admin') } });
    assert.deepEqual([win.reloads, win.stopped], [1, 1]);
});

test('loads a page the browser kept whole again only when the user changed since', () => {
    const win = fakeWindow(null);
    start(win, page(1));
    win.fire('pageshow', { persisted: true });
    assert.equal(win.reloads, 0);
    win.stored = pageUser(page(2, 'Admin'));
    win.fire('pageshow', { persisted: false });
    assert.equal(win.reloads, 0);
    win.fire('pageshow', { persisted: true });
    assert.equal(win.reloads, 1);
});

test('reads nothing from an encrypted or unknown page', () => {
    assert.equal(pageUser(new ArrayBuffer(2)), null);
    assert.equal(pageUser(undefined), null);
});
