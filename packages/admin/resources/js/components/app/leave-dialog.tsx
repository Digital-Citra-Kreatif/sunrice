import * as React from 'react';
import {
    AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { leave, leaveQuestion, stay, subscribeLeave, type LeaveQuestion } from '@/lib/leave-confirm';
import { t } from '@/lib/i18n';

/**
 * The panel's "Leave without saving?" (useUnsavedChanges) and "Discard what
 * you typed?" (a dialog with `dirty`), rendered once on every page.
 */
export function LeaveDialog() {
    const question = React.useSyncExternalStore(subscribeLeave, leaveQuestion, () => null);
    // The words stay while it animates out.
    const last = React.useRef<LeaveQuestion>('page');
    if (question !== null) last.current = question;
    const discarded = React.useRef(false);
    const page = last.current === 'page';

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
                    <AlertDialogTitle>{page ? t('Leave without saving?') : t('Discard what you typed?')}</AlertDialogTitle>
                    <AlertDialogDescription>
                        {page ? t('You have unsaved changes on this page. If you leave, they\'re lost.') : t('It isn\'t saved yet. If you close this, it\'s lost.')}
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <AlertDialogFooter>
                    <AlertDialogCancel onClick={stay}>{page ? t('Stay') : t('Keep editing')}</AlertDialogCancel>
                    <AlertDialogAction variant="destructive" onClick={(event) => {
                        discarded.current = true;
                        event.currentTarget.blur(); // Free for the dialog under it to give back, which may be gone before this one.
                        leave();
                    }}>{page ? t('Leave without saving') : t('Discard')}</AlertDialogAction>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}
