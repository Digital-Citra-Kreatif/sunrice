import * as React from 'react';
import { router, usePage } from '@inertiajs/react';
import { LoaderCircle, Undo2, VenetianMask } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { adminUrl } from '@/lib/admin-url';
import { t } from '@/lib/i18n';
import type { SharedProps } from '@/types';

/**
 * While impersonating (Users → Impersonate): whose account this is, and the
 * way back to your own, on every page. It stays at the foot of the window,
 * clear of the header and of what sticks under it.
 */
export function ImpersonationNotice() {
    const { auth, impersonation } = usePage<SharedProps>().props;
    const [leaving, setLeaving] = React.useState(false);
    if (!impersonation || !auth.user) return null;

    return (
        <section aria-label={t('Impersonation')}
            className="sticky bottom-0 z-30 flex flex-wrap items-center gap-x-4 gap-y-2 rounded-b-[inherit] border-t border-amber-600/40 bg-amber-100 px-5 py-3 text-sm text-amber-950 md:px-8 lg:px-10 dark:border-amber-400/40 dark:bg-amber-950 dark:text-amber-100">
            <VenetianMask aria-hidden="true" className="size-5 shrink-0" />
            <p className="min-w-0 flex-1 basis-48 break-words">
                <strong className="font-semibold">{t('You\'re impersonating :name', { name: auth.user.name ?? auth.user.email ?? '' })}</strong>{' '}
                <span className="opacity-80">{t('What you do is done as them.')}</span>
            </p>
            <Button type="button" size="sm" className="max-w-full" disabled={leaving}
                onClick={() => router.post(adminUrl('impersonation/stop'), {}, { onStart: () => setLeaving(true), onFinish: () => setLeaving(false) })}>
                {leaving ? <LoaderCircle className="animate-spin" /> : <Undo2 />}
                <span className="truncate">{t('Return to :name', { name: impersonation.by })}</span>
            </Button>
        </section>
    );
}
