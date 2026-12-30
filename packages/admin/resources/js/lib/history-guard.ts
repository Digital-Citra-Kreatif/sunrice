/**
 * The browser's Back and Forward ask before they leave a form with unsaved
 * edits, as a link does.
 *
 * Inertia shows the page of the history entry the browser went to, without
 * an event that can stop it. The browser has moved by then, so this returns
 * to the entry of the page on the screen before Inertia hears of it, whether
 * that was one step away or several: the page stays as it is, with what was
 * typed. (Stopping the browser first, in its `navigate` event, works only
 * once for every time someone uses the page: a second press of Back leaves.)
 *
 * It needs the browser's Navigation API to know the entries. In a browser
 * without it (Safari before 26.2, Firefox before 147) Back isn't asked about.
 */

/** A form on the page (useUnsavedChanges). */
export interface GuardedForm {
    unsaved(): boolean;
    /** The person chose to leave. */
    leaving(): void;
}

/** The parts of the window this needs: TypeScript's DOM library has no Navigation API yet. */
export interface GuardedWindow {
    navigation?: {
        currentEntry: { key: string } | null;
        traverseTo(key: string): { committed: Promise<unknown>; finished: Promise<unknown> };
        addEventListener(type: 'currententrychange', listener: (event: { navigationType?: string | null }) => void): void;
    };
    addEventListener(type: 'popstate', listener: (event: Event) => void): void;
}

const forms = new Set<GuardedForm>();

/** Guards a form while it's on the page; returns what ends that. */
export function guardForm(form: GuardedForm): () => void {
    forms.add(form);

    return () => forms.delete(form);
}

/**
 * Call it once, before Inertia starts, so it hears the browser first: these
 * events reach their listeners in the order they were added. `ask` gets
 * what goes where the person wanted.
 */
export function guardHistory(win: GuardedWindow, ask: (go: () => void) => void): void {
    const { navigation } = win;
    if (!navigation) return;

    const current = () => navigation.currentEntry?.key ?? '';
    const goTo = (key: string) => {
        const { committed, finished } = navigation.traverseTo(key);
        // Another press of Back overtook it: that one is asked about in turn.
        committed.catch(() => {});
        finished.catch(() => {});
    };
    // The entry of the page on the screen, which isn't always the browser's.
    let here = current();

    // The next page, or a #part of this one.
    navigation.addEventListener('currententrychange', (event) => {
        if (event.navigationType !== 'traverse') here = current();
    });

    win.addEventListener('popstate', (event) => {
        const target = current();
        // Without a state the page stays: a #part of it, which Inertia only notes.
        if ((event as PopStateEvent).state === null) {
            here = target;
            return;
        }
        if (target === here) {
            // Returned from where it was stopped. Inertia would draw the page again, without what was typed.
            event.stopImmediatePropagation();
            return;
        }
        if (![...forms].some((form) => form.unsaved())) {
            here = target;
            return;
        }
        event.stopImmediatePropagation();
        goTo(here);
        ask(() => {
            forms.forEach((form) => form.leaving());
            goTo(target);
        });
    });
}
