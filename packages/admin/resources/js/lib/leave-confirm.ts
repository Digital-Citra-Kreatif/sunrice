/*
 * "Leave without saving?" and "Discard what you typed?" in the panel's own
 * dialog instead of the browser's confirm(): useUnsavedChanges() stops the
 * visit, and a dialog with fields its closing (askBeforeClosing()), and asks
 * here; the dialog (components/app/leave-dialog.tsx, on every page) calls
 * leave() to go on, or stay() to keep editing.
 */

/** What is left: the page, a dialog on it, or files chosen in one. */
export type LeaveQuestion = 'page' | 'dialog' | 'choice';

let pending: { question: LeaveQuestion; go: () => void } | null = null;
const listeners = new Set<() => void>();
const notify = () => listeners.forEach((listener) => listener());

/** Asks before a visit; `go` makes it when the person chooses to leave. */
export function askToLeave(go: () => void): void {
    pending = { question: 'page', go };
    notify();
}

/** A dialog's onOpenChange that asks before it closes while something typed in it (`dirty`), or chosen ('choice'), would be lost. */
export function askBeforeClosing(dirty: boolean | 'choice', onOpenChange: ((open: boolean) => void) | undefined): (open: boolean) => void {
    return (open) => {
        if (open || !dirty) {
            onOpenChange?.(open);
            return;
        }
        pending = { question: dirty === 'choice' ? 'choice' : 'dialog', go: () => onOpenChange?.(false) };
        notify();
    };
}

/** What the dialog is asking, or null. */
export function leaveQuestion(): LeaveQuestion | null {
    return pending?.question ?? null;
}

export function subscribeLeave(listener: () => void): () => void {
    listeners.add(listener);

    return () => listeners.delete(listener);
}

/** Leave without saving: the stopped visit goes ahead, or the dialog closes. */
export function leave(): void {
    const go = pending?.go;
    pending = null;
    notify();
    go?.();
}

/** Stay, the edits as they are. */
export function stay(): void {
    pending = null;
    notify();
}
