import * as React from 'react';
import { openersOf, returnFocus } from '@/lib/return-focus';

/**
 * Gives the focus back when a dialog closes. Put `opening` inside the
 * dialog's content, which is there only while it's open, and pass on
 * `onCloseAutoFocus`: the caller's own runs first, and wins with preventDefault().
 */
export function useReturnFocus(own?: (event: Event) => void) {
    const openers = React.useRef<HTMLElement[]>([]);

    return {
        opening: <Opening note={() => { openers.current = openersOf(document.activeElement); }} />,
        onCloseAutoFocus: (event: Event) => {
            own?.(event);
            // Not prevented without an opener: Radix then tries the dialog's trigger, if it has one.
            if (!event.defaultPrevented && returnFocus(openers.current)) event.preventDefault();
        },
    };
}

/** Notes the focus while rendering for the first time: an `autoFocus` field inside takes it right after. */
function Opening({ note }: { note: () => void }) {
    React.useState(note);

    return null;
}
