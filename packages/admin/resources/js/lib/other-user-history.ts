/**
 * Impersonating someone, and returning, makes the panel another user's in
 * a whole new page load. The browser's Back button would still show the
 * pages visited before it as they were (Inertia keeps them in the history,
 * the browser may keep them whole), as the user before, without the notice.
 * This has them loaded again instead, as whoever is signed in now.
 */

interface HistoryPage { props?: { auth?: { user?: { id?: unknown } | null }; impersonation?: { by?: unknown } | null } }

/** The parts of the window this needs (a fake one in the tests). */
export interface HistoryWindow {
    history: { state: unknown; replaceState(state: unknown, unused: string): void };
    localStorage: { getItem(key: string): string | null; setItem(key: string, value: string): void };
    location: { reload(): void };
    addEventListener(type: 'popstate' | 'pageshow', listener: (event: Event) => void, capture?: boolean): void;
}

const KEY = 'sunrice-panel-user';

/** Whose page it is, or null for a page without a signed-in user (or one that can't be read). */
export function pageUser(page: unknown): string | null {
    const props = (page as HistoryPage | null | undefined)?.props;
    const id = props?.auth?.user?.id;

    return id === undefined || id === null ? null : JSON.stringify([id, props?.impersonation?.by ?? null]);
}

const isOther = (a: string | null, b: string | null) => a !== null && b !== null && a !== b;

/**
 * Call it before Inertia starts, so it hears the browser first. `current`
 * gives the page on screen.
 */
export function reloadOtherUsersHistory(win: HistoryWindow, initialPage: unknown, current: () => unknown): void {
    const statePage = (state: unknown) => (state as { page?: unknown } | null)?.page;
    const store = (user: string | null) => {
        try { if (user !== null) win.localStorage.setItem(KEY, user); } catch { /* storage is off: only bfcache pages miss out */ }
    };
    const stored = () => { try { return win.localStorage.getItem(KEY); } catch { return null; } };

    // Back to a page of an earlier load: the server just sent it for the user now, so not the kept one.
    const initial = pageUser(initialPage);
    if (isOther(pageUser(statePage(win.history.state)), initial)) win.history.replaceState(null, '');
    store(initial);

    // Further back, without a load.
    win.addEventListener('popstate', (event) => {
        if (!isOther(pageUser(statePage((event as PopStateEvent).state)), pageUser(current()))) return;
        event.stopImmediatePropagation();
        win.location.reload();
    }, true);

    // A page the browser kept whole.
    win.addEventListener('pageshow', (event) => {
        if ((event as PageTransitionEvent).persisted && isOther(pageUser(current()), stored())) win.location.reload();
    });
}
