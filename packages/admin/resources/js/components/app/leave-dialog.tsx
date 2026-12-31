import * as React from 'react';
import {
    AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { leave, leaveQuestion, stay, subscribeLeave, type LeaveQuestion } from '@/lib/leave-confirm';
import { t } from '@/lib/i18n';

/** What each question says, in the panel's language. */
const questions = (): Record<LeaveQuestion, { title: string; text: string; stay: string; leave: string }> => ({
    page: { title: t('Leave without saving?'), text: t('You have unsaved changes on this page. If you leave, they\'re lost.'), stay: t('Stay'), leave: t('Leave without saving') },
    dialog: { title: t('Discard what you typed?'), text: t('It isn\'t saved yet. If you close this, it\'s lost.'), stay: t('Keep editing'), leave: t('Discard') },
    choice: {
        title: t('Discard your choice?'), text: t('What you chose isn\'t used yet. Files you uploaded stay in the media library.'),
        stay: t('Keep choosing'), leave: t('Discard'),
    },
});

/**
 * The panel's "Leave without saving?" (useUnsavedChanges), "Discard what you
 * typed?" (a dialog with `dirty`) and "Discard your choice?" (the
 * media library's), rendered once on every page.
 */
export function LeaveDialog() {
    const question = React.useSyncExternalStore(subscribeLeave, leaveQuestion, () => null);
    // The words stay while it animates out.
    const last = React.useRef<LeaveQuestion>('page');
    if (question !== null) last.current = question;
    const discarded = React.useRef(false);
    const page = last.current === 'page';
    const words = questions()[last.current];

    return (
        <AlertDialog open={question !== null} onOpenChange={(next: boolean) => { if (!next) stay(); }}>
            <AlertDialogContent onOpenAutoFocus={() => { discarded.current = false; }} onCloseAutoFocus={(event: Event) => {
                if (page) {
                    // Not back onto the link that was clicked: it would look like the current page.
                    event.preventDefault();
                    if (document.activeElement instanceof HTMLElement) document.activeElement.blur();
                } else if (discarded.current) {
                    event.preventDefault(); // The dialog that closed gives the focus back.
                }
            }}>
                <AlertDialogHeader>
                    <AlertDialogTitle>{words.title}</AlertDialogTitle>
                    <AlertDialogDescription>{words.text}</AlertDialogDescription>
                </AlertDialogHeader>
                <AlertDialogFooter>
                    <AlertDialogCancel onClick={stay}>{words.stay}</AlertDialogCancel>
                    <AlertDialogAction variant="destructive" onClick={(event) => {
                        discarded.current = true;
                        event.currentTarget.blur(); // Free for the dialog under it to give back, which may be gone before this one.
                        leave();
                    }}>{words.leave}</AlertDialogAction>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}
