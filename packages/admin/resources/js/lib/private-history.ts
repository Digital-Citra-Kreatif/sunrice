/**
 * The browser's Back button shows a panel's pages only to the person they
 * were made for. Nobody else sees them: not after signing out, once a
 * session has ended, or while the panel is used as somebody else.
 *
 * Inertia keeps every page visited in the browser's history. Here they're
 * encrypted, with a key that belongs to one person and is thrown away at
 * the first page that isn't theirs: the sign-in page, or somebody else's.
 * A page that can't be read any more is loaded again, as whoever is signed
 * in now. Without https there is no encryption in a browser
 * (crypto.subtle): the pages stay readable in its memory, but Back still
 * loads somebody else's again instead of showing it.
 *
 * The browser keeps whole pages too (its back/forward cache, its HTTP
 * cache). One of those shows only once the server says it's still the
 * same person's. `Cache-Control: no-store` would forbid keeping them, and
 * lose what someone typed before following a link out of the panel.
 */

interface HistoryPage {
    encryptHistory?: boolean;
    props?: { auth?: { user?: { id?: unknown } | null }; impersonation?: { by?: unknown } | null; sunrice?: { path?: string } };
}

/** The parts of the window this needs (a fake one in the tests). */
export interface HistoryWindow {
    history: { state: unknown; replaceState(state: unknown, unused: string): void };
    sessionStorage: Pick<Storage, 'getItem' | 'setItem'> | null;
    location: { reload(): void };
    crypto?: { subtle?: unknown };
    document: { documentElement: { style: { opacity: string } } };
    performance: { getEntriesByType(type: string): object[] };
    fetch(url: string, options: RequestInit): Promise<Response>;
    addEventListener(type: 'popstate' | 'pageshow', listener: (event: Event) => void, capture?: boolean): void;
}

/** The parts of Inertia's router this needs. */
export interface HistoryRouter {
    on(event: 'beforeUpdate' | 'navigate', callback: (event: { detail: { page: object } }) => void): unknown;
    clearHistory(): void;
    flushAll(): void;
}

const person = (id: unknown, by: unknown) => JSON.stringify([id, by ?? null]);

/** Whose page it is, or null for a page without a signed-in user (or one that can't be read). */
export function pageUser(page: unknown): string | null {
    const props = (page as HistoryPage | null | undefined)?.props;
    const id = props?.auth?.user?.id;

    return id === undefined || id === null ? null : person(id, props?.impersonation?.by);
}

/**
 * Call it before Inertia starts, so it hears the browser first, and render
 * once it resolves. It never does for a page that isn't this person's any
 * more: that one is on its way out.
 */
export async function keepHistoryPrivate(win: HistoryWindow, router: HistoryRouter, initialPage: object): Promise<void> {
    let current: unknown = initialPage;
    router.on('navigate', (event) => { current = event.detail.page; });

    const statePage = (state: unknown) => (state as { page?: unknown } | null)?.page;
    const isOthers = (page: unknown, user: string | null) => pageUser(page) !== null && pageUser(page) !== user;

    // Where Inertia keeps the key: this tab only. A browser may refuse it.
    const storage = (() => { try { return win.sessionStorage; } catch { return null; } })();

    const forget = () => {
        if (storage) router.clearHistory();
        router.flushAll(); // pages prefetched for them
    };

    // Every page passes here before it's put in the history. Each panel has its own people, so its own owner of the key.
    const own = (page: HistoryPage) => {
        page.encryptHistory = storage !== null && win.crypto?.subtle !== undefined;
        const owner = `sunrice-history-owner:${page.props?.sunrice?.path ?? ''}`;
        const user = pageUser(page) ?? '';
        if (storage?.getItem(owner) === user) return;
        forget();
        storage?.setItem(owner, user);
    };

    /** Whether the page on screen is still the signed-in person's; if not, or if nobody can say, it's loaded again. */
    const confirmed = async (): Promise<boolean> => {
        const user = pageUser(current);
        if (user === null) return true;
        const path = (current as HistoryPage).props?.sunrice?.path ?? '';
        // Any of their preferences says whose it is; this one is never set.
        const now = await win.fetch(`${path}/preferences/signed-in`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store', redirect: 'manual' })
            .then(async (response) => (response.ok ? await response.json() as { user: unknown; by: unknown } : null)).catch(() => null);
        if (now !== null && person(now.user, now.by) === user) return true;
        forget();
        win.location.reload();

        return false;
    };

    // Further back, without a load. Encrypted pages are Inertia's to handle: it loads again what it can't read.
    win.addEventListener('popstate', (event) => {
        if (!isOthers(statePage((event as PopStateEvent).state), pageUser(current))) return;
        event.stopImmediatePropagation();
        win.location.reload();
    }, true);

    // A page the browser kept whole: unseen until it's confirmed.
    win.addEventListener('pageshow', (event) => {
        if (!(event as PageTransitionEvent).persisted) return;
        const { style } = win.document.documentElement;
        style.opacity = '0';
        void confirmed().then((same) => { if (same) style.opacity = ''; });
    });

    // A page from the browser's HTTP cache, where only going back finds one: the panel's are always asked for again.
    const [load] = win.performance.getEntriesByType('navigation') as Partial<PerformanceNavigationTiming>[];
    if (load?.type === 'back_forward' && !load.transferSize && !(await confirmed())) await new Promise(() => {});

    own(initialPage as HistoryPage);
    router.on('beforeUpdate', (event) => own(event.detail.page as HistoryPage));
    // Back to a page of an earlier load: the server just sent it for the user now, so not the kept one.
    if (isOthers(statePage(win.history.state), pageUser(initialPage))) win.history.replaceState(null, '');
}
