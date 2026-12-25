/*
 * Where the keyboard goes when a dialog closes: back to what opened it,
 * also without a <DialogTrigger> (a dialog put on the page already open,
 * a menu item, Ctrl+K). The shared dialogs and sheets use it (useReturnFocus).
 */

/**
 * What had the focus as a dialog opens, then the button of the menu or
 * popover it was in, and so on: a menu item is gone by the time the dialog
 * closes, its menu's button isn't.
 */
export function openersOf(element: Element | null): HTMLElement[] {
    const openers: HTMLElement[] = [];
    while (element && element !== document.body) {
        openers.push(element as HTMLElement);
        const layer = element.closest('[role="menu"], [role="dialog"], [role="alertdialog"]');
        element = layer?.id ? document.querySelector(`[aria-controls="${CSS.escape(layer.id)}"]`) : null;
    }

    return openers;
}

/**
 * Focuses the first opener that is still there and takes it; else the page's
 * content, so the next Tab starts there and not at the logo. Focus that was
 * put somewhere on purpose stays. Returns whether an opener has it.
 */
export function returnFocus(openers: HTMLElement[]): boolean {
    for (const opener of openers) {
        if (take(opener)) {
            whenRemoved(opener, focusContent);
            return true;
        }
    }
    focusContent();

    return false;
}

/** Only from the page itself, or from what's around the element: a dialog under this one. */
function take(element: HTMLElement): boolean {
    if (!element.isConnected || !(document.activeElement ?? document.body).contains(element)) return false;
    element.focus({ preventScroll: true });

    return document.activeElement === element;
}

function focusContent(): void {
    const main = document.querySelector('main');
    if (!main) return;
    if (!main.hasAttribute('tabindex')) {
        // Focusable for this once, without a ring around the whole page.
        main.tabIndex = -1;
        main.style.outline = 'none';
        main.addEventListener('blur', () => { main.removeAttribute('tabindex'); main.style.outline = ''; }, { once: true });
    }
    take(main);
}

/** Runs `then` if the element goes while it has the focus: a deleted row leaves the page only once the server has answered. */
function whenRemoved(element: HTMLElement, then: () => void): void {
    const stop = () => {
        observer.disconnect();
        document.removeEventListener('focusin', stop);
    };
    const observer = new MutationObserver(() => {
        if (element.isConnected) return;
        stop();
        then();
    });
    observer.observe(document.body, { childList: true, subtree: true });
    document.addEventListener('focusin', stop);
}
